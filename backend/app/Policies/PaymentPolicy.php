<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Payment;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * Phase 6 + P1-01: Authorization policy for the Payment model.
 */
class PaymentPolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->can($user, 'payments.view');
    }

    public function create(User $user): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public function view(User $user, Payment $record): bool
    {
        return $this->rbac()->can($user, 'payments.view', $record);
    }

    public function update(User $user, Payment $record): bool
    {
        if ($user->role === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $this->rbac()->can($user, 'payments.refund', $record);
    }

    public function delete(User $user, Payment $record): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }

    public function deleteAny(User $user): bool
    {
        return $user->role === RbacService::ROLE_SUPER_ADMIN;
    }
}
