<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Fail-closed tenant-scoped policy for JournalEntry (append-only immutable ledger).
 *
 * Updates and deletes are unconditionally denied; corrections must use compensating
 * reversal journal entries.
 */
class JournalEntryPolicy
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

    public function view(?User $user, JournalEntry $record): bool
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

    public function update(?User $user, JournalEntry $record): bool
    {
        return false;
    }

    public function delete(?User $user, JournalEntry $record): bool
    {
        return false;
    }

    public function deleteAny(?User $user): bool
    {
        return false;
    }

    private function belongsToUserTenant(User $user, JournalEntry $record): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $record->tenant_id !== null
            && (int) $user->tenant_id === (int) $record->tenant_id;
    }
}
