<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Attendance;
use App\Services\Rbac\RbacService;
use Illuminate\Auth\Access\HandlesAuthorization;

class AttendancePolicy
{
    use HandlesAuthorization;

    public function viewAny($user)
    {
        return RbacService::can($user, 'attendance.view');
    }

    public function view($user, Attendance $attendance)
    {
        return RbacService::can($user, 'attendance.view');
    }

    public function create($user)
    {
        return RbacService::can($user, 'attendance.create');
    }

    public function update($user, Attendance $attendance)
    {
        return RbacService::can($user, 'attendance.update');
    }

    public function delete($user, Attendance $attendance)
    {
        return RbacService::can($user, 'attendance.delete');
    }

    public function deleteAny($user)
    {
        return RbacService::can($user, 'attendance.deleteAny');
    }
}
