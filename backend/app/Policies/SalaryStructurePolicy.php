<?php

declare(strict_types=1);

namespace App\Policies;


use App\Models\User;
use App\Models\SalaryStructure;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class SalaryStructurePolicy
{
    use HandlesAuthorization;

    private RbacService $rbacService;

    public function __construct()
    {
        $this->rbacService = new RbacService;
    }

    public function viewAny(User $user): bool
    {
        // Only SuperAdmin, BillingAuditor, and BillingClerk can view salary structures
        // Technicians and other roles are strictly denied
        $role = $this->rbacService->normalizeRole($user->role);

        return in_array($role, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function view(User $user, SalaryStructure $salaryStructure): bool
    {
        // Same strict restriction - only allowed roles can view salary data
        $role = $this->rbacService->normalizeRole($user->role);

        return in_array($role, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function create(User $user): bool
    {
        // Only SuperAdmin and Billing roles can create salary structures
        $role = $this->rbacService->normalizeRole($user->role);

        return in_array($role, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function update(User $user, SalaryStructure $salaryStructure): bool
    {
        // Only SuperAdmin and Billing roles can update salary structures
        $role = $this->rbacService->normalizeRole($user->role);

        return in_array($role, [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ]);
    }

    public function delete(User $user, SalaryStructure $salaryStructure): bool
    {
        // Only SuperAdmin can delete salary structures
        return $this->rbacService->can($user, 'super-admin.delete') || $this->rbacService->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN;
    }

    public function deleteAny(User $user): bool
    {
        return $this->rbacService->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN;
    }
}
