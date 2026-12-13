<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CgnatBinding;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * Authorization policy for CgnatBinding model.
 * SuperAdmin can manage all CGNAT bindings; others are restricted by tenant scope.
 */
class CgnatBindingPolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        // SuperAdmin has unrestricted access via wildcard permissions
        return $this->rbac()->can($user, 'cgnat_bindings.view');
    }

    public function create(User $user): bool
    {
        return $this->rbac()->can($user, 'cgnat_bindings.create');
    }

    public function view(User $user, CgnatBinding $record): bool
    {
        return $this->rbac()->can($user, 'cgnat_bindings.view', $record);
    }

    public function update(User $user, CgnatBinding $record): bool
    {
        return $this->rbac()->can($user, 'cgnat_bindings.update', $record);
    }

    public function delete(User $user, CgnatBinding $record): bool
    {
        return $this->rbac()->can($user, 'cgnat_bindings.delete', $record);
    }

    public function deleteAny(User $user): bool
    {
        return $this->rbac()->can($user, 'cgnat_bindings.delete');
    }
}
