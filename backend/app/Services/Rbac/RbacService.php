<?php

declare(strict_types=1);

namespace App\Services\Rbac;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 6: Role-Based Access Control (RBAC) & Granular Permission Engine
 * Defines carrier roles: SuperAdmin, TenantAdmin, NocEngineer, ResellerAgent, BillingAuditor, BillingClerk.
 * Validates role-to-permission mapping and strictly blocks cross-tenant resource tampering.
 */
class RbacService
{
    public const ROLE_SUPER_ADMIN = 'SuperAdmin';

    public const ROLE_TENANT_ADMIN = 'TenantAdmin';

    public const ROLE_NOC_ENGINEER = 'NocEngineer';

    public const ROLE_RESELLER_AGENT = 'ResellerAgent';

    public const ROLE_RESELLER = 'Reseller';

    public const ROLE_BILLING_AUDITOR = 'BillingAuditor';

    public const ROLE_BILLING_CLERK = 'BillingClerk';

    public const ROLE_HR_MANAGER = 'HrManager';

    /**
     * Role-to-permission mapping.
     */
    private const ROLE_PERMISSIONS = [
        self::ROLE_SUPER_ADMIN => [
            '*',
        ],
        self::ROLE_TENANT_ADMIN => [
            'subscribers.view',
            'subscribers.create',
            'subscribers.update',
            'subscribers.delete',
            'invoices.view',
            'invoices.create',
            'invoices.settle',
            'payments.view',
            'payments.refund',
            'cash_collections.view',
            'cash_collections.verify',
            'cash_collections.deposit',
            'ip_pools.view',
            'ip_pools.manage',
            'radius.coa',
            'radius.view_sessions',
            'nas.view',
            'nas.manage',
            'reports.vat',
            'reports.btrc',
            'reports.audit',
            'users.view',
            'users.manage',
            'config.push',
            'config.drift_check',
            'employee_departments.view',
            'employee_departments.create',
            'employee_departments.update',
            'designations.view',
            'designations.create',
            'designations.update',
            'attendance.view',
            'attendance.create',
            'attendance.update',
            'leaves.view',
            'leaves.create',
            'leaves.update',
            'staff_salary_structures.view',
            'staff_salary_structures.create',
            'staff_salary_structures.update',
            'staff_salary_structures.delete',
            'staff_commission_rules.view',
            'staff_commission_rules.create',
            'staff_commission_rules.update',
            'staff_commission_rules.delete',
            'staff_advances.view',
            'staff_advances.create',
            'staff_advances.update',
            'staff_advances.approve',
            'staff_advances.disburse',
            'staff_advances.delete',
            'payroll_runs.view',
            'payroll_runs.generate',
        ],
        self::ROLE_NOC_ENGINEER => [
            'subscribers.view',
            'subscribers.update',  // For bandwidth changes, disconnections
            'radius.coa',
            'radius.view_sessions',
            'nas.view',
            'nas.manage',
            'ip_pools.view',
            'metrics.view',
            'config.drift_check',
            'config.push',  // Emergency config push
            'employees.view',  // HRM: basic employee info only (no salary fields on Employee model)
            'attendance.view',
            'attendance.create',
            'attendance.update',
            'leaves.view',
            'leaves.create',
            'leaves.update',
        ],
        self::ROLE_RESELLER_AGENT => [
            'subscribers.view',
            'subscribers.create',
            'subscribers.update',
            'invoices.view',
            'invoices.create',
            'payments.view',
            'ip_pools.view',
            'reports.reseller',  // Reseller-specific reports
            'employees.view',  // HRM: basic employee info only (no salary fields on Employee model)
            'attendance.view',
            'attendance.create',
            'attendance.update',
            'leaves.view',
            'leaves.create',
            'leaves.update',
        ],
        self::ROLE_HR_MANAGER => [
            'subscribers.view',
            'employees.view',
            'employees.create',
            'employees.update',
            'employee_departments.view',
            'employee_departments.create',
            'employee_departments.update',
            'designations.view',
            'designations.create',
            'designations.update',
            'attendance.view',
            'attendance.create',
            'attendance.update',
            'leaves.view',
            'leaves.create',
            'leaves.update',
            'employee_loans.view',
            'employee_loans.create',
            'employee_loans.update',
            'employee_loans.delete',
            'employee_advances.view',
            'employee_advances.create',
            'employee_advances.update',
            'employee_advances.delete',
            'agents.view',
            'agents.create',
            'agents.update',
            'agents.delete',
            'agent_commissions.view',
            'agent_commissions.create',
            'agent_commissions.update',
            'agent_commissions.delete',
            'staff_salary_structures.view',
            'staff_salary_structures.create',
            'staff_salary_structures.update',
            'staff_salary_structures.delete',
            'staff_commission_rules.view',
            'staff_commission_rules.create',
            'staff_commission_rules.update',
            'staff_commission_rules.delete',
            'staff_advances.view',
            'staff_advances.create',
            'staff_advances.update',
            'staff_advances.approve',
            'staff_advances.disburse',
            'staff_advances.delete',
            'payroll_runs.view',
            'payroll_runs.generate',
        ],
        self::ROLE_BILLING_AUDITOR => [
            'subscribers.view',
            'invoices.view',
            'payments.view',
            'cash_collections.view',
            'staff_salary_structures.view',
            'staff_commission_rules.view',
            'staff_advances.view',
            'payroll_runs.view',
            'reports.vat',
            'reports.btrc',
            'reports.audit',  // Full audit trail access
            'reports.compliance',  // BTRC, VAT compliance reports
        ],
        self::ROLE_BILLING_CLERK => [
            'subscribers.view',
            'invoices.view',
            'invoices.create',
            'invoices.settle',
            'payments.view',
            'payments.refund',
            'cash_collections.view',
            'cash_collections.verify',
            'cash_collections.deposit',
            'reports.vat',
            'reports.btrc',
            'employees.view',
            'employees.create',
            'employees.update',
            'employee_departments.view',
            'employee_departments.create',
            'employee_departments.update',
            'designations.view',
            'designations.create',
            'designations.update',
            'attendance.view',
            'attendance.create',
            'attendance.update',
            'leaves.view',
            'leaves.create',
            'leaves.update',
            'salary_structures.view',
            'salary_structures.create',
            'salary_structures.update',
            'payrolls.view',
            'payrolls.create',
            'payrolls.update',
            'agent_commissions.view',
            'staff_salary_structures.view',
            'staff_salary_structures.create',
            'staff_salary_structures.update',
            'staff_commission_rules.view',
            'staff_commission_rules.create',
            'staff_commission_rules.update',
            'staff_advances.view',
            'staff_advances.create',
            'staff_advances.update',
            'staff_advances.approve',
            'staff_advances.disburse',
            'payroll_runs.view',
            'payroll_runs.generate',
        ],
    ];

    /**
     * Check if a user has a specific permission.
     * If a target resource (e.g. Subscriber or Invoice) is provided,
     * cross-tenant access is strictly verified.
     */
    public function can(User $user, string $permission, ?Model $resource = null): bool
    {
        // Normalize role format: handle lowercase-hyphen roles (e.g. 'super-admin' -> 'SuperAdmin')
        $normalizedUserRole = $this->normalizeRole($user->role);

        // 1. SuperAdmin has unrestricted global permissions
        if ($normalizedUserRole === self::ROLE_SUPER_ADMIN) {
            return true;
        }

        // 2. Validate role permission grant (map legacy Reseller role to ResellerAgent)
        $normalizedRole = $normalizedUserRole === self::ROLE_RESELLER ? self::ROLE_RESELLER_AGENT : $normalizedUserRole;
        $userPerms = self::ROLE_PERMISSIONS[$normalizedRole] ?? [];
        $hasPermission = in_array($permission, $userPerms, true)
            || $this->matchesWildcard($userPerms, $permission);

        if (! $hasPermission) {
            return false;
        }

        // 3. Enforce Cross-Tenant Data Isolation Boundary
        if ($resource !== null && isset($resource->tenant_id)) {
            if ((int) $resource->tenant_id !== (int) $user->tenant_id) {
                // Cross-tenant data leak attempted
                return false;
            }
        }

        return true;
    }

    /**
     * Normalize role string to match RbacService constants.
     * Handles formats: 'super-admin', 'reseller-agent', etc. -> 'SuperAdmin', 'ResellerAgent'
     */
    public function normalizeRole(string $role): string
    {
        $normalized = strtolower($role);

        $map = [
            'super-admin' => self::ROLE_SUPER_ADMIN,
            'tenant-admin' => self::ROLE_TENANT_ADMIN,
            'reseller-agent' => self::ROLE_RESELLER_AGENT,
            'noc-engineer' => self::ROLE_NOC_ENGINEER,
            'billing-auditor' => self::ROLE_BILLING_AUDITOR,
            'billing-clerk' => self::ROLE_BILLING_CLERK,
            'hr-manager' => self::ROLE_HR_MANAGER,
        ];

        return $map[$normalized] ?? $role;
    }

    /**
     * Check if user possesses any of the given roles.
     */
    public function hasRole(User $user, array|string $roles): bool
    {
        $roleList = is_array($roles) ? $roles : explode(',', $roles);
        $roleList = array_map('trim', $roleList);

        // Normalize user role for comparison
        $normalizedUserRole = $this->normalizeRole($user->role);

        if ($normalizedUserRole === self::ROLE_SUPER_ADMIN) {
            return true;
        }

        return in_array($normalizedUserRole, $roleList, true);
    }

    private function matchesWildcard(array $userPerms, string $permission): bool
    {
        $parts = explode('.', $permission, 2);
        if (count($parts) === 2) {
            $wildcard = $parts[0].'.*';

            return in_array($wildcard, $userPerms, true);
        }

        return false;
    }

    /**
     * Get all permissions for a role.
     */
    public function getPermissions(string $role): array
    {
        return self::ROLE_PERMISSIONS[$role] ?? [];
    }

    /**
     * Get all available roles.
     */
    public function getRoles(): array
    {
        return array_keys(self::ROLE_PERMISSIONS);
    }
}
