<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller as BaseController;
use App\Models\IpAssignmentHistory;
use App\Models\IpPool;
use App\Models\User;
use App\Services\Ipam\IpamAllocatorService;
use App\Services\Ipam\IpamService;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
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
    public function allocate(int $poolId, int $tenantId, string $subscriberId): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'ip_pools.manage')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        // Verify the pool belongs to the user's tenant (or superadmin)
        /** @var IpPool|null $pool */
        $pool = IpPool::where('id', $poolId)
            ->withoutGlobalScopes()
            ->first();

        if (! $pool) {
            return response()->json(['error' => 'IP pool not found'], Response::HTTP_NOT_FOUND);
        }

        // Tenant isolation: non-superadmin can only allocate from their own pools
        $userTenantId = $user->tenant_id ?? 0;
        $userRole = $user->role ?? '';
        if ((int) $userTenantId !== (int) $pool->tenant_id && $userRole !== 'SuperAdmin') {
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
    public function createAssignment(int $tenantId, string $subscriberId, string $framedIp): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'ip_pools.manage')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        // Tenant isolation: non-superadmin can only create assignments for their own tenant
        $userTenantId = $user->tenant_id ?? 0;
        $userRole = $user->role ?? '';
        if ((int) $userTenantId !== (int) $tenantId && $userRole !== 'SuperAdmin') {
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
    public function release(string $framedIp): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'ip_pools.manage')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $subscriberId = $user->subscriber_id;
        $tenantId = $user->tenant_id;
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
    public function checkConflict(string $ip): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'ip_pools.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $result = ipam_check_conflict($ip, $user->tenant_id ?? null);

        return response()->json([
            'status' => $result['has_conflict'] ? 'conflict' : 'no_conflict',
            'has_conflict' => $result['has_conflict'],
            'message' => $result['message'],
            'conflict_ip' => $result['conflict_ip'] ?? null,
            'allocated_to' => $result['allocated_to'] ?? null,
        ]);
    }
}
