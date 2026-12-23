<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\FieldTechnician;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Fail-closed tenant-scoped authorization policy for FieldTechnician.
 */
class FieldTechnicianPolicy
{
    use HandlesAuthorization;

    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(?User $user): bool
    {
        return $user !== null && (
            $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)
            || $this->rbac()->hasRole($user, RbacService::ROLE_TENANT_ADMIN)
            || $this->rbac()->hasRole($user, RbacService::ROLE_NOC_ENGINEER)
            || $this->rbac()->hasRole($user, RbacService::ROLE_HR_MANAGER)
            || $this->rbac()->hasRole($user, RbacService::ROLE_BILLING_AUDITOR)
        );
    }

    public function view(?User $user, FieldTechnician $record): bool
    {
        return $this->viewAny($user) && $user !== null && $this->belongsToUserTenant($user, $record);
    }

    public function create(?User $user): bool
    {
        return $user !== null && (
            $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)
            || $this->rbac()->hasRole($user, RbacService::ROLE_TENANT_ADMIN)
            || $this->rbac()->hasRole($user, RbacService::ROLE_NOC_ENGINEER)
            || $this->rbac()->hasRole($user, RbacService::ROLE_HR_MANAGER)
        );
    }

    public function update(?User $user, FieldTechnician $record): bool
    {
        return $this->create($user) && $user !== null && $this->belongsToUserTenant($user, $record);
    }

    public function delete(?User $user, FieldTechnician $record): bool
    {
        return $user !== null && $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    public function deleteAny(?User $user): bool
    {
        return $user !== null && $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    private function belongsToUserTenant(User $user, FieldTechnician $record): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $record->tenant_id !== null
            && (int) $user->tenant_id === (int) $record->tenant_id;
    }
}
