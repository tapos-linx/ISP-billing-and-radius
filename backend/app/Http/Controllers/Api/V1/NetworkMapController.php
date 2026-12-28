<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Services\Network\NetworkMapService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 5 Task 2: Read-only JSON network map and outage-impact lookup endpoints.
 *
 * Strictly scoped to the authenticated actor's tenant_id (or explicit tenant_id
 * for SuperAdmin) and authorized for NOC/Admin/SuperAdmin via `nas.view`.
 */
class NetworkMapController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        private readonly NetworkMapService $mapService,
        private readonly RbacService $rbacService,
    ) {}

    public function map(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['nullable', 'integer', 'min:1'],
            'pop_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'in:active,inactive,maintenance,outage,degraded,cut'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.NetworkMapService::MAX_PER_PAGE],
            'page' => ['nullable', 'integer', 'min:1'],
            'include_subscribers' => ['nullable', 'boolean'],
        ]);

        $user = Auth::user();
        if ($user === null) {
            abort(Response::HTTP_UNAUTHORIZED, 'Authentication required.');
        }

        if (! $this->rbacService->can($user, 'nas.view')) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Insufficient permissions to view network map.',
            ], Response::HTTP_FORBIDDEN);
        }

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        PostgresTenantGuc::set($tenantId);

        $map = $this->mapService->buildMap($tenantId, [
            'pop_id' => isset($validated['pop_id']) ? (int) $validated['pop_id'] : null,
            'status' => $validated['status'] ?? null,
            'per_page' => isset($validated['per_page']) ? (int) $validated['per_page'] : NetworkMapService::DEFAULT_PER_PAGE,
            'page' => isset($validated['page']) ? (int) $validated['page'] : 1,
            'include_subscribers' => array_key_exists('include_subscribers', $validated)
                ? (bool) $validated['include_subscribers']
                : true,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $map,
        ]);
    }

    public function outageImpact(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => ['nullable', 'integer', 'min:1'],
            'pop_id' => ['nullable', 'integer', 'min:1', 'required_without:olt_id'],
            'olt_id' => ['nullable', 'integer', 'min:1', 'required_without:pop_id'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.NetworkMapService::MAX_PER_PAGE],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        if (isset($validated['pop_id']) && isset($validated['olt_id'])) {
            return response()->json([
                'error' => 'Unprocessable Entity',
                'message' => 'Provide either pop_id or olt_id, not both.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user = Auth::user();
        if ($user === null) {
            abort(Response::HTTP_UNAUTHORIZED, 'Authentication required.');
        }

        if (! $this->rbacService->can($user, 'nas.view')) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Insufficient permissions to perform outage-impact lookup.',
            ], Response::HTTP_FORBIDDEN);
        }

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        PostgresTenantGuc::set($tenantId);

        $popId = isset($validated['pop_id']) ? (int) $validated['pop_id'] : null;
        $oltId = isset($validated['olt_id']) ? (int) $validated['olt_id'] : null;

        $impact = $this->mapService->lookupOutageImpact(
            tenantId: $tenantId,
            popId: $popId,
            oltId: $oltId,
            perPage: isset($validated['per_page']) ? (int) $validated['per_page'] : NetworkMapService::DEFAULT_PER_PAGE,
            page: isset($validated['page']) ? (int) $validated['page'] : 1,
        );

        if ($impact === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => $popId !== null ? 'POP not found.' : 'OLT not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'data' => $impact,
        ]);
    }
}
