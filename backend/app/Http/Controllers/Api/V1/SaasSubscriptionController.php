<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SaasPlan;
use App\Services\Saas\SaasSubscriptionService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P2-6: SaaS Subscription Management Controller
 *
 * Thin controller for SaaS plans, subscriptions, usage metering, and
 * invoicing. Delegates to SaasSubscriptionService. Tenant-scoped and
 * rate-limited via the api-v1 throttle in routes/api.php.
 */
class SaasSubscriptionController extends Controller
{
    public function __construct(
        protected SaasSubscriptionService $saasService,
        protected TenantContext $tenantContext
    ) {}

    /**
     * Create a SaaS plan.
     */
    public function storePlan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'slug' => ['required', 'string', 'max:64'],
            'description' => ['sometimes', 'string', 'max:512'],
            'monthly_price_bdt' => ['required', 'numeric'],
            'annual_price_bdt' => ['sometimes', 'numeric'],
            'features' => ['sometimes', 'array'],
            'limits' => ['sometimes', 'array'],
            'billing_cycle' => ['sometimes', 'string', 'max:16'],
            'is_active' => ['sometimes', 'boolean'],
            'is_public' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer'],
        ]);

        $plan = $this->saasService->createPlan($data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'plan_id' => $plan->plan_id,
                'name' => $plan->name,
                'slug' => $plan->slug,
                'monthly_price_bdt' => (float) $plan->monthly_price_bdt,
                'annual_price_bdt' => $plan->annual_price_bdt ? (float) $plan->annual_price_bdt : null,
                'billing_cycle' => $plan->billing_cycle,
                'is_active' => $plan->is_active,
                'is_public' => $plan->is_public,
                'created_at' => $plan->created_at?->toISOString(),
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * List SaaS plans.
     */
    public function indexPlans(): JsonResponse
    {
        // Plans are global (no tenant scope) per SaasPlan model definition.
        $plans = SaasPlan::orderBy('sort_order')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $plans->map(function (SaasPlan $p): array {
                return [
                    'plan_id' => $p->plan_id,
                    'name' => $p->name,
                    'slug' => $p->slug,
                    'monthly_price_bdt' => (float) $p->monthly_price_bdt,
                    'annual_price_bdt' => $p->annual_price_bdt ? (float) $p->annual_price_bdt : null,
                    'billing_cycle' => $p->billing_cycle,
                    'is_active' => $p->is_active,
                    'is_public' => $p->is_public,
                ];
            })->toArray(),
            'error' => null,
        ]);
    }

    /**
     * Subscribe a subscriber to a plan.
     */
    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'string', 'max:64'],
            'subscriber_id' => ['required', 'string', 'max:64'],
            'status' => ['sometimes', 'string', 'max:32'],
            'current_price_bdt' => ['sometimes', 'numeric'],
            'billing_cycle' => ['sometimes', 'string', 'max:16'],
            'current_period_start' => ['sometimes', 'date'],
            'current_period_end' => ['sometimes', 'date'],
            'trial_ends_at' => ['sometimes', 'date'],
            'metadata' => ['sometimes', 'array'],
        ]);

        $tenantId = (string) ($this->tenantContext->getTenantId() ?? 1);

        /** @var string $tenantId */
        $subscription = $this->saasService->subscribe($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'subscription_id' => $subscription->subscription_id,
                'tenant_id' => $subscription->tenant_id,
                'plan_id' => $subscription->plan_id,
                'subscriber_id' => $subscription->subscriber_id,
                'status' => $subscription->status,
                'current_price_bdt' => (float) $subscription->current_price_bdt,
                'current_period_start' => $subscription->current_period_start !== null ? \Carbon\Carbon::parse($subscription->current_period_start)->toISOString() : null,
                'current_period_end' => $subscription->current_period_end !== null ? \Carbon\Carbon::parse($subscription->current_period_end)->toISOString() : null,
                'created_at' => $subscription->created_at !== null ? \Carbon\Carbon::parse($subscription->created_at)->toISOString() : null,
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Record usage for a subscription.
     */
    public function recordUsage(Request $request, string $subscriptionId): JsonResponse
    {
        $data = $request->validate([
            'metric_name' => ['required', 'string', 'max:64'],
            'quantity' => ['required', 'numeric'],
            'unit' => ['sometimes', 'string', 'max:16'],
            'recorded_at' => ['sometimes', 'date'],
            'metadata' => ['sometimes', 'array'],
        ]);

        $tenantId = (string) ($this->tenantContext->getTenantId() ?? 1);

        /** @var array{subscription_id: string, metric_name: string, quantity: float|string, unit?: string|null, recorded_at?: string|null, metadata?: array|null} $usageData */
        $usageData = [
            'subscription_id' => $subscriptionId,
            'metric_name' => $data['metric_name'],
            'quantity' => $data['quantity'],
            'unit' => $data['unit'] ?? null,
            'recorded_at' => $data['recorded_at'] ?? null,
            'metadata' => $data['metadata'] ?? null,
        ];

        $record = $this->saasService->recordUsage($tenantId, $usageData);

        return response()->json([
            'status' => 'success',
            'data' => [
                'usage_id' => $record->usage_id,
                'subscription_id' => $record->subscription_id,
                'metric_name' => $record->metric_name,
                'quantity' => (float) $record->quantity,
                'unit' => $record->unit,
                'recorded_at' => $record->recorded_at !== null ? \Carbon\Carbon::parse($record->recorded_at)->toISOString() : null,
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Generate an invoice for a subscription.
     */
    public function generateInvoice(string $subscriptionId): JsonResponse
    {
        $tenantId = (string) ($this->tenantContext->getTenantId() ?? 1);

        /** @var string $tenantId */
        $result = $this->saasService->generateInvoice($tenantId, $subscriptionId);

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Cancel a subscription.
     */
    public function cancel(Request $request, string $subscriptionId): JsonResponse
    {
        $data = $request->validate([
            'cancel_reason' => ['required', 'string', 'max:256'],
        ]);

        $tenantId = (string) ($this->tenantContext->getTenantId() ?? 1);

        /** @var string $tenantId */
        $subscription = $this->saasService->cancelSubscription($tenantId, $subscriptionId, $data['cancel_reason']);

        if ($subscription === null) {
            return response()->json([
                'status' => 'error',
                'data' => null,
                'error' => 'Subscription not found',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'subscription_id' => $subscription->subscription_id,
                'status' => $subscription->status,
                'cancelled_at' => $subscription->cancelled_at !== null ? \Carbon\Carbon::parse($subscription->cancelled_at)->toISOString() : null,
                'cancel_reason' => $subscription->cancel_reason,
            ],
            'error' => null,
        ]);
    }

    /**
     * Get a usage report for a subscription.
     */
    public function usageReport(Request $request, string $subscriptionId): JsonResponse
    {
        $data = $request->validate([
            'period' => ['required', 'string', 'max:32'],
        ]);

        $tenantId = (string) ($this->tenantContext->getTenantId() ?? 1);

        /** @var string $tenantId */
        $result = $this->saasService->getUsageReport($tenantId, $subscriptionId, $data['period']);

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'error' => null,
        ]);
    }
}
