<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * Phase 6 + P1-01: Authorization policy for the User model.
 * ResellerResource management is SuperAdmin-only; individual user permissions
 * are handled via the RbacService for tenant-scoped operations.
 */
class UserPolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        // Only SuperAdmin and TenantAdmin can view user listings
        // (ResellerResource access for listing, tenant-scoped for TenantAdmin)
        return $this->rbac()->can($user, 'users.view');
    }

    public function create(User $user): bool
    {
        // Only SuperAdmin can create users (ResellerResource creation)
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public function view(User $user, User $record): bool
    {
        return $this->rbac()->can($user, 'users.view', $record);
    }

    public function edit(User $user, User $record): bool
    {
        // Editing users is SuperAdmin-only
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public function update(User $user, User $record): bool
    {
        // Alias for edit - keeping for flexibility
        return $this->edit($user, $record);
    }

    public function delete(User $user, User $record): bool
    {
        // Deleting users is SuperAdmin-only
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public function deleteAny(User $user): bool
    {
        // Deleting all users is SuperAdmin-only
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }
}
