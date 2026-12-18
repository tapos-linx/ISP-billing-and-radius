<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Agent;
use App\Models\AgentCommission;
use App\Models\Employee;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class AgentCommissionPolicy
{
    use HandlesAuthorization;

    public function viewAny(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'agent_commissions.view');
    }

    public function view(?User $user, AgentCommission $commission): bool
    {
        return $user !== null && $this->belongsToUserTenant($user, $commission) && app(RbacService::class)->can($user, 'agent_commissions.view', $commission);
    }

    public function create(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'agent_commissions.create');
    }

    public function update(?User $user, AgentCommission $commission): bool
    {
        return $user !== null && $this->belongsToUserTenant($user, $commission) && app(RbacService::class)->can($user, 'agent_commissions.update', $commission);
    }

    public function delete(?User $user, AgentCommission $commission): bool
    {
        return $user !== null && $this->belongsToUserTenant($user, $commission) && app(RbacService::class)->can($user, 'agent_commissions.delete', $commission);
    }

    public function deleteAny(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'agent_commissions.deleteAny');
    }

    private function belongsToUserTenant(User $user, AgentCommission $commission): bool
    {
        if (app(RbacService::class)->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        $agent = $commission->agent;
        $employee = $agent instanceof Agent ? $agent->employee : null;
        $ownerUser = $employee instanceof Employee ? $employee->user : null;
        $recordTenantId = $ownerUser instanceof User ? $ownerUser->tenant_id : null;

        return $user->tenant_id !== null && $recordTenantId !== null && (int) $recordTenantId === (int) $user->tenant_id;
    }
}
