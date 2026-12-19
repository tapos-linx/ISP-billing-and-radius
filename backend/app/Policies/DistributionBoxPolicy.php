<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\DistributionBox;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Fail-closed tenant-scoped authorization policy for DistributionBox.
 */
class DistributionBoxPolicy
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
            || $this->rbac()->hasRole($user, RbacService::ROLE_NOC_ENGINEER)
        );
    }

    public function view(?User $user, DistributionBox $record): bool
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

    public function update(?User $user, DistributionBox $record): bool
    {
        return $this->create($user) && $user !== null && $this->belongsToUserTenant($user, $record);
    }

    public function delete(?User $user, DistributionBox $record): bool
    {
        return $user !== null && $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    public function deleteAny(?User $user): bool
    {
        return $user !== null && $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    private function belongsToUserTenant(User $user, DistributionBox $record): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $record->tenant_id !== null
            && (int) $user->tenant_id === (int) $record->tenant_id;
    }
}
