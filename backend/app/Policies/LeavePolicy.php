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

    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->can($user, 'leaves.view');
    }

    public function view(User $user, Leave $leave): bool
    {
        return $this->rbac()->can($user, 'leaves.view');
    }

    public function create(User $user): bool
    {
        return $this->rbac()->can($user, 'leaves.create');
    }

    public function update(User $user, Leave $leave): bool
    {
        return $this->rbac()->can($user, 'leaves.update');
    }

    public function delete(User $user, Leave $leave): bool
    {
        return $this->rbac()->can($user, 'leaves.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $this->rbac()->can($user, 'leaves.deleteAny');
    }
}
