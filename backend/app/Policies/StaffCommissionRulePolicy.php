<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\StaffCommissionRule;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class StaffCommissionRulePolicy
{
    use HandlesAuthorization;

    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(?User $user): bool
    {
        return $user !== null && $this->rbac()->can($user, 'staff_commission_rules.view');
    }

    public function view(?User $user, StaffCommissionRule $rule): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $rule)
            && $this->rbac()->can($user, 'staff_commission_rules.view', $rule);
    }

    public function create(?User $user): bool
    {
        return $user !== null && $this->rbac()->can($user, 'staff_commission_rules.create');
    }

    public function update(?User $user, StaffCommissionRule $rule): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $rule)
            && $this->rbac()->can($user, 'staff_commission_rules.update', $rule);
    }

    public function delete(?User $user, StaffCommissionRule $rule): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $rule)
            && $this->rbac()->can($user, 'staff_commission_rules.delete', $rule);
    }

    private function belongsToUserTenant(User $user, StaffCommissionRule $rule): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $rule->tenant_id !== null
            && (int) $user->tenant_id === (int) $rule->tenant_id;
    }
}
