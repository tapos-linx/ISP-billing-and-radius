<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class PurchaseOrderPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['SuperAdmin', 'FinanceManager', 'Procurement']);
    }

    public function view(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->viewAny($user) ||
               ($user->tenant_id ?? 0) === ($purchaseOrder->tenant_id ?? 0);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole(['SuperAdmin', 'FinanceManager', 'Procurement']);
    }

    public function update(User $user, PurchaseOrder $purchaseOrder): bool
    {
        if ($user->hasRole('SuperAdmin')) {
            return true;
        }

        return ($user->hasRole('FinanceManager') ||
                ($user->hasRole('Procurement') && $purchaseOrder->tenant_id === $user->tenant_id)) &&
               $purchaseOrder->tenant_id === $user->tenant_id;
    }

    public function delete(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->hasRole('SuperAdmin');
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasRole('SuperAdmin');
    }
}
