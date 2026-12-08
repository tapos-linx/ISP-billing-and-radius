<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * Phase 6 + P1-01: Authorization policy for the Tenant model.
 *
 * Tenant management is a SuperAdmin-only concern. TenantAdmin and other
 * roles never create/edit/delete tenants.
 */
class TenantPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public function create(User $user): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public function view(User $user, Tenant $record): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public function update(User $user, Tenant $record): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public function delete(User $user, Tenant $record): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public function deleteAny(User $user): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }
}
