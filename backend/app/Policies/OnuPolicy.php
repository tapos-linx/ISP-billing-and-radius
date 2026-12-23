<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Onu;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * P0-14: Authorization policy for the Onu model.
 *
 * SuperAdmin (olt.view / olt.manage) has full visibility and management.
 * TenantAdmin may view ONUs belonging strictly to their own tenant,
 * while provisioning/mutation remains SuperAdmin/olt.manage-only.
 */
class OnuPolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->can($user, 'olt.view');
    }

    public function create(User $user): bool
    {
        return $this->rbac()->can($user, 'olt.manage');
    }

    public function view(User $user, Onu $record): bool
    {
        if ($this->rbac()->can($user, 'olt.view', $record)) {
            return true;
        }

        return $this->rbac()->hasRole($user, RbacService::ROLE_TENANT_ADMIN)
            && $user->tenant_id !== null
            && (int) $user->tenant_id === (int) $record->tenant_id;
    }

    public function update(User $user, Onu $record): bool
    {
        return $this->rbac()->can($user, 'olt.manage', $record);
    }

    public function delete(User $user, Onu $record): bool
    {
        return $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)
            || $this->rbac()->can($user, 'olt.manage', $record);
    }

    public function deleteAny(User $user): bool
    {
        return $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }
}
