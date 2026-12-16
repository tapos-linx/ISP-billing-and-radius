<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Employee;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class EmployeePolicy
{
    use HandlesAuthorization;

    public function viewAny($user)
    {
        return RbacService::can($user, 'employees.view');
    }

    public function view($user, Employee $employee)
    {
        // Technicians can view employee basic info but NOT salary-related fields
        if (!RbacService::can($user, 'employees.view')) {
            return false;
        }

        // Check if user can access salary data - only SuperAdmin and BillingAuditor/BillingClerk
        $role = RbacService::normalizeRole($user->role);
        $allowedRoles = [RbacService::ROLE_SUPER_ADMIN, RbacService::ROLE_BILLING_AUDITOR, RbacService::ROLE_BILLING_CLERK];
        
        if (!in_array($role, $allowedRoles)) {
            // Remove salary-related data from the response for non-salary-allowed roles
            // This is handled at the resource level by not showing salary fields
        }

        return true;
    }

    public function create($user)
    {
        return RbacService::can($user, 'employees.create');
    }

    public function update($user, Employee $employee)
    {
        // Only allow updating non-sensitive fields for non-admin roles
        // Salary structure updates require BillingAuditor/BillingClerk/SuperAdmin
        if (!RbacService::can($user, 'employees.update')) {
            return false;
        }

        // Check if trying to update salary-related fields
        // This is enforced at the resource level

        return true;
    }

    public function delete($user, Employee $employee)
    {
        return RbacService::can($user, 'employees.delete');
    }

    public function deleteAny($user)
    {
        return RbacService::can($user, 'employees.deleteAny');
    }
}