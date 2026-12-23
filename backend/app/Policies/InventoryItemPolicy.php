<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\InventoryItem;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * Authorization policy for the InventoryItem model.
 *
 * Inventory operations are gated on inventory.* permissions, with subscribers.*
 * permissions retained for backward compatibility with CPE assignment flows.
 * Cross-tenant access is blocked by the TenantScope global scope on the model.
 */
class InventoryItemPolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->can($user, 'inventory.view')
            || $this->rbac()->can($user, 'subscribers.view');
    }

    public function create(User $user): bool
    {
        return $this->rbac()->can($user, 'inventory.create')
            || $this->rbac()->can($user, 'subscribers.create');
    }

    public function view(User $user, InventoryItem $record): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, InventoryItem $record): bool
    {
        return $this->rbac()->can($user, 'inventory.edit')
            || $this->rbac()->can($user, 'subscribers.update');
    }

    public function delete(User $user, InventoryItem $record): bool
    {
        if ($user->role === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $this->rbac()->can($user, 'inventory.delete')
            || $this->rbac()->can($user, 'subscribers.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }
}
