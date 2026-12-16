<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Leave;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class LeavePolicy
{
    use HandlesAuthorization;

    public function viewAny($user)
    {
        return RbacService::can($user, 'leaves.view');
    }

    public function view($user, Leave $leave)
    {
        return RbacService::can($user, 'leaves.view');
    }

    public function create($user)
    {
        return RbacService::can($user, 'leaves.create');
    }

    public function update($user, Leave $leave)
    {
        return RbacService::can($user, 'leaves.update');
    }

    public function delete($user, Leave $leave)
    {
        return RbacService::can($user, 'leaves.delete');
    }

    public function deleteAny($user)
    {
        return RbacService::can($user, 'leaves.deleteAny');
    }
}
