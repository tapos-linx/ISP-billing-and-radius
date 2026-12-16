<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SalaryStructure;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class SalaryStructurePolicy
{
    use HandlesAuthorization;

    public function viewAny($user)
    {
        // Only SuperAdmin, BillingAuditor, and BillingClerk can view salary structures
        // Technicians and other roles are strictly denied
        $role = RbacService::normalizeRole($user->role);

        return in_array($role, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function view($user, SalaryStructure $salaryStructure)
    {
        // Same strict restriction - only allowed roles can view salary data
        $role = RbacService::normalizeRole($user->role);

        return in_array($role, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function create($user)
    {
        // Only SuperAdmin and Billing roles can create salary structures
        $role = RbacService::normalizeRole($user->role);

        return in_array($role, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function update($user, SalaryStructure $salaryStructure)
    {
        // Only SuperAdmin and Billing roles can update salary structures
        $role = RbacService::normalizeRole($user->role);

        return in_array($role, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function delete($user, SalaryStructure $salaryStructure)
    {
        // Only SuperAdmin can delete salary structures
        return RbacService::can($user, 'super-admin.delete') || RbacService::normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN;
    }

    public function deleteAny($user)
    {
        return RbacService::normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN;
    }
}
