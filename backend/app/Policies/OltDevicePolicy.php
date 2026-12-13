<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\OltDevice;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * P5-01: Authorization policy for the OltDevice model.
 *
 * `olt.view` grants read access; `olt.manage` grants create/update/delete.
 * Mirrors NasPolicy so the OltDevice Filament resource consults server-side
 * authorization instead of relying on UI-level navigation hiding.
 */
class OltDevicePolicy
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

    public function view(User $user, OltDevice $record): bool
    {
        return $this->rbac()->can($user, 'olt.view', $record);
    }

    public function update(User $user, OltDevice $record): bool
    {
        return $this->rbac()->can($user, 'olt.manage', $record);
    }

    public function delete(User $user, OltDevice $record): bool
    {
        return $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)
            || $this->rbac()->can($user, 'olt.manage', $record);
    }

    public function deleteAny(User $user): bool
    {
        return $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }
}
