<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Services\Finance\FinancialAnomalyService;
use App\Services\Tenant\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P2-10: Financial Anomaly Detection Controller
 *
 * Thin controller for anomaly rules, detection runs, anomaly records, revenue
 * leakage tracking, and reconciliation gaps. Delegates to
 * FinancialAnomalyService. Tenant-scoped and rate-limited via the api-v1
 * throttle in routes/api.php.
 */
class FinancialAnomalyController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        protected FinancialAnomalyService $financeService,
        protected TenantContext $tenantContext
    ) {}

    /**
     * Create a financial anomaly detection rule.
     */
    public function createRule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'category' => ['required', 'string', 'max:64'],
            'description' => ['sometimes', 'string'],
            'detection_config' => ['sometimes', 'array'],
            'threshold_value' => ['required', 'numeric'],
            'threshold_operator' => ['sometimes', 'string', 'in:>,<,>=,<=,==,!='],
            'lookback_days' => ['sometimes', 'integer', 'min:1'],
            'severity' => ['sometimes', 'string', 'max:16'],
            'is_active' => ['sometimes', 'boolean'],
            'notification_channels' => ['sometimes', 'array'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $rule = $this->financeService->createRule($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'rule_id' => $rule->rule_id,
                'name' => $rule->name,
                'category' => $rule->category,
                'threshold_value' => (float) $rule->threshold_value,
                'threshold_operator' => $rule->threshold_operator,
                'lookback_days' => (int) $rule->lookback_days,
                'severity' => $rule->severity,
                'is_active' => (bool) $rule->is_active,
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Run anomaly detection (simulation).
     */
    public function detect(): JsonResponse
    {
        $tenantId = $this->resolveStrictTenantId();

        $result = $this->financeService->detectAnomalies($tenantId);

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'error' => null,
        ]);
    }

    /**
     * Record a detected financial anomaly.
     */
    public function recordAnomaly(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rule_id' => ['sometimes', 'string', 'max:64'],
            'entity_type' => ['required', 'string', 'max:64'],
            'entity_id' => ['required', 'string', 'max:64'],
            'anomaly_type' => ['required', 'string', 'max:64'],
            'expected_value' => ['required', 'numeric'],
            'actual_value' => ['required', 'numeric'],
            'deviation_pct' => ['required', 'numeric'],
            'financial_impact_bdt' => ['sometimes', 'numeric'],
            'severity' => ['sometimes', 'string', 'max:16'],
            'status' => ['sometimes', 'string', 'max:32'],
            'context' => ['sometimes', 'array'],
            'assigned_to' => ['sometimes', 'string', 'max:64'],
            'detected_at' => ['sometimes', 'date'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $anomaly = $this->financeService->recordAnomaly($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'anomaly_id' => $anomaly->anomaly_id,
                'tenant_id' => $anomaly->tenant_id,
                'entity_type' => $anomaly->entity_type,
                'entity_id' => $anomaly->entity_id,
                'anomaly_type' => $anomaly->anomaly_type,
                'deviation_pct' => (float) $anomaly->deviation_pct,
                'financial_impact_bdt' => (float) $anomaly->financial_impact_bdt,
                'severity' => $anomaly->severity,
                'status' => $anomaly->status,
                'detected_at' => is_null($anomaly->detected_at) ? null : ($anomaly->detected_at instanceof Carbon ? $anomaly->detected_at->toISOString() : $anomaly->detected_at),
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Investigate/resolve an anomaly.
     */
    public function investigate(Request $request, string $anomalyId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'string', 'in:open,investigating,resolved,false_positive'],
            'resolution' => ['sometimes', 'string', 'max:64'],
            'investigator_notes' => ['sometimes', 'string'],
            'assigned_to' => ['sometimes', 'string', 'max:64'],
        ]);

        $investigatorId = 1;
        $tenantId = $this->resolveStrictTenantId();

        $anomaly = $this->financeService->investigateAnomaly($tenantId, $anomalyId, $data, $investigatorId);

        if ($anomaly === null) {
            return response()->json([
                'status' => 'error',
                'data' => null,
                'error' => 'Anomaly not found',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'anomaly_id' => $anomaly->anomaly_id,
                'status' => $anomaly->status,
                'resolution' => $anomaly->resolution,
                'resolved_at' => is_null($anomaly->resolved_at) ? null : ($anomaly->resolved_at instanceof Carbon ? $anomaly->resolved_at->toISOString() : $anomaly->resolved_at),
            ],
            'error' => null,
        ]);
    }

    /**
     * Track a revenue leakage incident.
     */
    public function trackLeakage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'leakage_category' => ['required', 'string', 'max:64'],
            'description' => ['required', 'string'],
            'estimated_monthly_loss_bdt' => ['required', 'numeric'],
            'confirmed_loss_bdt' => ['sometimes', 'numeric'],
            'status' => ['sometimes', 'string', 'max:32'],
            'evidence' => ['sometimes', 'array'],
            'remediation_plan' => ['sometimes', 'array'],
            'detected_at' => ['sometimes', 'date'],
            'resolved_at' => ['sometimes', 'date'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $tracker = $this->financeService->trackLeakage($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'tracker_id' => $tracker->tracker_id,
                'tenant_id' => $tracker->tenant_id,
                'leakage_category' => $tracker->leakage_category,
                'estimated_monthly_loss_bdt' => (float) $tracker->estimated_monthly_loss_bdt,
                'status' => $tracker->status,
                'detected_at' => is_null($tracker->detected_at) ? null : ($tracker->detected_at instanceof Carbon ? $tracker->detected_at->toISOString() : $tracker->detected_at),
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Record a billing reconciliation gap.
     */
    public function reconcileGap(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source_system' => ['required', 'string', 'max:64'],
            'target_system' => ['required', 'string', 'max:64'],
            'reconciliation_type' => ['required', 'string', 'max:64'],
            'source_total_bdt' => ['required', 'numeric'],
            'target_total_bdt' => ['required', 'numeric'],
            'source_count' => ['required', 'integer', 'min:0'],
            'target_count' => ['required', 'integer', 'min:0'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date'],
            'status' => ['sometimes', 'string', 'max:32'],
            'sample_discrepancies' => ['sometimes', 'array'],
            'detected_at' => ['sometimes', 'date'],
            'resolved_at' => ['sometimes', 'date'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $gap = $this->financeService->reconcileGap($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'gap_id' => $gap->gap_id,
                'source_system' => $gap->source_system,
                'target_system' => $gap->target_system,
                'variance_bdt' => (float) $gap->variance_bdt,
                'variance_pct' => (float) $gap->variance_pct,
                'status' => $gap->status,
                'detected_at' => is_null($gap->detected_at) ? null : ($gap->detected_at instanceof Carbon ? $gap->detected_at->toISOString() : $gap->detected_at),
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * List open anomalies.
     */
    public function indexAnomalies(Request $request): JsonResponse
    {
        $tenantId = $this->resolveStrictTenantId();

        $anomalies = $this->financeService->listOpenAnomalies($tenantId, [
            'severity' => $request->query('severity'),
            'per_page' => (int) $request->query('per_page', 25),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $anomalies->items(),
            'error' => null,
            'meta' => [
                'current_page' => $anomalies->currentPage(),
                'per_page' => $anomalies->perPage(),
                'total' => $anomalies->total(),
            ],
        ]);
    }
}
