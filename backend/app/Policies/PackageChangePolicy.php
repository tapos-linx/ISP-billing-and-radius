<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PackageChange;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Fail-closed tenant-scoped policy for PackageChange (append-only change history).
 *
 * Updates and deletes are unconditionally denied to preserve billing/tariff audit trails.
 */
class PackageChangePolicy
{
    use HandlesAuthorization;

    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(?User $user): bool
    {
        return $user !== null && (
            $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)
            || $this->rbac()->hasRole($user, RbacService::ROLE_TENANT_ADMIN)
            || $this->rbac()->hasRole($user, RbacService::ROLE_BILLING_AUDITOR)
            || $this->rbac()->hasRole($user, RbacService::ROLE_BILLING_CLERK)
        );
    }

    public function view(?User $user, PackageChange $record): bool
    {
        return $this->viewAny($user) && $user !== null && $this->belongsToUserTenant($user, $record);
    }

    public function create(?User $user): bool
    {
        return $user !== null && (
            $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)
            || $this->rbac()->hasRole($user, RbacService::ROLE_TENANT_ADMIN)
        );
    }

    public function update(?User $user, PackageChange $record): bool
    {
        return false;
    }

    public function delete(?User $user, PackageChange $record): bool
    {
        return false;
    }

    public function deleteAny(?User $user): bool
    {
        return false;
    }

    private function belongsToUserTenant(User $user, PackageChange $record): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $record->tenant_id !== null
            && (int) $user->tenant_id === (int) $record->tenant_id;
    }
}
