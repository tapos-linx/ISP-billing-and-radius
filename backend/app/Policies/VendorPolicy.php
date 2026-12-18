<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\Vendor;
use Illuminate\Auth\Access\HandlesAuthorization;

class VendorPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['SuperAdmin', 'FinanceManager', 'OperationsStaff']);
    }

    public function view(User $user, Vendor $vendor): bool
    {
        return $this->viewAny($user) ||
               ($user->tenant_id ?? 0) === ($vendor->tenant_id ?? 0);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole(['SuperAdmin', 'FinanceManager', 'Procurement']);
    }

    public function update(User $user, Vendor $vendor): bool
    {
        if ($user->hasRole('SuperAdmin')) {
            return true;
        }

        return ($user->hasRole('FinanceManager') ||
                ($user->hasRole('Procurement') && $vendor->tenant_id === $user->tenant_id)) &&
               $vendor->tenant_id === $user->tenant_id;
    }

    public function delete(User $user, Vendor $vendor): bool
    {
        return $user->hasRole('SuperAdmin');
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasRole('SuperAdmin');
    }
}
