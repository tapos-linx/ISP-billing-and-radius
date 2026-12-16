<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Attendance;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class AttendancePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        $rbacService = new RbacService;

        return $rbacService->can($user, 'attendance.view');
    }

    public function view(User $user, Attendance $attendance): bool
    {
        $rbacService = new RbacService;

        return $rbacService->can($user, 'attendance.view');
    }

    public function create(User $user): bool
    {
        $rbacService = new RbacService;

        return $rbacService->can($user, 'attendance.create');
    }

    public function update(User $user, Attendance $attendance): bool
    {
        $rbacService = new RbacService;

        return $rbacService->can($user, 'attendance.update');
    }

    public function delete(User $user, Attendance $attendance): bool
    {
        $rbacService = new RbacService;

        return $rbacService->can($user, 'attendance.delete');
    }

    public function deleteAny(User $user): bool
    {
        $rbacService = new RbacService;

        return $rbacService->can($user, 'attendance.deleteAny');
    }
}
