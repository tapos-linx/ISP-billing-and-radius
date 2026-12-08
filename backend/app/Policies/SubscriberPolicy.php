<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Subscriber;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * Phase 6 + P1-01: Authorization policy for the Subscriber model.
 *
 * Permissions mirror RbacService::ROLE_PERMISSIONS. Cross-tenant access is
 * blocked by RbacService::can() when a resource is supplied.
 */
class SubscriberPolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->can($user, 'subscribers.view');
    }

    public function create(User $user): bool
    {
        return $this->rbac()->can($user, 'subscribers.create');
    }

    public function view(User $user, Subscriber $record): bool
    {
        return $this->rbac()->can($user, 'subscribers.view', $record);
    }

    public function update(User $user, Subscriber $record): bool
    {
        return $this->rbac()->can($user, 'subscribers.update', $record);
    }

    public function delete(User $user, Subscriber $record): bool
    {
        if ($user->role === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $this->rbac()->can($user, 'subscribers.delete', $record);
    }

    public function deleteAny(User $user): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }
}
