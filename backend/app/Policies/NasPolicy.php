<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Nas;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * Phase 6 + P1-01: Authorization policy for the Nas model.
 *
 * `nas.view` grants read access; `nas.manage` grants create/update/delete.
 * Cross-tenant access is blocked by RbacService::can() when a resource is supplied.
 */
class NasPolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->can($user, 'nas.view');
    }

    public function create(User $user): bool
    {
        return $this->rbac()->can($user, 'nas.manage');
    }

    public function view(User $user, Nas $record): bool
    {
        return $this->rbac()->can($user, 'nas.view', $record);
    }

    public function update(User $user, Nas $record): bool
    {
        return $this->rbac()->can($user, 'nas.manage', $record);
    }

    public function delete(User $user, Nas $record): bool
    {
        if ($user->role === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $this->rbac()->can($user, 'nas.manage', $record);
    }

    public function deleteAny(User $user): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }
}
