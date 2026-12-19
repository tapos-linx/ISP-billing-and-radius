<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\BankStatement;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Fail-closed tenant-scoped authorization policy for BankStatement.
 */
class BankStatementPolicy
{
    use HandlesAuthorization;

    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(?User $user): bool
    {
        return $user !== null && $this->rbac()->can($user, 'payments.view');
    }

    public function view(?User $user, BankStatement $record): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $record)
            && $this->rbac()->can($user, 'payments.view', $record);
    }

    public function create(?User $user): bool
    {
        return $user !== null && (
            $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)
            || $this->rbac()->can($user, 'invoices.settle')
        );
    }

    public function update(?User $user, BankStatement $record): bool
    {
        if ($user === null) {
            return false;
        }

        if ($this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)) {
            return true;
        }

        return $this->belongsToUserTenant($user, $record)
            && $this->rbac()->can($user, 'payments.refund', $record);
    }

    public function delete(?User $user, BankStatement $record): bool
    {
        return $user !== null && $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    public function deleteAny(?User $user): bool
    {
        return $user !== null && $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    private function belongsToUserTenant(User $user, BankStatement $record): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $record->tenant_id !== null
            && (int) $user->tenant_id === (int) $record->tenant_id;
    }
}
