<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\WebhookSubscription;
use App\Services\Rbac\RbacService;

/**
 * Authorization policy for WebhookSubscription model.
 * SuperAdmin can manage all webhook subscriptions; others are restricted by tenant scope.
 */
class WebhookSubscriptionPolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->can($user, 'webhook_subscriptions.view');
    }

    public function create(User $user): bool
    {
        return $this->rbac()->can($user, 'webhook_subscriptions.create');
    }

    public function view(User $user, WebhookSubscription $record): bool
    {
        return $this->rbac()->can($user, 'webhook_subscriptions.view', $record);
    }

    public function update(User $user, WebhookSubscription $record): bool
    {
        return $this->rbac()->can($user, 'webhook_subscriptions.update', $record);
    }

    public function delete(User $user, WebhookSubscription $record): bool
    {
        return $this->rbac()->can($user, 'webhook_subscriptions.delete', $record);
    }

    public function deleteAny(User $user): bool
    {
        return $this->rbac()->can($user, 'webhook_subscriptions.delete');
    }
}
