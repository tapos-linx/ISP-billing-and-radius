<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ExpenseCategoryPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['SuperAdmin', 'FinanceManager', 'Accountant']);
    }

    public function view(User $user, ExpenseCategory $expenseCategory): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole(['SuperAdmin', 'FinanceManager']);
    }

    public function update(User $user, ExpenseCategory $expenseCategory): bool
    {
        if ($user->hasRole('SuperAdmin')) {
            return true;
        }

        return $user->hasRole('FinanceManager') &&
               $expenseCategory->tenant_id === $user->tenant_id;
    }

    public function delete(User $user, ExpenseCategory $expenseCategory): bool
    {
        return $user->hasRole('SuperAdmin');
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasRole('SuperAdmin');
    }
}
