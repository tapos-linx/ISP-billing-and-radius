<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Olt;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * P0-14: Authorization policy for the Olt model.
 *
 * `olt.view` grants read access; `olt.manage` grants create/update/delete.
 * Mirrors OltDevicePolicy so the Olt Filament resource consults server-side
 * authorization instead of relying on UI-level navigation hiding.
 */
class OltPolicy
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

    public function view(User $user, Olt $record): bool
    {
        return $this->rbac()->can($user, 'olt.view', $record);
    }

    public function update(User $user, Olt $record): bool
    {
        return $this->rbac()->can($user, 'olt.manage', $record);
    }

    public function delete(User $user, Olt $record): bool
    {
        return $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)
            || $this->rbac()->can($user, 'olt.manage', $record);
    }

    public function deleteAny(User $user): bool
    {
        return $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }
}
