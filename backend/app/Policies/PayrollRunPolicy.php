<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PayrollRun;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Fail-closed tenant-scoped authorization policy for monthly PayrollRun.
 */
class PayrollRunPolicy
{
    use HandlesAuthorization;

    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(?User $user): bool
    {
        return $user !== null && $this->rbac()->can($user, 'payroll_runs.view');
    }

    public function view(?User $user, PayrollRun $run): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, (int) $run->tenant_id)
            && $this->rbac()->can($user, 'payroll_runs.view', $run);
    }

    public function generate(?User $user, ?int $tenantId = null): bool
    {
        if ($user === null || ! $this->rbac()->can($user, 'payroll_runs.generate')) {
            return false;
        }

        if ($tenantId !== null) {
            return $this->belongsToUserTenant($user, $tenantId);
        }

        return true;
    }

    private function belongsToUserTenant(User $user, int $tenantId): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $tenantId > 0
            && (int) $user->tenant_id === $tenantId;
    }
}
