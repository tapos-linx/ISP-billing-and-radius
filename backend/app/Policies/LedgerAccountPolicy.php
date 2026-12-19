<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\LedgerAccount;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Fail-closed tenant-scoped authorization policy for LedgerAccount (chart of accounts).
 */
class LedgerAccountPolicy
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

    public function view(?User $user, LedgerAccount $record): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $record)
            && ($this->rbac()->can($user, 'reports.audit', $record)
                || $this->rbac()->can($user, 'payments.view', $record));
    }

    public function create(?User $user): bool
    {
        return $user !== null && (
            $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)
            || $this->rbac()->hasRole($user, RbacService::ROLE_TENANT_ADMIN)
        );
    }

    public function update(?User $user, LedgerAccount $record): bool
    {
        if ($user === null) {
            return false;
        }

        if ($this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)) {
            return true;
        }

        return $this->rbac()->hasRole($user, RbacService::ROLE_TENANT_ADMIN)
            && $this->belongsToUserTenant($user, $record);
    }

    public function delete(?User $user, LedgerAccount $record): bool
    {
        return $user !== null && $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    public function deleteAny(?User $user): bool
    {
        return $user !== null && $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    private function belongsToUserTenant(User $user, LedgerAccount $record): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $record->tenant_id !== null
            && (int) $user->tenant_id === (int) $record->tenant_id;
    }
}
