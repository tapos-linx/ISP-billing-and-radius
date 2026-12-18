<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Designation;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class DesignationPolicy
{
    use HandlesAuthorization;

    public function viewAny(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'designations.view');
    }

    public function view(?User $user, Designation $designation): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'designations.view');
    }

    public function create(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'designations.create');
    }

    public function update(?User $user, Designation $designation): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'designations.update');
    }

    public function delete(?User $user, Designation $designation): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'designations.delete');
    }

    public function deleteAny(?User $user): bool
    {
        return $user !== null && app(RbacService::class)->can($user, 'designations.deleteAny');
    }
}
