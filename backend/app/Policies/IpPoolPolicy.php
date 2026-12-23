<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\IpPool;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Fail-closed tenant-scoped authorization policy for IpPool.
 */
class IpPoolPolicy
{
    use HandlesAuthorization;

    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(?User $user): bool
    {
        return $user !== null && $this->rbac()->can($user, 'ip_pools.view');
    }

    public function view(?User $user, IpPool $record): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $record)
            && $this->rbac()->can($user, 'ip_pools.view', $record);
    }

    public function create(?User $user): bool
    {
        return $user !== null && $this->rbac()->can($user, 'ip_pools.manage');
    }

    public function update(?User $user, IpPool $record): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $record)
            && $this->rbac()->can($user, 'ip_pools.manage', $record);
    }

    public function delete(?User $user, IpPool $record): bool
    {
        return $user !== null && $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    public function deleteAny(?User $user): bool
    {
        return $user !== null && $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    private function belongsToUserTenant(User $user, IpPool $record): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $record->tenant_id !== null
            && (int) $user->tenant_id === (int) $record->tenant_id;
    }
}
