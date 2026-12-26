<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CashCollection;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Fail-closed tenant-scoped authorization policy for CashCollection reconciliation.
 *
 * Enforces separation of duties: a collector may NEVER self-verify or self-deposit
 * their own cash_collections row, regardless of role.
 */
class CashCollectionPolicy
{
    use HandlesAuthorization;

    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(?User $user): bool
    {
        return $user !== null && $this->rbac()->can($user, 'cash_collections.view');
    }

    public function view(?User $user, CashCollection $record): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $record)
            && $this->rbac()->can($user, 'cash_collections.view', $record);
    }

    public function verify(?User $user, CashCollection $record): bool
    {
        if ($user === null) {
            return false;
        }

        if ($this->isCollectorOfRecord($user, $record)) {
            return false;
        }

        return $this->belongsToUserTenant($user, $record)
            && $this->rbac()->can($user, 'cash_collections.verify', $record);
    }

    public function deposit(?User $user, CashCollection $record): bool
    {
        if ($user === null) {
            return false;
        }

        if ($this->isCollectorOfRecord($user, $record)) {
            return false;
        }

        return $this->belongsToUserTenant($user, $record)
            && $this->rbac()->can($user, 'cash_collections.deposit', $record);
    }

    private function isCollectorOfRecord(User $user, CashCollection $record): bool
    {
        return $record->collector_id !== null
            && (int) $user->id === (int) $record->collector_id;
    }

    private function belongsToUserTenant(User $user, CashCollection $record): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $record->tenant_id !== null
            && (int) $user->tenant_id === (int) $record->tenant_id;
    }
}
