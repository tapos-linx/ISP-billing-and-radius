<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Agent;
use App\Models\Employee;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class AgentPolicy
{
    use HandlesAuthorization;

    public function viewAny(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'agents.view');
    }

    public function view(?User $user, Agent $agent): bool
    {
        return $user !== null && $this->belongsToUserTenant($user, $agent) && app(RbacService::class)->can($user, 'agents.view', $agent);
    }

    public function create(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'agents.create');
    }

    public function update(?User $user, Agent $agent): bool
    {
        return $user !== null && $this->belongsToUserTenant($user, $agent) && app(RbacService::class)->can($user, 'agents.update', $agent);
    }

    public function delete(?User $user, Agent $agent): bool
    {
        return $user !== null && $this->belongsToUserTenant($user, $agent) && app(RbacService::class)->can($user, 'agents.delete', $agent);
    }

    public function deleteAny(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'agents.deleteAny');
    }

    private function belongsToUserTenant(User $user, Agent $agent): bool
    {
        if (app(RbacService::class)->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        $employee = $agent->employee;
        $ownerUser = $employee instanceof Employee ? $employee->user : null;
        $recordTenantId = $ownerUser instanceof User ? $ownerUser->tenant_id : null;

        return $user->tenant_id !== null && $recordTenantId !== null && (int) $recordTenantId === (int) $user->tenant_id;
    }
}
