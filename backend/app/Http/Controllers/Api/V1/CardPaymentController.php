<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Services\Payment\SslCommerzGateway;
use App\Services\Payment\StripeGateway;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-7: Universal Card Payment Gateway API Controller
 *
 * P0-03 remediation: the invoice looked up for payment initiation is now
 * explicitly tenant-scoped unless the caller is a SuperAdmin with a global
 * context, so a payer cannot initiate payment against another tenant's invoice.
 */
class CardPaymentController extends Controller
{
    public function __construct(
        protected SslCommerzGateway $sslCommerz,
        protected StripeGateway $stripe,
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

    public function initiate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'invoice_id' => 'required|uuid',
            'gateway' => 'required|string|in:sslcommerz,stripe',
        ]);

        $user = Auth::user();
        $invoice = $this->tenantScope(
            Invoice::withoutGlobalScopes()->where('invoice_id', $validated['invoice_id'])
        )->firstOrFail();

        if ($user && ! $this->tenantContext->isSuperAdmin()) {
            if ((int) $invoice->tenant_id !== (int) $user->tenant_id) {
                return response()->json([
                    'error' => 'Forbidden',
                    'message' => 'Cross-tenant payment initiation strictly prohibited',
                ], Response::HTTP_FORBIDDEN);
            }
        }

        $gateway = match ($validated['gateway']) {
            'sslcommerz' => $this->sslCommerz,
            'stripe' => $this->stripe,
            default => throw new InvalidArgumentException('Unsupported gateway: '.$validated['gateway']),
        };

        $result = $gateway->initiatePayment($invoice);

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }

    public function handleSslCommerzIpn(Request $request): JsonResponse
    {
        $payload = $request->all();
        $headers = array_map(fn ($h) => is_array($h) ? (string) reset($h) : (string) $h, $request->headers->all());

        $result = $this->sslCommerz->handleWebhook($payload, $headers);

        $code = ($result['status'] === 'duplicate_ignored') ? 409 : 200;

        return response()->json($result, $code);
    }

    public function handleStripeWebhook(Request $request): JsonResponse
    {
        $payload = $request->all();
        $headers = array_map(fn ($h) => is_array($h) ? (string) reset($h) : (string) $h, $request->headers->all());

        $result = $this->stripe->handleWebhook($payload, $headers);

        $code = ($result['status'] === 'duplicate_ignored') ? 409 : 200;

        return response()->json($result, $code);
    }
}
