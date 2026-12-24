<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Services\Fraud\FraudDetectionService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P2-8: Fraud Detection Controller
 *
 * Thin controller for fraud risk evaluation, case management, and velocity
 * checks. Delegates to FraudDetectionService. Tenant-scoped and rate-limited
 * via the api-v1 throttle in routes/api.php.
 */
class FraudDetectionController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        protected FraudDetectionService $fraudService,
        protected TenantContext $tenantContext
    ) {}

    /**
     * Evaluate a subscriber's fraud risk score.
     */
    public function evaluateRisk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subscriber_id' => ['required', 'string', 'max:64'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $result = $this->fraudService->evaluateRisk($tenantId, $data['subscriber_id']);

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
     * Create a fraud investigation case.
     */
    public function createCase(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subscriber_id' => ['sometimes', 'string', 'max:64'],
            'rule_id' => ['sometimes', 'string', 'max:64'],
            'case_type' => ['required', 'string', 'max:64'],
            'risk_score' => ['sometimes', 'numeric', 'between:0,100'],
            'status' => ['sometimes', 'string', 'max:32'],
            'evidence' => ['sometimes', 'array'],
            'triggered_rules' => ['sometimes', 'array'],
            'investigator_notes' => ['sometimes', 'string'],
            'assigned_to' => ['sometimes', 'string', 'max:128'],
            'financial_impact_bdt' => ['sometimes', 'numeric'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $case = $this->fraudService->createCase($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'case_id' => $case->case_id,
                'tenant_id' => $case->tenant_id,
                'subscriber_id' => $case->subscriber_id,
                'rule_id' => $case->rule_id,
                'case_type' => $case->case_type,
                'risk_score' => (float) $case->risk_score,
                'status' => $case->status,
                'created_at' => $case->created_at?->toISOString(),
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * List open fraud cases.
     */
    public function indexCases(Request $request): JsonResponse
    {
        $tenantId = $this->resolveStrictTenantId();

        $cases = $this->fraudService->listOpenCases($tenantId, [
            'case_type' => $request->query('case_type'),
            'per_page' => (int) $request->query('per_page', 25),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $cases->items(),
            'error' => null,
            'meta' => [
                'current_page' => $cases->currentPage(),
                'per_page' => $cases->perPage(),
                'total' => $cases->total(),
            ],
        ]);
    }

    /**
     * Resolve a fraud case.
     */
    public function resolveCase(Request $request, string $caseId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'string', 'in:open,investigating,resolved,rejected,false_positive'],
            'resolution' => ['sometimes', 'string', 'max:64'],
            'investigator_notes' => ['sometimes', 'string'],
        ]);

        $resolvedBy = 1; // Resolved by system actor in this step
        $tenantId = $this->resolveStrictTenantId();

        $case = $this->fraudService->resolveCase($tenantId, $caseId, $data, $resolvedBy);

        if ($case === null) {
            return response()->json([
                'status' => 'error',
                'data' => null,
                'error' => 'Fraud case not found',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'case_id' => $case->case_id,
                'status' => $case->status,
                'resolution' => $case->resolution,
                'resolved_at' => $case->resolved_at?->toISOString(),
            ],
            'error' => null,
        ]);
    }

    /**
     * Record a velocity check for a subscriber.
     */
    public function recordVelocityCheck(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subscriber_id' => ['required', 'string', 'max:64'],
            'check_type' => ['required', 'string', 'max:64'],
            'count' => ['required', 'integer', 'min:0'],
            'time_window_minutes' => ['required', 'integer', 'min:1'],
            'threshold' => ['required', 'numeric'],
            'window_start' => ['required', 'date'],
            'window_end' => ['required', 'date'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $check = $this->fraudService->recordVelocityCheck($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'check_id' => $check->check_id,
                'subscriber_id' => $check->subscriber_id,
                'check_type' => $check->check_type,
                'count' => (int) $check->count,
                'threshold' => (float) $check->threshold,
                'exceeded' => (bool) $check->exceeded,
                'window_start' => $check->window_start?->toISOString(),
                'window_end' => $check->window_end?->toISOString(),
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }
}
