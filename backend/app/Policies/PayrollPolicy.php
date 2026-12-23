<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Payroll;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class PayrollPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        // Only SuperAdmin, BillingAuditor, and BillingClerk can view payroll data
        // Salaries are never exposed to technicians
        $rbacService = new RbacService;

        return $rbacService->hasRole($user, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function view(User $user, Payroll $payroll): bool
    {
        // Same strict restriction - salary data never exposed to non-billing roles
        $rbacService = new RbacService;

        return $rbacService->hasRole($user, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function create(User $user): bool
    {
        // Only SuperAdmin and Billing roles can create payroll
        $rbacService = new RbacService;

        return $rbacService->hasRole($user, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function update(User $user, Payroll $payroll): bool
    {
        // Only SuperAdmin and Billing roles can update payroll
        $rbacService = new RbacService;

        return $rbacService->hasRole($user, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function delete(User $user, Payroll $payroll): bool
    {
        // Only SuperAdmin can delete payroll records
        $rbacService = new RbacService;

        return $rbacService->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    public function deleteAny(User $user): bool
    {
        $rbacService = new RbacService;

        return $rbacService->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }
}
