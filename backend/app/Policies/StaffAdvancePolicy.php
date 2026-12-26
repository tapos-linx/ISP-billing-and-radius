<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\StaffAdvance;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Fail-closed tenant-scoped authorization policy for StaffAdvance.
 *
 * Enforces separation of duties: a staff member may NEVER approve, reject,
 * or disburse their own advance request, regardless of role.
 */
class StaffAdvancePolicy
{
    use HandlesAuthorization;

    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(?User $user): bool
    {
        return $user !== null && $this->rbac()->can($user, 'staff_advances.view');
    }

    public function view(?User $user, StaffAdvance $advance): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $advance)
            && $this->rbac()->can($user, 'staff_advances.view', $advance);
    }

    public function create(?User $user): bool
    {
        return $user !== null && $this->rbac()->can($user, 'staff_advances.create');
    }

    public function update(?User $user, StaffAdvance $advance): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $advance)
            && $this->rbac()->can($user, 'staff_advances.update', $advance);
    }

    public function approve(?User $user, StaffAdvance $advance): bool
    {
        if ($user === null || $this->isOwnAdvance($user, $advance)) {
            return false;
        }

        return $this->belongsToUserTenant($user, $advance)
            && $this->rbac()->can($user, 'staff_advances.approve', $advance);
    }

    public function reject(?User $user, StaffAdvance $advance): bool
    {
        if ($user === null || $this->isOwnAdvance($user, $advance)) {
            return false;
        }

        return $this->belongsToUserTenant($user, $advance)
            && $this->rbac()->can($user, 'staff_advances.approve', $advance);
    }

    public function disburse(?User $user, StaffAdvance $advance): bool
    {
        if ($user === null || $this->isOwnAdvance($user, $advance)) {
            return false;
        }

        return $this->belongsToUserTenant($user, $advance)
            && $this->rbac()->can($user, 'staff_advances.disburse', $advance);
    }

    public function delete(?User $user, StaffAdvance $advance): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $advance)
            && $this->rbac()->can($user, 'staff_advances.delete', $advance);
    }

    private function isOwnAdvance(User $user, StaffAdvance $advance): bool
    {
        return $advance->user_id !== null
            && (int) $user->id === (int) $advance->user_id;
    }

    private function belongsToUserTenant(User $user, StaffAdvance $advance): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $advance->tenant_id !== null
            && (int) $user->tenant_id === (int) $advance->tenant_id;
    }
}
