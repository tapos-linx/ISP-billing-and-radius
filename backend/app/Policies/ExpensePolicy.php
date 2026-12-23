<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Expense;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ExpensePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['SuperAdmin', 'FinanceManager', 'Accountant']);
    }

    public function view(User $user, Expense $expense): bool
    {
        return $this->viewAny($user) ||
               ($user->tenant_id ?? 0) === ($expense->tenant_id ?? 0);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole(['SuperAdmin', 'FinanceManager', 'OperationsStaff']);
    }

    public function update(User $user, Expense $expense): bool
    {
        if ($user->hasRole('SuperAdmin')) {
            return true;
        }

        return ($user->hasRole('FinanceManager') ||
                ($user->hasRole('OperationsStaff') && $expense->tenant_id === $user->tenant_id)) &&
               $expense->tenant_id === $user->tenant_id;
    }

    public function delete(User $user, Expense $expense): bool
    {
        return $user->hasRole('SuperAdmin');
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasRole('SuperAdmin');
    }
}
