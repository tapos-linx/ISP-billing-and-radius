<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\StaffSalaryStructure;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class StaffSalaryStructurePolicy
{
    use HandlesAuthorization;

    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(?User $user): bool
    {
        return $user !== null && $this->rbac()->can($user, 'staff_salary_structures.view');
    }

    public function view(?User $user, StaffSalaryStructure $structure): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $structure)
            && $this->rbac()->can($user, 'staff_salary_structures.view', $structure);
    }

    public function create(?User $user): bool
    {
        return $user !== null && $this->rbac()->can($user, 'staff_salary_structures.create');
    }

    public function update(?User $user, StaffSalaryStructure $structure): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $structure)
            && $this->rbac()->can($user, 'staff_salary_structures.update', $structure);
    }

    public function delete(?User $user, StaffSalaryStructure $structure): bool
    {
        return $user !== null
            && $this->belongsToUserTenant($user, $structure)
            && $this->rbac()->can($user, 'staff_salary_structures.delete', $structure);
    }

    private function belongsToUserTenant(User $user, StaffSalaryStructure $structure): bool
    {
        if ($this->rbac()->normalizeRole($user->role) === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        return $user->tenant_id !== null
            && $structure->tenant_id !== null
            && (int) $user->tenant_id === (int) $structure->tenant_id;
    }
}
