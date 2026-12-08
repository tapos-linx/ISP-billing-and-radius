<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * Phase 6 + P1-01: Authorization policy for the User model.
 */
class UserPolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->can($user, 'users.view');
    }

    public function create(User $user): bool
    {
        return $this->rbac()->can($user, 'users.manage');
    }

    public function view(User $user, User $record): bool
    {
        return $this->rbac()->can($user, 'users.view', $record);
    }

    public function update(User $user, User $record): bool
    {
        return $this->rbac()->can($user, 'users.manage', $record);
    }

    public function delete(User $user, User $record): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public function deleteAny(User $user): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }
}
