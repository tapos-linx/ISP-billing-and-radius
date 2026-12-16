<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Designation;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class DesignationPolicy
{
    use HandlesAuthorization;

    public function viewAny($user)
    {
        return RbacService::can($user, 'designations.view');
    }

    public function view($user, Designation $designation)
    {
        return RbacService::can($user, 'designations.view');
    }

    public function create($user)
    {
        return RbacService::can($user, 'designations.create');
    }

    public function update($user, Designation $designation)
    {
        return RbacService::can($user, 'designations.update');
    }

    public function delete($user, Designation $designation)
    {
        return RbacService::can($user, 'designations.delete');
    }

    public function deleteAny($user)
    {
        return RbacService::can($user, 'designations.deleteAny');
    }
}
