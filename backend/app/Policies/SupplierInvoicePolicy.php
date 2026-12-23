<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class SupplierInvoicePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['SuperAdmin', 'FinanceManager', 'Accountant']);
    }

    public function view(User $user, SupplierInvoice $supplierInvoice): bool
    {
        return $this->viewAny($user) ||
               ($user->tenant_id ?? 0) === ($supplierInvoice->tenant_id ?? 0);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole(['SuperAdmin', 'FinanceManager', 'Procurement']);
    }

    public function update(User $user, SupplierInvoice $supplierInvoice): bool
    {
        if ($user->hasRole('SuperAdmin')) {
            return true;
        }

        return ($user->hasRole('FinanceManager') ||
                ($user->hasRole('Procurement') && $supplierInvoice->tenant_id === $user->tenant_id)) &&
               $supplierInvoice->tenant_id === $user->tenant_id;
    }

    public function delete(User $user, SupplierInvoice $supplierInvoice): bool
    {
        return $user->hasRole('SuperAdmin');
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasRole('SuperAdmin');
    }
}
