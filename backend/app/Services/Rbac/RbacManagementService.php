<?php

declare(strict_types=1);

namespace App\Services\Rbac;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * RBAC Management Service
 *
 * Provides dynamic role and permission management capabilities:
 * - Create/update/delete roles
 * - Create/update/delete permissions
 * - Assign/revoke permissions to roles
 * - Assign/revoke roles to users
 * - Audit trail for RBAC changes
 */
class RbacManagementService
{
    /**
     * Get all roles with their permissions.
     *
     * @return Collection<Role>
     */
    public function getAllRoles(): Collection
    {
        return Role::with('permissions')->orderBy('name')->get();
    }

    /**
     * Get a role by ID.
     */
    public function getRole(int $roleId): ?Role
    {
        return Role::with('permissions')->find($roleId);
    }

    /**
     * Get a role by name.
     */
    public function getRoleByName(string $name): ?Role
    {
        return Role::with('permissions')->where('name', $name)->first();
    }

    /**
     * Create a new role.
     *
     * @param  array<string, mixed>  $data
     */
    public function createRole(array $data): Role
    {
        return DB::transaction(function () use ($data) {
            $role = Role::create([
                'name' => $data['name'],
                'display_name' => $data['display_name'] ?? $data['name'],
                'description' => $data['description'] ?? null,
                'is_system' => $data['is_system'] ?? false,
                'tenant_id' => $data['tenant_id'] ?? null,
            ]);

            // Assign permissions if provided
            if (! empty($data['permission_ids'])) {
                $role->permissions()->attach($data['permission_ids']);
            }

            // Log the creation
            $this->logRbacChange('role_created', $role->id, [
                'name' => $role->name,
                'permissions' => $data['permission_ids'] ?? [],
            ]);

            return $role->load('permissions');
        });
    }

    /**
     * Update a role.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateRole(int $roleId, array $data): Role
    {
        $role = Role::findOrFail($roleId);

        // Prevent modification of system roles
        if ($role->is_system) {
            throw new \Exception('Cannot modify system roles');
        }

        return DB::transaction(function () use ($role, $data) {
            $oldData = [
                'name' => $role->name,
                'display_name' => $role->display_name,
                'description' => $role->description,
            ];

            $role->update([
                'display_name' => $data['display_name'] ?? $role->display_name,
                'description' => $data['description'] ?? $role->description,
                'tenant_id' => $data['tenant_id'] ?? $role->tenant_id,
            ]);

            // Update permissions if provided
            if (isset($data['permission_ids'])) {
                $role->permissions()->sync($data['permission_ids']);
            }

            // Log the change
            $this->logRbacChange('role_updated', $role->id, [
                'old' => $oldData,
                'new' => [
                    'name' => $role->name,
                    'display_name' => $role->display_name,
                    'description' => $role->description,
                    'permissions' => $data['permission_ids'] ?? [],
                ],
            ]);

            return $role->load('permissions');
        });
    }

    /**
     * Delete a role.
     */
    public function deleteRole(int $roleId): bool
    {
        $role = Role::findOrFail($roleId);

        // Prevent deletion of system roles
        if ($role->is_system) {
            throw new \Exception('Cannot delete system roles');
        }

        // Check if role is assigned to any users
        $userCount = $role->users()->count();
        if ($userCount > 0) {
            throw new \Exception("Cannot delete role assigned to {$userCount} users");
        }

        $roleName = $role->name;
        $role->delete();

        $this->logRbacChange('role_deleted', $roleId, [
            'name' => $roleName,
        ]);

        return true;
    }

    /**
     * Get all permissions.
     *
     * @return Collection<Permission>
     */
    public function getAllPermissions(): Collection
    {
        return Permission::orderBy('category')->orderBy('name')->get();
    }

    /**
     * Get a permission by ID.
     */
    public function getPermission(int $permissionId): ?Permission
    {
        return Permission::find($permissionId);
    }

    /**
     * Create a new permission.
     *
     * @param  array<string, mixed>  $data
     */
    public function createPermission(array $data): Permission
    {
        return DB::transaction(function () use ($data) {
            $permission = Permission::create([
                'name' => $data['name'],
                'display_name' => $data['display_name'] ?? $data['name'],
                'description' => $data['description'] ?? null,
                'category' => $data['category'] ?? 'general',
                'is_system' => $data['is_system'] ?? false,
            ]);

            $this->logRbacChange('permission_created', $permission->id, [
                'name' => $permission->name,
                'category' => $permission->category,
            ]);

            return $permission;
        });
    }

    /**
     * Update a permission.
     *
     * @param  array<string, mixed>  $data
     */
    public function updatePermission(int $permissionId, array $data): Permission
    {
        $permission = Permission::findOrFail($permissionId);

        if ($permission->is_system) {
            throw new \Exception('Cannot modify system permissions');
        }

        return DB::transaction(function () use ($permission, $data) {
            $oldData = [
                'name' => $permission->name,
                'display_name' => $permission->display_name,
                'description' => $permission->description,
                'category' => $permission->category,
            ];

            $permission->update([
                'display_name' => $data['display_name'] ?? $permission->display_name,
                'description' => $data['description'] ?? $permission->description,
                'category' => $data['category'] ?? $permission->category,
            ]);

            $this->logRbacChange('permission_updated', $permission->id, [
                'old' => $oldData,
                'new' => [
                    'name' => $permission->name,
                    'display_name' => $permission->display_name,
                    'description' => $permission->description,
                    'category' => $permission->category,
                ],
            ]);

            return $permission;
        });
    }

    /**
     * Delete a permission.
     */
    public function deletePermission(int $permissionId): bool
    {
        $permission = Permission::findOrFail($permissionId);

        if ($permission->is_system) {
            throw new \Exception('Cannot delete system permissions');
        }

        $permissionName = $permission->name;
        $permission->delete();

        $this->logRbacChange('permission_deleted', $permissionId, [
            'name' => $permissionName,
        ]);

        return true;
    }

    /**
     * Assign permissions to a role.
     */
    public function assignPermissionsToRole(int $roleId, array $permissionIds): Role
    {
        $role = Role::findOrFail($roleId);

        if ($role->is_system) {
            throw new \Exception('Cannot modify system roles');
        }

        $role->permissions()->syncWithoutDetaching($permissionIds);

        $this->logRbacChange('permissions_assigned_to_role', $roleId, [
            'permission_ids' => $permissionIds,
        ]);

        return $role->load('permissions');
    }

    /**
     * Revoke permissions from a role.
     */
    public function revokePermissionsFromRole(int $roleId, array $permissionIds): Role
    {
        $role = Role::findOrFail($roleId);

        if ($role->is_system) {
            throw new \Exception('Cannot modify system roles');
        }

        $role->permissions()->detach($permissionIds);

        $this->logRbacChange('permissions_revoked_from_role', $roleId, [
            'permission_ids' => $permissionIds,
        ]);

        return $role->load('permissions');
    }

    /**
     * Get all users with their roles.
     *
     * @return Collection<User>
     */
    public function getAllUsersWithRoles(): Collection
    {
        return User::query()
            ->with('roles')
            ->orderBy('name')
            ->get();
    }

    /**
     * Assign role to user.
     */
    public function assignRoleToUser(int $userId, int $roleId): User
    {
        $user = User::findOrFail($userId);
        $role = Role::findOrFail($roleId);

        // Check tenant isolation
        if ($role->tenant_id && $user->tenant_id !== $role->tenant_id) {
            throw new \Exception('Cannot assign role from different tenant');
        }

        /** @phpstan-ignore method.notFound */
        $user->roles()->syncWithoutDetaching([$roleId]);

        $this->logRbacChange('role_assigned_to_user', $userId, [
            'role_id' => $roleId,
            'role_name' => $role->name,
        ]);

        /** @phpstan-ignore method.notFound */
        return $user->load('roles');
    }

    /**
     * Revoke role from user.
     */
    public function revokeRoleFromUser(int $userId, int $roleId): User
    {
        $user = User::findOrFail($userId);

        // Prevent revoking system admin role from super admin
        $role = Role::find($roleId);
        if ($role && $role->name === 'SuperAdmin' && $user->hasRole('SuperAdmin')) {
            throw new \Exception('Cannot revoke SuperAdmin role from SuperAdmin user');
        }

        /** @phpstan-ignore method.notFound */
        $user->roles()->detach($roleId);

        $this->logRbacChange('role_revoked_from_user', $userId, [
            'role_id' => $roleId,
            'role_name' => $role?->name,
        ]);

        /** @phpstan-ignore method.notFound */
        return $user->load('roles');
    }

    /**
     * Sync user roles (replace all roles).
     */
    public function syncUserRoles(int $userId, array $roleIds): User
    {
        $user = User::findOrFail($userId);

        // Validate all roles belong to same tenant (or are global)
        $roles = Role::whereIn('id', $roleIds)->get();
        foreach ($roles as $role) {
            if ($role->tenant_id && $user->tenant_id !== $role->tenant_id) {
                throw new \Exception("Role {$role->name} belongs to different tenant");
            }
        }

        /** @phpstan-ignore method.notFound */
        $user->roles()->sync($roleIds);

        $this->logRbacChange('user_roles_synced', $userId, [
            'role_ids' => $roleIds,
        ]);

        /** @phpstan-ignore method.notFound */
        return $user->load('roles');
    }

    /**
     * Get RBAC audit trail.
     */
    public function getAuditTrail(int $limit = 100): SupportCollection
    {
        return DB::table('rbac_audit_logs')
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Log RBAC change.
     */
    protected function logRbacChange(string $action, int $entityId, array $details): void
    {
        DB::table('rbac_audit_logs')->insert([
            'action' => $action,
            'entity_type' => str_starts_with($action, 'role') ? 'role' : 'permission',
            'entity_id' => $entityId,
            'details' => json_encode($details),
            'user_id' => auth()->id(),
            'tenant_id' => auth()->user()?->tenant_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Initialize default roles and permissions.
     */
    public function seedDefaultRolesAndPermissions(): void
    {
        $rbacService = app(RbacService::class);
        $allPermissions = $rbacService->getRoles();

        // Create system permissions from RbacService
        $permissionMap = [];
        foreach ($rbacService->getRoles() as $roleName) {
            $permissions = $rbacService->getPermissions($roleName);
            foreach ($permissions as $perm) {
                if (! isset($permissionMap[$perm])) {
                    $parts = explode('.', $perm);
                    $category = $parts[0] ?? 'general';
                    $permissionMap[$perm] = [
                        'name' => $perm,
                        'display_name' => ucwords(str_replace(['.', '_'], ' ', $perm)),
                        'category' => $category,
                        'is_system' => true,
                    ];
                }
            }
        }

        foreach ($permissionMap as $permData) {
            Permission::firstOrCreate(
                ['name' => $permData['name']],
                $permData
            );
        }

        // Create system roles
        $roleDefinitions = [
            'SuperAdmin' => ['display_name' => 'Super Administrator', 'description' => 'Full system access', 'is_system' => true, 'permissions' => '*'],
            'TenantAdmin' => ['display_name' => 'Tenant Administrator', 'description' => 'Full tenant access', 'is_system' => true, 'permissions' => $rbacService->getPermissions('TenantAdmin')],
            'NocEngineer' => ['display_name' => 'NOC Engineer', 'description' => 'Network operations access', 'is_system' => true, 'permissions' => $rbacService->getPermissions('NocEngineer')],
            'ResellerAgent' => ['display_name' => 'Reseller Agent', 'description' => 'Reseller operations access', 'is_system' => true, 'permissions' => $rbacService->getPermissions('ResellerAgent')],
            'BillingAuditor' => ['display_name' => 'Billing Auditor', 'description' => 'Billing and audit access', 'is_system' => true, 'permissions' => $rbacService->getPermissions('BillingAuditor')],
            'BillingClerk' => ['display_name' => 'Billing Clerk', 'description' => 'Billing operations access', 'is_system' => true, 'permissions' => $rbacService->getPermissions('BillingClerk')],
            'HrManager' => ['display_name' => 'HR Manager', 'description' => 'HR and payroll access', 'is_system' => true, 'permissions' => $rbacService->getPermissions('HrManager')],
        ];

        foreach ($roleDefinitions as $name => $def) {
            $role = Role::firstOrCreate(
                ['name' => $name],
                [
                    'display_name' => $def['display_name'],
                    'description' => $def['description'],
                    'is_system' => $def['is_system'],
                ]
            );

            if ($def['permissions'] === '*') {
                $role->permissions()->sync(Permission::pluck('id'));
            } elseif (is_array($def['permissions'])) {
                $permIds = Permission::whereIn('name', $def['permissions'])->pluck('id');
                $role->permissions()->sync($permIds);
            }
        }
    }
}
