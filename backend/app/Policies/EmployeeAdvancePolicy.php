<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\EmployeeAdvance;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class EmployeeAdvancePolicy
{
    use HandlesAuthorization;

    public function viewAny(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_advances.view');
    }

    public function view(?User $user, EmployeeAdvance $advance): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_advances.view', $advance);
    }

    public function create(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_advances.create');
    }

    public function update(?User $user, EmployeeAdvance $advance): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_advances.update', $advance);
    }

    public function delete(?User $user, EmployeeAdvance $advance): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_advances.delete', $advance);
    }

    public function deleteAny(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_advances.deleteAny');
    }
}
