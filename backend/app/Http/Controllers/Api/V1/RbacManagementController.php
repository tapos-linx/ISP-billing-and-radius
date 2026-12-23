<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PermissionRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Rbac\RbacManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/**
 * RBAC Management Controller
 *
 * Provides API endpoints for dynamic role and permission management.
 * Requires SuperAdmin role.
 */
class RbacManagementController extends Controller
{
    protected RbacManagementService $rbacManagement;

    public function __construct(RbacManagementService $rbacManagement)
    {
        $this->rbacManagement = $rbacManagement;
    }

    // ==================== Roles ====================

    /**
     * List all roles with permissions.
     */
    public function rolesIndex(): JsonResponse
    {
        /** @var \Illuminate\Database\Eloquent\Collection<int, Role> $roles */
        $roles = $this->rbacManagement->getAllRoles();

        return response()->json([
            'success' => true,
            'data' => $roles->map(function (Role $role) {
                return [
                    'id' => $role->id,
                    'name' => $role->name,
                    'display_name' => $role->display_name,
                    'description' => $role->description,
                    'is_system' => $role->is_system,
                    'tenant_id' => $role->tenant_id,
                    'permissions' => $this->formatPermissions($role->permissions),
                    'users_count' => $role->users()->count(),
                    'created_at' => $role->created_at?->toIso8601String(),
                ];
            }),
            'error' => null,
        ], 200);
    }

    /**
     * Show a specific role.
     */
    public function rolesShow(int $roleId): JsonResponse
    {
        /** @var Role|null $role */
        $role = $this->rbacManagement->getRole($roleId);

        if (! $role) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Role not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $role->id,
                'name' => $role->name,
                'display_name' => $role->display_name,
                'description' => $role->description,
                'is_system' => $role->is_system,
                'tenant_id' => $role->tenant_id,
                'permissions' => $this->formatPermissions($role->permissions),
                'users' => $this->formatUsers($role->users),
                'created_at' => $role->created_at?->toIso8601String(),
            ],
            'error' => null,
        ], 200);
    }

    /**
     * Create a new role.
     */
    public function rolesStore(PermissionRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $role = $this->rbacManagement->createRole($validated);

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'display_name' => $role->display_name,
                ],
                'error' => null,
            ], 201);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Update a role.
     */
    public function rolesUpdate(PermissionRequest $request, int $roleId): JsonResponse
    {
        $validated = $request->validated();

        try {
            $role = $this->rbacManagement->updateRole($roleId, $validated);

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'display_name' => $role->display_name,
                ],
                'error' => null,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Delete a role.
     */
    public function rolesDestroy(int $roleId): JsonResponse
    {
        try {
            $this->rbacManagement->deleteRole($roleId);

            return response()->json([
                'success' => true,
                'data' => null,
                'error' => null,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    // ==================== Permissions ====================

    /**
     * List all permissions.
     */
    public function permissionsIndex(): JsonResponse
    {
        /** @var \Illuminate\Database\Eloquent\Collection<int, Permission> $permissions */
        $permissions = $this->rbacManagement->getAllPermissions();

        return response()->json([
            'success' => true,
            'data' => $permissions->map(function (Permission $perm) {
                return [
                    'id' => $perm->id,
                    'name' => $perm->name,
                    'display_name' => $perm->display_name,
                    'description' => $perm->description,
                    'category' => $perm->category,
                    'is_system' => $perm->is_system,
                    'roles_count' => $perm->roles()->count(),
                    'created_at' => $perm->created_at?->toIso8601String(),
                ];
            }),
            'error' => null,
        ], 200);
    }

    /**
     * Show a specific permission.
     */
    public function permissionsShow(int $permissionId): JsonResponse
    {
        /** @var Permission|null $permission */
        $permission = $this->rbacManagement->getPermission($permissionId);

        if (! $permission) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Permission not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $permission->id,
                'name' => $permission->name,
                'display_name' => $permission->display_name,
                'description' => $permission->description,
                'category' => $permission->category,
                'is_system' => $permission->is_system,
                'roles' => $this->formatRoles($permission->roles),
                'created_at' => $permission->created_at?->toIso8601String(),
            ],
            'error' => null,
        ], 200);
    }

    /**
     * Create a new permission.
     */
    public function permissionsStore(PermissionRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $permission = $this->rbacManagement->createPermission($validated);

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $permission->id,
                    'name' => $permission->name,
                    'display_name' => $permission->display_name,
                ],
                'error' => null,
            ], 201);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Update a permission.
     */
    public function permissionsUpdate(PermissionRequest $request, int $permissionId): JsonResponse
    {
        $validated = $request->validated();

        try {
            $permission = $this->rbacManagement->updatePermission($permissionId, $validated);

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $permission->id,
                    'name' => $permission->name,
                    'display_name' => $permission->display_name,
                ],
                'error' => null,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Delete a permission.
     */
    public function permissionsDestroy(int $permissionId): JsonResponse
    {
        try {
            $this->rbacManagement->deletePermission($permissionId);

            return response()->json([
                'success' => true,
                'data' => null,
                'error' => null,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    // ==================== Role-Permission Management ====================

    /**
     * Assign permissions to a role.
     */
    public function assignPermissionsToRole(int $roleId, PermissionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $permissionIds = $validated['permission_ids'] ?? [];

        try {
            $role = $this->rbacManagement->assignPermissionsToRole($roleId, $permissionIds);

            return response()->json([
                'success' => true,
                'data' => [
                    'role_id' => $role->id,
                    'permissions' => $role->permissions->pluck('id'),
                ],
                'error' => null,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Revoke permissions from a role.
     */
    public function revokePermissionsFromRole(int $roleId, PermissionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $permissionIds = $validated['permission_ids'] ?? [];

        try {
            $role = $this->rbacManagement->revokePermissionsFromRole($roleId, $permissionIds);

            return response()->json([
                'success' => true,
                'data' => [
                    'role_id' => $role->id,
                    'permissions' => $role->permissions->pluck('id'),
                ],
                'error' => null,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    // ==================== User-Role Management ====================

    /**
     * List all users with roles.
     */
    public function usersIndex(): JsonResponse
    {
        /** @var \Illuminate\Database\Eloquent\Collection<int, User> $users */
        $users = $this->rbacManagement->getAllUsersWithRoles();

        return response()->json([
            'success' => true,
            'data' => $users->map(function (User $user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'tenant_id' => $user->tenant_id,
                    'roles' => $this->formatRoles($user->roles),
                    'created_at' => $user->created_at?->toIso8601String(),
                ];
            }),
            'error' => null,
        ], 200);
    }

    /**
     * Assign role to user.
     */
    public function assignRoleToUser(int $userId, PermissionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $roleId = $validated['role_id'] ?? 0;

        try {
            $user = $this->rbacManagement->assignRoleToUser($userId, $roleId);

            return response()->json([
                'success' => true,
                'data' => [
                    'user_id' => $user->id,
                    'roles' => $user->roles->pluck('id'),
                ],
                'error' => null,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Revoke role from user.
     */
    public function revokeRoleFromUser(int $userId, int $roleId): JsonResponse
    {
        try {
            $user = $this->rbacManagement->revokeRoleFromUser($userId, $roleId);

            return response()->json([
                'success' => true,
                'data' => [
                    'user_id' => $user->id,
                    'roles' => $user->roles->pluck('id'),
                ],
                'error' => null,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Sync user roles (replace all).
     */
    public function syncUserRoles(int $userId, PermissionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $roleIds = $validated['role_ids'] ?? [];

        try {
            $user = $this->rbacManagement->syncUserRoles($userId, $roleIds);

            return response()->json([
                'success' => true,
                'data' => [
                    'user_id' => $user->id,
                    'roles' => $user->roles->pluck('id'),
                ],
                'error' => null,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    // ==================== Audit Trail ====================

    /**
     * Get RBAC audit trail.
     */
    public function auditTrail(): JsonResponse
    {
        $limit = (int) request('limit', 100);
        /** @var Collection<int, \stdClass> $audit */
        $audit = $this->rbacManagement->getAuditTrail($limit);

        return response()->json([
            'success' => true,
            'data' => $audit->map(function (\stdClass $log) {
                return [
                    'id' => $log->id,
                    'action' => $log->action,
                    'entity_type' => $log->entity_type,
                    'entity_id' => $log->entity_id,
                    'details' => json_decode((string) $log->details, true),
                    'user_id' => $log->user_id,
                    'tenant_id' => $log->tenant_id,
                    'created_at' => $log->created_at,
                ];
            }),
            'error' => null,
        ], 200);
    }

    /**
     * @param  iterable<mixed>  $permissions
     * @return list<array{id: int, name: string, display_name: string|null, category: string|null}>
     */
    private function formatPermissions(iterable $permissions): array
    {
        $result = [];
        foreach ($permissions as $permission) {
            if (! $permission instanceof Permission) {
                continue;
            }
            $result[] = [
                'id' => (int) $permission->id,
                'name' => (string) $permission->name,
                'display_name' => $permission->display_name,
                'category' => $permission->category,
            ];
        }

        return $result;
    }

    /**
     * @param  iterable<mixed>  $users
     * @return list<array{id: int, name: string, email: string}>
     */
    private function formatUsers(iterable $users): array
    {
        $result = [];
        foreach ($users as $user) {
            if (! $user instanceof User) {
                continue;
            }
            $result[] = [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'email' => (string) $user->email,
            ];
        }

        return $result;
    }

    /**
     * @param  iterable<mixed>  $roles
     * @return list<array{id: int, name: string, display_name: string|null}>
     */
    private function formatRoles(iterable $roles): array
    {
        $result = [];
        foreach ($roles as $role) {
            if (! $role instanceof Role) {
                continue;
            }
            $result[] = [
                'id' => (int) $role->id,
                'name' => (string) $role->name,
                'display_name' => $role->display_name,
            ];
        }

        return $result;
    }
}
