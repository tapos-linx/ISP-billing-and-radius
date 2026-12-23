<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\InventoryWarehouse;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * Authorization policy for the InventoryWarehouse model.
 */
class InventoryWarehousePolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->can($user, 'inventory.view');
    }

    public function create(User $user): bool
    {
        return $this->rbac()->can($user, 'inventory.create');
    }

    public function view(User $user, InventoryWarehouse $record): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, InventoryWarehouse $record): bool
    {
        return $this->rbac()->can($user, 'inventory.edit');
    }

    public function delete(User $user, InventoryWarehouse $record): bool
    {
        if ($user->role === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $this->rbac()->can($user, 'inventory.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }
}
