<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\EmployeeDepartment;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class EmployeeDepartmentPolicy
{
    use HandlesAuthorization;

    public function viewAny($user)
    {
        return RbacService::can($user, 'employee_departments.view');
    }

    public function view($user, EmployeeDepartment $department)
    {
        return RbacService::can($user, 'employee_departments.view');
    }

    public function create($user)
    {
        return RbacService::can($user, 'employee_departments.create');
    }

    public function update($user, EmployeeDepartment $department)
    {
        return RbacService::can($user, 'employee_departments.update');
    }

    public function delete($user, EmployeeDepartment $department)
    {
        return RbacService::can($user, 'employee_departments.delete');
    }

    public function deleteAny($user)
    {
        return RbacService::can($user, 'employee_departments.deleteAny');
    }
}
