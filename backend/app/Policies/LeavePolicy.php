<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Leave;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class LeavePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        @phpstan-ignore-line
        return RbacService::can($user, 'leaves.view');
    }

    @phpstan-ignore-line
    public function view(User $user, Leave $leave): bool
    {
        return RbacService::can($user, 'leaves.view');
    }

    @phpstan-ignore-line
    public function create(User $user): bool
    {
        return RbacService::can($user, 'leaves.create');
    }

    @phpstan-ignore-line
    public function update(User $user, Leave $leave): bool
    {
        return RbacService::can($user, 'leaves.update');
    }

    @phpstan-ignore-line
    public function delete(User $user, Leave $leave): bool
    {
        return RbacService::can($user, 'leaves.delete');
    }

    @phpstan-ignore-line
    public function deleteAny(User $user): bool
    {
        return RbacService::can($user, 'leaves.deleteAny');
    }
}
