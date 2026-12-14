<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Ticket;
use App\Models\User;
use App\Services\Rbac\RbacService;

/**
 * P1-01: Authorization policy for the Ticket model.
 *
 * `tickets.view` grants read access; `tickets.manage` grants create/update/delete.
 * The `edit`/`delete` class-level abilities are declared alongside the standard
 * policy methods so Gate checks made against Ticket::class (Filament resource
 * authorization) resolve to a real capability instead of failing closed silently.
 */
class TicketPolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->can($user, 'tickets.view');
    }

    public function create(User $user): bool
    {
        return $this->rbac()->can($user, 'tickets.manage');
    }

    public function edit(User $user): bool
    {
        return $this->rbac()->can($user, 'tickets.manage');
    }

    public function view(User $user, Ticket $record): bool
    {
        return $this->rbac()->can($user, 'tickets.view', $record);
    }

    public function update(User $user, Ticket $record): bool
    {
        return $this->rbac()->can($user, 'tickets.manage', $record);
    }

    public function delete(User $user, ?Ticket $record = null): bool
    {
        return $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)
            || $this->rbac()->can($user, 'tickets.manage', $record);
    }

    public function deleteAny(User $user): bool
    {
        return $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }
}
