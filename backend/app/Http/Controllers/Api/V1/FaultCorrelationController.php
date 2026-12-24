<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Services\Network\FaultCorrelationService;
use App\Services\Tenant\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P2-3: Fault Correlation & Root Cause Analysis Controller
 *
 * Thin controller: validates input, delegates to FaultCorrelationService,
 * returns consistent JSON envelopes. All endpoints are tenant-scoped and
 * rate-limited via the api-v1 throttle in routes/api.php.
 */
class FaultCorrelationController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        protected FaultCorrelationService $correlationService,
        protected TenantContext $tenantContext
    ) {}

    /**
     * Create a fault correlation event from related alarm IDs.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'correlation_type' => ['sometimes', 'string', 'max:64'],
            'source_alarm_ids' => ['sometimes', 'array'],
            'source_alarm_ids.*' => ['string', 'max:64'],
            'root_cause_alarm_id' => ['sometimes', 'string', 'max:64'],
            'confidence_score' => ['sometimes', 'numeric', 'between:0,1'],
            'affected_resources' => ['sometimes', 'array'],
            'affected_resources.*' => ['string', 'max:128'],
            'ai_analysis' => ['sometimes', 'string'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $correlation = $this->correlationService->correlate($tenantId, [
            'tenant_id' => $tenantId,
            'correlation_type' => $data['correlation_type'] ?? 'alarm_cluster',
            'source_alarm_ids' => $data['source_alarm_ids'] ?? [],
            'root_cause_alarm_id' => $data['root_cause_alarm_id'] ?? null,
            'confidence_score' => $data['confidence_score'] ?? null,
            'affected_resources' => $data['affected_resources'] ?? [],
            'ai_analysis' => $data['ai_analysis'] ?? null,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'correlation_id' => $correlation->correlation_id,
                'tenant_id' => $correlation->tenant_id,
                'correlation_type' => $correlation->correlation_type,
                'source_alarm_ids' => $correlation->source_alarm_ids,
                'root_cause_alarm_id' => $correlation->root_cause_alarm_id,
                'confidence_score' => (float) $correlation->confidence_score,
                'status' => $correlation->status,
                'ai_analysis' => $correlation->ai_analysis,
                'affected_resources' => $correlation->affected_resources,
                'created_at' => $correlation->created_at instanceof Carbon
                    ? $correlation->created_at->toISOString()
                    : ($correlation->created_at ?? null),
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * List fault correlations for the active tenant.
     */
    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->resolveStrictTenantId();

        $correlations = $this->correlationService->listCorrelations($tenantId, [
            'status' => $request->query('status'),
            'correlation_type' => $request->query('correlation_type'),
            'per_page' => (int) $request->query('per_page', 25),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $correlations->items(),
            'error' => null,
            'meta' => [
                'current_page' => $correlations->currentPage(),
                'per_page' => $correlations->perPage(),
                'total' => $correlations->total(),
            ],
        ]);
    }

    /**
     * Show a single fault correlation.
     */
    public function show(string $correlationId): JsonResponse
    {
        $tenantId = $this->resolveStrictTenantId();

        $correlation = $this->correlationService->getCorrelation($tenantId, $correlationId);

        if ($correlation === null) {
            return response()->json([
                'status' => 'error',
                'data' => null,
                'error' => 'Fault correlation not found',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'correlation_id' => $correlation->correlation_id,
                'tenant_id' => $correlation->tenant_id,
                'correlation_type' => $correlation->correlation_type,
                'source_alarm_ids' => $correlation->source_alarm_ids,
                'root_cause_alarm_id' => $correlation->root_cause_alarm_id,
                'confidence_score' => (float) $correlation->confidence_score,
                'status' => $correlation->status,
                'ai_analysis' => $correlation->ai_analysis,
                'affected_resources' => $correlation->affected_resources,
                'created_at' => $correlation->created_at instanceof Carbon
                    ? $correlation->created_at->toISOString()
                    : ($correlation->created_at ?? null),
                'updated_at' => $correlation->updated_at instanceof Carbon
                    ? $correlation->updated_at->toISOString()
                    : ($correlation->updated_at ?? null),
            ],
            'error' => null,
        ]);
    }

    /**
     * Update the status of a fault correlation.
     */
    public function updateStatus(Request $request, string $correlationId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', 'in:open,investigating,resolved,false_positive'],
        ]);

        $tenantId = $this->resolveStrictTenantId();

        $updated = $this->correlationService->updateStatus($tenantId, $correlationId, $data['status'], 1);

        if ($updated === null) {
            return response()->json([
                'status' => 'error',
                'data' => null,
                'error' => 'Fault correlation not found',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'correlation_id' => $updated->correlation_id,
                'status' => $updated->status,
                'updated_at' => $updated->updated_at instanceof Carbon
                    ? $updated->updated_at->toISOString()
                    : ($updated->updated_at ?? null),
            ],
            'error' => null,
        ]);
    }

    /**
     * Evaluate active correlation rules (simulation).
     */
    public function evaluateRules(): JsonResponse
    {
        $tenantId = $this->resolveStrictTenantId();

        $result = $this->correlationService->evaluateRules($tenantId);

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'error' => null,
        ]);
    }
}
