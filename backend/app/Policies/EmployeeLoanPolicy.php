<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\EmployeeLoan;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class EmployeeLoanPolicy
{
    use HandlesAuthorization;

    public function viewAny(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_loans.view');
    }

    public function view(?User $user, EmployeeLoan $loan): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_loans.view', $loan);
    }

    public function create(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_loans.create');
    }

    public function update(?User $user, EmployeeLoan $loan): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_loans.update', $loan);
    }

    public function delete(?User $user, EmployeeLoan $loan): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_loans.delete', $loan);
    }

    public function deleteAny(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'employee_loans.deleteAny');
    }
}
