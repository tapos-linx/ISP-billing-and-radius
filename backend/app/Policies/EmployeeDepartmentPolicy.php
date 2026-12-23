<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\EmployeeDepartment;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class EmployeeDepartmentPolicy
{
    use HandlesAuthorization;

    public function viewAny(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_departments.view');
    }

    public function view(?User $user, EmployeeDepartment $department): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_departments.view');
    }

    public function create(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_departments.create');
    }

    public function update(?User $user, EmployeeDepartment $department): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_departments.update');
    }

    public function delete(?User $user, EmployeeDepartment $department): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_departments.delete');
    }

    public function deleteAny(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_departments.deleteAny');
    }
}
