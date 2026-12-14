<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Tariff;
use App\Services\Billing\DunningPipelineService;
use App\Services\Billing\InvoiceLifecycleService;
use App\Services\Billing\PlanChangeService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-4, P0-5, P0-6: Billing Lifecycle, Pro-Rata, Credit Notes, Refunds & Dunning Controller
 *
 * P0-03 remediation: `withoutGlobalScopes()` lookups are now explicitly
 * tenant-scoped unless the caller is a SuperAdmin with a global context, and
 * mutation endpoints pass the resolved resource to `rbacService->can()` so the
 * cross-tenant boundary is enforced. Non-SuperAdmin users cannot read or
 * mutate another tenant's records.
 */
class BillingLifecycleController extends Controller
{
    public function __construct(
        protected PlanChangeService $planChangeService,
        protected InvoiceLifecycleService $invoiceLifecycleService,
        protected DunningPipelineService $dunningPipelineService,
        protected RbacService $rbacService,
        protected TenantContext $tenantContext
    ) {}

    /**
     * Scope a builder to the active tenant unless SuperAdmin has global view.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $builder
     * @return Builder<TModel>
     */
    protected function tenantScope(Builder $builder): Builder
    {
        $context = $this->tenantContext;

        if ($context->isSuperAdmin() && $context->getTenantId() === null) {
            return $builder;
        }

        $tenantId = $context->getTenantId();

        if ($tenantId !== null) {
            return $builder->where('tenant_id', $tenantId);
        }

        return $builder;
    }

    public function calculatePlanChange(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subscriber_id' => 'required|uuid',
            'new_tariff_id' => 'required|integer|exists:tariffs,tariff_id',
        ]);

        $user = Auth::user();
        $subscriber = $this->tenantScope(
            Subscriber::withoutGlobalScopes()->where('subscriber_id', $validated['subscriber_id'])
        )->firstOrFail();

        if ($user && ! $this->rbacService->can($user, 'subscribers.view', $subscriber)) {
            return response()->json(['error' => 'Forbidden', 'message' => 'Cross-tenant access prohibited'], Response::HTTP_FORBIDDEN);
        }

        $tariff = Tariff::withoutGlobalScopes()->findOrFail($validated['new_tariff_id']);
        if (! $tariff instanceof Tariff) {
            abort(500, 'Tariff not found');
        }

        if ($user && ! $this->rbacService->can($user, 'tariffs.view', $tariff)) {
            return response()->json(['error' => 'Forbidden', 'message' => 'Cross-tenant access prohibited'], Response::HTTP_FORBIDDEN);
        }

        $calculation = $this->planChangeService->calculateProRata($subscriber, $tariff);

        return response()->json([
            'status' => 'success',
            'data' => $calculation,
        ]);
    }

    public function applyPlanChange(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subscriber_id' => 'required|uuid',
            'new_tariff_id' => 'required|integer|exists:tariffs,tariff_id',
        ]);

        $user = Auth::user();
        $subscriber = $this->tenantScope(
            Subscriber::withoutGlobalScopes()->where('subscriber_id', $validated['subscriber_id'])
        )->firstOrFail();

        if ($user && ! $this->rbacService->can($user, 'subscribers.update', $subscriber)) {
            return response()->json(['error' => 'Forbidden', 'message' => 'Cross-tenant access prohibited'], Response::HTTP_FORBIDDEN);
        }

        $result = $this->planChangeService->applyPlanChange($subscriber, (int) $validated['new_tariff_id']);

        return response()->json([
            'status' => 'success',
            'message' => 'Plan change applied successfully.',
            'data' => $result,
        ]);
    }

    public function issueCreditNote(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'reason' => 'required|string|max:255',
        ]);

        $user = Auth::user();
        $invoice = $this->tenantScope(
            Invoice::withoutGlobalScopes()->where('invoice_id', $id)
        )->firstOrFail();

        if ($user && ! $this->rbacService->can($user, 'invoices.settle', $invoice)) {
            return response()->json(['error' => 'Forbidden', 'message' => 'Cross-tenant access prohibited'], Response::HTTP_FORBIDDEN);
        }

        $creditNote = $this->invoiceLifecycleService->issueCreditNote($invoice, (float) $validated['amount'], $validated['reason']);

        return response()->json([
            'status' => 'success',
            'message' => 'Credit note issued successfully.',
            'data' => $creditNote,
        ], 201);
    }

    public function voidInvoice(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'invoices.settle')) {
            return response()->json(['error' => 'Forbidden', 'message' => 'Insufficient permissions to void invoices'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:255',
        ]);

        $invoice = $this->tenantScope(
            Invoice::withoutGlobalScopes()->where('invoice_id', $id)
        )->firstOrFail();

        if ($user && ! $this->rbacService->can($user, 'invoices.settle', $invoice)) {
            return response()->json(['error' => 'Forbidden', 'message' => 'Cross-tenant access prohibited'], Response::HTTP_FORBIDDEN);
        }

        $voidedInvoice = $this->invoiceLifecycleService->voidInvoice($invoice, $validated['reason']);

        return response()->json([
            'status' => 'success',
            'message' => 'Invoice voided successfully.',
            'data' => $voidedInvoice,
        ]);
    }

    public function processRefund(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'payments.refund')) {
            return response()->json(['error' => 'Forbidden', 'message' => 'Insufficient permissions to process refunds'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'reason' => 'required|string|max:255',
            'method' => 'nullable|string|in:bkash,nagad,sslcommerz,stripe,cash',
        ]);

        $payment = $this->tenantScope(
            Payment::withoutGlobalScopes()->where('payment_id', $id)
        )->firstOrFail();

        if ($user && ! $this->rbacService->can($user, 'payments.refund', $payment)) {
            return response()->json(['error' => 'Forbidden', 'message' => 'Cross-tenant access prohibited'], Response::HTTP_FORBIDDEN);
        }

        $refund = $this->invoiceLifecycleService->processRefund(
            $payment,
            (float) $validated['amount'],
            $validated['reason'],
            $validated['method'] ?? 'bkash'
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Refund processed successfully.',
            'data' => $refund,
        ], 201);
    }

    public function processDunning(): JsonResponse
    {
        $results = $this->dunningPipelineService->processDunning();

        return response()->json([
            'status' => 'success',
            'message' => 'Dunning pipeline executed successfully.',
            'data' => $results,
        ]);
    }

    public function setVacationMode(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'duration_days' => 'required|integer|min:15|max:90',
            'reason' => 'nullable|string|max:255',
        ]);

        $user = Auth::user();
        $subscriber = $this->tenantScope(
            Subscriber::withoutGlobalScopes()->where('subscriber_id', $id)
        )->firstOrFail();

        if ($user && ! $this->rbacService->can($user, 'subscribers.update', $subscriber)) {
            return response()->json(['error' => 'Forbidden', 'message' => 'Cross-tenant access prohibited'], Response::HTTP_FORBIDDEN);
        }

        $result = $this->dunningPipelineService->setVacationMode($subscriber, (int) $validated['duration_days'], $validated['reason'] ?? null);

        return response()->json([
            'status' => 'success',
            'message' => 'Vacation mode activated successfully.',
            'data' => $result,
        ]);
    }
}
