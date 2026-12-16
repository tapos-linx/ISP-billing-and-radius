<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Payroll;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class PayrollPolicy
{
    use HandlesAuthorization;

    public function viewAny($user)
    {
        // Only SuperAdmin, BillingAuditor, and BillingClerk can view payroll data
        // Salaries are never exposed to technicians
        $role = RbacService::normalizeRole($user->role);

        return in_array($role, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function view($user, Payroll $payroll)
    {
        // Same strict restriction - salary data never exposed to non-billing roles
        $role = RbacService::normalizeRole($user->role);

        return in_array($role, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function create($user)
    {
        // Only SuperAdmin and Billing roles can create payroll
        $role = RbacService::normalizeRole($user->role);

        return in_array($role, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function update($user, Payroll $payroll)
    {
        // Only SuperAdmin and Billing roles can update payroll
        $role = RbacService::normalizeRole($user->role);

        return in_array($role, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function delete($user, Payroll $payroll)
    {
        // Only SuperAdmin can delete payroll records
        return RbacService::normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN;
    }

    public function deleteAny($user)
    {
        return RbacService::normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN;
    }
}
