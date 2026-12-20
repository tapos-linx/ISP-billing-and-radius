<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller as BaseController;
use App\Models\IpAssignmentHistory;
use App\Models\IpPool;
use App\Services\Ipam\IpamAllocatorService;
use App\Services\Ipam\IpamService;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

use function ipam_check_conflict;

use Symfony\Component\HttpFoundation\Response;

/**
 * P0-3: IPAM Endpoints — Tenant-isolated IP address management
 *
 * All endpoints enforce tenant boundary via the TenantScope global scope
 * and the RbacService cross-tenant check. Only SuperAdmin can bypass tenant limits.
 */
class IpamController extends BaseController
{
    use ResolvesStrictTenantContext;

    public function __construct(
        private readonly RbacService $rbacService,
        private readonly IpamAllocatorService $allocatorService,
        private readonly IpamService $ipamService
    ) {}

    /**
     * List IP pools visible to the authenticated user's tenant.
     */
    public function index(): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'ip_pools.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $pools = IpPool::query()->get();

        return response()->json([
            'status' => 'success',
            'pools' => $pools,
        ]);
    }

    /**
     * Allocate the next available IP from a given IP pool.
     *
     * Uses exclusive row locking via IpamAllocatorService.
     * Enforces tenant isolation — tenant can only allocate from their own pools.
     */
    public function allocate(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'ip_pools.manage')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'pool_id' => ['required', 'integer'],
            'subscriber_id' => ['required', 'string'],
            'tenant_id' => ['nullable', 'integer'],
        ]);

        $poolId = (int) $validated['pool_id'];
        $subscriberId = (string) $validated['subscriber_id'];
        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);

        // Verify the pool belongs to the user's tenant (or superadmin)
        /** @var IpPool|null $pool */
        $pool = IpPool::where('id', $poolId)
            ->withoutGlobalScopes()
            ->first();

        if (! $pool) {
            return response()->json(['error' => 'IP pool not found'], Response::HTTP_NOT_FOUND);
        }

        // Tenant isolation: non-superadmin can only allocate from their own pools
        $userTenantId = (int) ($user->tenant_id ?? 0);
        $isSuperAdmin = $user !== null && $user->isSuperAdmin();
        if (! $isSuperAdmin && ($userTenantId !== (int) $pool->tenant_id || $userTenantId !== $tenantId)) {
            return response()->json(['error' => 'Access denied: pool does not belong to your tenant'], Response::HTTP_FORBIDDEN);
        }

        try {
            $ip = $this->allocatorService->allocateNextIp($poolId, $subscriberId, $tenantId);

            return response()->json([
                'status' => 'success',
                'ip' => $ip,
                'pool_name' => $pool->pool_name,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Create a new IP assignment record.
     *
     * Uses IpamService to record the assignment in immutable audit history.
     * Enforces tenant isolation.
     */
    public function createAssignment(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'ip_pools.manage')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'tenant_id' => ['nullable', 'integer'],
            'subscriber_id' => ['required', 'string'],
            'framed_ip' => ['required', 'ip'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $subscriberId = (string) $validated['subscriber_id'];
        $framedIp = (string) $validated['framed_ip'];

        // Tenant isolation: non-superadmin can only create assignments for their own tenant
        $userTenantId = (int) ($user->tenant_id ?? 0);
        $isSuperAdmin = $user !== null && $user->isSuperAdmin();
        if (! $isSuperAdmin && $userTenantId !== $tenantId) {
            return response()->json(['error' => 'Access denied: cannot create assignment for another tenant'], Response::HTTP_FORBIDDEN);
        }

        try {
            $this->ipamService->recordIpAssignment(
                subscriberId: $subscriberId,
                tenantId: $tenantId,
                framedIp: $framedIp,
            );

            return response()->json([
                'status' => 'success',
                'message' => 'IP assignment recorded',
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * List IP assignments visible to the authenticated user's tenant.
     */
    public function assignments(): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'ip_pools.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $assignments = IpAssignmentHistory::query()->get();

        return response()->json([
            'status' => 'success',
            'data' => $assignments,
        ]);
    }

    /**
     * Release an allocated IP address.
     *
     * Uses IpamService to mark the assignment as released in audit history.
     * Enforces tenant isolation.
     */
    public function release(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'ip_pools.manage')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $framedIp = (string) ($request->input('ip') ?? $request->input('framed_ip') ?? '');
        if ($framedIp === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'IP address is required',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $tenantId = $user->isSuperAdmin()
            ? ($request->filled('tenant_id') ? (int) $request->input('tenant_id') : null)
            : (int) $user->tenant_id;

        $subscriberId = $request->filled('subscriber_id') ? (string) $request->input('subscriber_id') : null;
        $result = $this->ipamService->releaseIpAssignment($framedIp, $subscriberId, $tenantId);

        if (! $result) {
            return response()->json([
                'status' => 'error',
                'message' => 'IP assignment not found or already released',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'IP assignment released',
        ]);
    }

    /**
     * Check if an IP address has a conflict (already allocated in another tenant's pool).
     *
     * Uses the ipam_check_conflict helper which enforces tenant isolation
     * via the TenantScope global scope and cross-tenant RBAC checks.
     */
    public function checkConflict(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'ip_pools.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $ip = (string) ($request->query('ip') ?? $request->input('ip') ?? '');
        if ($ip === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'IP address is required',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $result = ipam_check_conflict($ip, $user ? (int) $user->tenant_id : null);

        return response()->json([
            'status' => $result['has_conflict'] ? 'conflict' : 'no_conflict',
            'has_conflict' => $result['has_conflict'],
            'message' => $result['message'],
            'conflict_ip' => $result['conflict_ip'] ?? null,
            'allocated_to' => $result['allocated_to'] ?? null,
        ]);
    }
}
