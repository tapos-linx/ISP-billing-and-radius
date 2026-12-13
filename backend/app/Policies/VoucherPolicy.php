<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\HotspotVoucher;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * Authorization policy for HotspotVoucher model.
 * SuperAdmin can manage all vouchers; others are restricted by tenant scope.
 */
class VoucherPolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->can($user, 'hotspot_vouchers.view');
    }

    public function create(User $user): bool
    {
        return $this->rbac()->can($user, 'hotspot_vouchers.create');
    }

    public function view(User $user, HotspotVoucher $record): bool
    {
        return $this->rbac()->can($user, 'hotspot_vouchers.view', $record);
    }

    public function update(User $user, HotspotVoucher $record): bool
    {
        return $this->rbac()->can($user, 'hotspot_vouchers.update', $record);
    }

    public function delete(User $user, HotspotVoucher $record): bool
    {
        return $this->rbac()->can($user, 'hotspot_vouchers.delete', $record);
    }

    public function deleteAny(User $user): bool
    {
        return $this->rbac()->can($user, 'hotspot_vouchers.delete');
    }
}
