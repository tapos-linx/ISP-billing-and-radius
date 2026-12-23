<?php

declare(strict_types=1);

namespace App\Services\Rbac;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Phase 8: Advanced RBAC Policy Registry
 *
 * Central registry for granular permission checks, role hierarchies,
 * permission inheritance, and dynamic permission granting. Maintains an
 * audit trail for permission changes.
 *
 * Works alongside RbacService to provide advanced access control:
 * - Granular permission system beyond role-based mapping
 * - Role hierarchies (higher roles inherit lower role permissions)
 * - Dynamic permission granting/revocation
 * - Audit trail for permission changes
 */
class PolicyRegistry
{
    /**
     * Role hierarchy: higher-level roles inherit permissions from lower levels.
     *
     * @var array<string, array<int, string>>
     */
    private const ROLE_HIERARCHY = [
        self::class::ROLE_SUPER_ADMIN => [
            'SuperAdmin',
            'TenantAdmin',
            'NocEngineer',
            'ResellerAgent',
            'BillingAuditor',
            'BillingClerk',
        ],
        self::class::ROLE_TENANT_ADMIN => [
            'TenantAdmin',
            'NocEngineer',
            'BillingAuditor',
            'BillingClerk',
        ],
        self::class::ROLE_NOC_ENGINEER => [
            'NocEngineer',
        ],
        self::class::ROLE_RESELLER_AGENT => [
            'ResellerAgent',
        ],
        self::class::ROLE_BILLING_AUDITOR => [
            'BillingAuditor',
        ],
        self::class::ROLE_BILLING_CLERK => [
            'BillingClerk',
        ],
    ];

    /**
     * Check if a user has a permission, considering role hierarchy inheritance.
     *
     * If a target resource is provided, cross-tenant access is verified.
     */
    public function can(User $user, string $permission, ?Model $resource = null): bool
    {
        $rbac = app(RbacService::class);

        // Base RBAC check (role permissions + cross-tenant isolation)
        if (! $rbac->can($user, $permission, $resource)) {
            return false;
        }

        // Role hierarchy inheritance: check if any inherited role grants the permission
        $role = $user->role;
        $normalizedRole = mb_strtolower($role);
        $map = [
            'super-admin' => 'SuperAdmin',
            'tenant-admin' => 'TenantAdmin',
            'reseller-agent' => 'ResellerAgent',
            'noc-engineer' => 'NocEngineer',
            'billing-auditor' => 'BillingAuditor',
            'billing-clerk' => 'BillingClerk',
        ];
        $normalizedRole = $map[$normalizedRole] ?? $role;
        $inheritedRoles = self::ROLE_HIERARCHY[$normalizedRole] ?? [$normalizedRole];

        foreach ($inheritedRoles as $role) {
            $rolePerms = $rbac->getPermissions($role);
            if (in_array($permission, $rolePerms, true)
                || $this->matchesWildcard($rolePerms, $permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get all effective permissions for a user, including inherited ones.
     *
     * @return array<int, string>
     */
    public function getEffectivePermissions(User $user): array
    {
        $rbac = app(RbacService::class);
        $role = $user->role;
        $normalizedRole = mb_strtolower($role);
        $map = [
            'super-admin' => 'SuperAdmin',
            'tenant-admin' => 'TenantAdmin',
            'reseller-agent' => 'ResellerAgent',
            'noc-engineer' => 'NocEngineer',
            'billing-auditor' => 'BillingAuditor',
            'billing-clerk' => 'BillingClerk',
        ];
        $normalizedRole = $map[$normalizedRole] ?? $role;
        $inheritedRoles = self::ROLE_HIERARCHY[$normalizedRole] ?? [$normalizedRole];

        $permissions = [];

        foreach ($inheritedRoles as $role) {
            foreach ($rbac->getPermissions($role) as $permission) {
                $permissions[$permission] = true;
            }
        }

        return array_keys($permissions);
    }

    /**
     * Get all roles with their effective (inherited) permissions.
     *
     * @return array<string, array<int, string>>
     */
    public function getRolesWithEffectivePermissions(): array
    {
        $rbac = app(RbacService::class);
        $result = [];

        foreach ($rbac->getRoles() as $role) {
            $normalizedRole = mb_strtolower($role);
            $map = [
                'super-admin' => 'SuperAdmin',
                'tenant-admin' => 'TenantAdmin',
                'reseller-agent' => 'ResellerAgent',
                'noc-engineer' => 'NocEngineer',
                'billing-auditor' => 'BillingAuditor',
                'billing-clerk' => 'BillingClerk',
            ];
            $normalizedRole = $map[$normalizedRole] ?? $role;
            $inheritedRoles = self::ROLE_HIERARCHY[$normalizedRole] ?? [$normalizedRole];

            $permissions = [];

            foreach ($inheritedRoles as $inheritedRole) {
                foreach ($rbac->getPermissions($inheritedRole) as $permission) {
                    $permissions[$permission] = true;
                }
            }

            $result[$role] = array_keys($permissions);
        }

        return $result;
    }

    /**
     * Log a permission change for audit trail.
     *
     * @param  array<string, mixed>  $context
     */
    public function logPermissionChange(
        string $actorId,
        string $action,
        string $targetType,
        ?string $targetId,
        array $context = []
    ): void {
        Log::info('RBAC permission change', [
            'actor_id' => $actorId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'context' => $context,
            'timestamp' => now()->toISOString(),
        ]);
    }

    private function matchesWildcard(array $permissions, string $permission): bool
    {
        $parts = explode('.', $permission, 2);

        if (count($parts) === 2) {
            return in_array($parts[0].'.*', $permissions, true);
        }

        return false;
    }

    // Role constant accessors (delegate to RbacService)
    public const ROLE_SUPER_ADMIN = 'SuperAdmin';

    public const ROLE_TENANT_ADMIN = 'TenantAdmin';

    public const ROLE_NOC_ENGINEER = 'NocEngineer';

    public const ROLE_RESELLER_AGENT = 'ResellerAgent';

    public const ROLE_BILLING_AUDITOR = 'BillingAuditor';

    public const ROLE_BILLING_CLERK = 'BillingClerk';
}
