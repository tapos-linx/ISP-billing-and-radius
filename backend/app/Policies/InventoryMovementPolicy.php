<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\InventoryMovement;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * Authorization policy for the InventoryMovement model.
 *
 * Movement records are an immutable audit trail. Create, update, and delete
 * are always denied — movements are only ever written by the inventory service
 * when items are received, assigned, returned, transferred, or replaced.
 */
class InventoryMovementPolicy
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
        return false;
    }

    public function view(User $user, InventoryMovement $record): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, InventoryMovement $record): bool
    {
        return false;
    }

    public function delete(User $user, InventoryMovement $record): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
