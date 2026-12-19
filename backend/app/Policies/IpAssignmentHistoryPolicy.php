<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\IpAssignmentHistory;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Fail-closed tenant-scoped policy for IpAssignmentHistory (append-only audit log).
 *
 * Updates and deletes are unconditionally denied to preserve IP assignment auditability
 * for BTRC/IPDR compliance.
 */
class IpAssignmentHistoryPolicy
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

    public function view(?User $user, IpAssignmentHistory $record): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $record)
            && $this->rbac()->can($user, 'ip_pools.view', $record);
    }

    public function create(?User $user): bool
    {
        return $user !== null && $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    public function update(?User $user, IpAssignmentHistory $record): bool
    {
        return false;
    }

    public function delete(?User $user, IpAssignmentHistory $record): bool
    {
        return false;
    }

    public function deleteAny(?User $user): bool
    {
        return false;
    }

    private function belongsToUserTenant(User $user, IpAssignmentHistory $record): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $record->tenant_id !== null
            && (int) $user->tenant_id === (int) $record->tenant_id;
    }
}
