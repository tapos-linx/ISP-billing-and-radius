<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\LedgerEntry;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Fail-closed tenant-scoped authorization policy for LedgerEntry (append-only GL).
 *
 * Updates and deletes are unconditionally denied because posted ledger entries
 * are immutable and may only be corrected via compensating reversal entries.
 */
class LedgerEntryPolicy
{
    use HandlesAuthorization;

    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(?User $user): bool
    {
        return $user !== null && (
            $this->rbac()->can($user, 'reports.audit')
            || $this->rbac()->can($user, 'payments.view')
        );
    }

    public function view(?User $user, LedgerEntry $record): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $record)
            && ($this->rbac()->can($user, 'reports.audit', $record)
                || $this->rbac()->can($user, 'payments.view', $record));
    }

    public function create(?User $user): bool
    {
        return $user !== null && $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    public function update(?User $user, LedgerEntry $record): bool
    {
        return false;
    }

    public function delete(?User $user, LedgerEntry $record): bool
    {
        return false;
    }

    public function deleteAny(?User $user): bool
    {
        return false;
    }

    private function belongsToUserTenant(User $user, LedgerEntry $record): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $record->tenant_id !== null
            && (int) $user->tenant_id === (int) $record->tenant_id;
    }
}
