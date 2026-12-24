<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Services\Credit\CreditRiskService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P2-9: Credit-Risk Monitoring Controller
 *
 * Thin controller for credit profiles, scoring, alerts, payment behavior,
 * and collection strategies. Delegates to CreditRiskService. Tenant-scoped
 * and rate-limited via the api-v1 throttle in routes/api.php.
 */
class CreditRiskController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        protected CreditRiskService $creditService,
        protected TenantContext $tenantContext
    ) {}

    /**
     * Calculate a subscriber's credit score and tier.
     */
    public function calculateScore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subscriber_id' => ['required', 'string', 'max:64'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $result = $this->creditService->calculateScore($tenantId, $data['subscriber_id']);

        if (isset($result['error'])) {
            return response()->json([
                'status' => 'error',
                'data' => null,
                'error' => $result['error'],
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'error' => null,
        ]);
    }

    /**
     * Get a subscriber's credit profile.
     */
    public function profile(string $subscriberId): JsonResponse
    {
        $tenantId = $this->resolveStrictTenantId();

        $profile = $this->creditService->getProfile($tenantId, $subscriberId);

        if ($profile === null) {
            return response()->json([
                'status' => 'error',
                'data' => null,
                'error' => 'Credit profile not found',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'profile_id' => $profile->profile_id,
                'subscriber_id' => $profile->subscriber_id,
                'credit_score' => (float) $profile->credit_score,
                'credit_tier' => $profile->credit_tier,
                'credit_limit_bdt' => (float) $profile->credit_limit_bdt,
                'available_credit_bdt' => (float) $profile->available_credit_bdt,
                'risk_factors' => $profile->risk_factors,
                'last_calculated_at' => $profile->last_calculated_at?->toISOString(),
            ],
            'error' => null,
        ]);
    }

    /**
     * Create a credit risk alert.
     */
    public function createAlert(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subscriber_id' => ['required', 'string', 'max:64'],
            'alert_type' => ['required', 'string', 'max:64'],
            'severity' => ['sometimes', 'string', 'max:16'],
            'message' => ['required', 'string'],
            'context' => ['sometimes', 'array'],
            'acknowledged_by' => ['sometimes', 'string', 'max:64'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $alert = $this->creditService->createAlert($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'alert_id' => $alert->alert_id,
                'subscriber_id' => $alert->subscriber_id,
                'alert_type' => $alert->alert_type,
                'severity' => $alert->severity,
                'message' => $alert->message,
                'acknowledged' => (bool) $alert->acknowledged,
                'created_at' => $alert->created_at?->toISOString(),
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Acknowledge a credit risk alert.
     */
    public function acknowledgeAlert(string $alertId): JsonResponse
    {
        $tenantId = $this->resolveStrictTenantId();

        $alert = $this->creditService->acknowledgeAlert($tenantId, $alertId, 1);

        if ($alert === null) {
            return response()->json([
                'status' => 'error',
                'data' => null,
                'error' => 'Alert not found',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'alert_id' => $alert->alert_id,
                'acknowledged' => (bool) $alert->acknowledged,
                'acknowledged_at' => $alert->acknowledged_at?->toISOString(),
            ],
            'error' => null,
        ]);
    }

    /**
     * Record a payment behavior pattern.
     */
    public function recordPaymentBehavior(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subscriber_id' => ['required', 'string', 'max:64'],
            'pattern_type' => ['required', 'string', 'max:64'],
            'value' => ['required', 'numeric'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date'],
            'details' => ['sometimes', 'array'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $pattern = $this->creditService->recordPaymentBehavior($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'pattern_id' => $pattern->pattern_id,
                'subscriber_id' => $pattern->subscriber_id,
                'pattern_type' => $pattern->pattern_type,
                'value' => (float) $pattern->value,
                'period_start' => $pattern->period_start?->toISOString(),
                'period_end' => $pattern->period_end?->toISOString(),
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Create or update a collection strategy.
     */
    public function setStrategy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'credit_tier' => ['required', 'string', 'max:32'],
            'days_overdue_min' => ['required', 'integer', 'min:0'],
            'days_overdue_max' => ['required', 'integer', 'min:0'],
            'actions' => ['required', 'array'],
            'actions.*' => ['string', 'max:128'],
            'is_active' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $strategy = $this->creditService->setCollectionStrategy($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'strategy_id' => $strategy->strategy_id,
                'name' => $strategy->name,
                'credit_tier' => $strategy->credit_tier,
                'days_overdue_min' => (int) $strategy->days_overdue_min,
                'days_overdue_max' => (int) $strategy->days_overdue_max,
                'is_active' => (bool) $strategy->is_active,
                'priority' => (int) $strategy->priority,
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * List active collection strategies.
     */
    public function strategies(): JsonResponse
    {
        $tenantId = $this->resolveStrictTenantId();

        $strategies = $this->creditService->listStrategies($tenantId);
        $data = [];
        foreach ($strategies as $s) {
            $data[] = [
                'strategy_id' => $s->strategy_id,
                'name' => $s->name,
                'credit_tier' => $s->credit_tier,
                'days_overdue_min' => (int) $s->days_overdue_min,
                'days_overdue_max' => (int) $s->days_overdue_max,
                'actions' => $s->actions,
                'is_active' => (bool) $s->is_active,
                'priority' => (int) $s->priority,
            ];
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'error' => null,
        ]);
    }
}
