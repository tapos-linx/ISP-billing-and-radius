<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * Phase 6 + P1-01: Authorization policy for the Invoice model.
 *
 * Permissions mirror RbacService::ROLE_PERMISSIONS. Cross-tenant access is
 * blocked by RbacService::can() when a resource is supplied.
 */
class InvoicePolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->can($user, 'invoices.view');
    }

    public function create(User $user): bool
    {
        return $this->rbac()->can($user, 'invoices.create');
    }

    public function view(User $user, Invoice $record): bool
    {
        return $this->rbac()->can($user, 'invoices.view', $record);
    }

    public function update(User $user, Invoice $record): bool
    {
        return $this->rbac()->can($user, 'invoices.update', $record);
    }

    public function delete(User $user, Invoice $record): bool
    {
        if ($user->role === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $this->rbac()->can($user, 'invoices.settle', $record);
    }

    public function deleteAny(User $user): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }
}
