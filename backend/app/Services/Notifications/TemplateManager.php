<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\NotificationPreference;
use App\Models\NotificationTemplate;
use Illuminate\Database\Eloquent\Collection;

class TemplateManager
{
    /**
     * Get templates for a tenant, optionally filtered by channel.
     */
    public function getTemplates(int $tenantId, ?string $channel = null): Collection
    {
        $query = NotificationTemplate::where('tenant_id', $tenantId);

        if ($channel) {
            $query->where('channel', $channel);
        }

        return $query->active()->get();
    }

    /**
     * Get available channels for a subscriber based on their preferences and available templates.
     */
    public function getAvailableChannels(int $tenantId, string $subscriberId): array
    {
        $preferences = NotificationPreference::where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->where('enabled', true)
            ->pluck('channel')
            ->toArray();

        $available = [];

        foreach ($preferences as $channel) {
            $templates = $this->getTemplates($tenantId, $channel);
            if ($templates->isNotEmpty()) {
                $available[$channel] = $templates->pluck('code')->toArray();
            }
        }

        return $available;
    }

    /**
     * Save a notification template.
     */
    public function saveTemplate(
        int $tenantId,
        string $channel,
        string $code,
        string $body,
        ?string $subject,
        array $variables,
        bool $isActive = true
    ): NotificationTemplate {
        return NotificationTemplate::updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'channel' => $channel,
                'code' => $code,
            ],
            [
                'body' => $body,
                'subject' => $subject,
                'variables' => $variables,
                'is_active' => $isActive,
            ]
        );
    }

    /**
     * Delete a notification template.
     */
    public function deleteTemplate(int $tenantId, string $channel, string $code): bool
    {
        $deleted = NotificationTemplate::where('tenant_id', $tenantId)
            ->where('channel', $channel)
            ->where('code', $code)
            ->delete();

        return $deleted > 0;
    }

    /**
     * Get templates by channel.
     */
    public function getByChannel(int $tenantId, string $channel): Collection
    {
        return NotificationTemplate::where('tenant_id', $tenantId)
            ->where('channel', $channel)
            ->active()
            ->get();
    }

    /**
     * Validate and render template variables.
     */
    public function renderTemplate(string $templateCode, string $body, array $variables): string
    {
        $rendered = $body;

        foreach ($variables as $key => $val) {
            $rendered = str_replace(
                ['{{'.$key.'}}', '{{ '.$key.' }}'],
                $val,
                $rendered
            );
        }

        return $rendered;
    }

    /**
     * Check if a template code exists for a tenant and channel.
     */
    public function exists(int $tenantId, string $channel, string $code): bool
    {
        return NotificationTemplate::where('tenant_id', $tenantId)
            ->where('channel', $channel)
            ->where('code', $code)
            ->exists();
    }
}
