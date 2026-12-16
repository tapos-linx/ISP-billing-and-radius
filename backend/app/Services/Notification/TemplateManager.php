<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Models\NotificationPreference;
use App\Models\NotificationTemplate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Notification Template Manager
 *
 * Manages notification templates, variable substitution, and
 * channel preference resolution for multi-channel delivery.
 */
class TemplateManager
{
    /**
     * Get a template by channel and code.
     *
     * @return NotificationTemplate|null
     */
    public function getTemplate(int $tenantId, string $channel, string $code): ?NotificationTemplate
    {
        return NotificationTemplate::where('tenant_id', $tenantId)
            ->where('channel', $channel)
            ->where('code', $code)
            ->where('is_active', true)
            ->first();
    }

    /**
     * Render a template with variables.
     *
     * @param  array<string, mixed>  $variables
     * @return array{subject: string, body: string}
     */
    public function render(NotificationTemplate $template, array $variables = []): array
    {
        $subject = $this->replaceVariables($template->subject ?? '', $variables);
        $body = $this->replaceVariables($template->body, $variables);

        return [
            'subject' => $subject,
            'body' => $body,
        ];
    }

    /**
     * Replace variables in a string using {{variable}} syntax.
     *
     * @param  array<string, mixed>  $variables
     */
    protected function replaceVariables(string $text, array $variables): string
    {
        foreach ($variables as $key => $value) {
            $text = str_replace(
                ['{{'.$key.'}}', '{{ '.$key.' }}', '{'.$key.'}'],
                (string) $value,
                $text
            );
        }

        // Remove any unreplaced variables (optional: could throw instead)
        $text = preg_replace('/\{\{[^}]+\}\}/', '', $text);
        $text = preg_replace('/\{[^}]+\}/', '', $text);

        return $text;
    }

    /**
     * Create or update a notification template.
     *
     * @param  array<string, mixed>  $variables  Expected variables for validation
     */
    public function saveTemplate(
        int $tenantId,
        string $channel,
        string $code,
        string $body,
        ?string $subject = null,
        array $variables = [],
        bool $isActive = true
    ): NotificationTemplate {
        return NotificationTemplate::updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'channel' => $channel,
                'code' => $code,
            ],
            [
                'subject' => $subject,
                'body' => $body,
                'variables' => $variables ?: null,
                'is_active' => $isActive,
            ]
        );
    }

    /**
     * Get all active templates for a tenant and channel.
     *
     * @return Collection<int, NotificationTemplate>
     */
    public function getTemplates(int $tenantId, ?string $channel = null): Collection
    {
        $query = NotificationTemplate::where('tenant_id', $tenantId)
            ->where('is_active', true);

        if ($channel) {
            $query->where('channel', $channel);
        }

        return $query->orderBy('channel')->orderBy('code')->get();
    }

    /**
     * Delete a template.
     */
    public function deleteTemplate(int $tenantId, string $channel, string $code): bool
    {
        return NotificationTemplate::where('tenant_id', $tenantId)
            ->where('channel', $channel)
            ->where('code', $code)
            ->delete() > 0;
    }

    /**
     * Check if a channel is enabled for a subscriber.
     */
    public function isChannelEnabled(int $tenantId, ?string $subscriberId, string $channel): bool
    {
        return NotificationPreference::isEnabled($tenantId, $subscriberId, $channel);
    }

    /**
     * Check if current time is within quiet hours for a channel.
     */
    public function isQuietHours(int $tenantId, ?string $subscriberId, string $channel): bool
    {
        return NotificationPreference::isQuietHours($tenantId, $subscriberId, $channel);
    }

    /**
     * Get the priority for a channel (lower = higher priority).
     */
    public function getChannelPriority(int $tenantId, ?string $subscriberId, string $channel): int
    {
        return NotificationPreference::getPriority($tenantId, $subscriberId, $channel);
    }

    /**
     * Get the best available channel for a subscriber based on preferences.
     *
     * Returns channels sorted by priority (enabled, not in quiet hours).
     *
     * @return array<int, string> List of channel names in priority order
     */
    public function getAvailableChannels(int $tenantId, ?string $subscriberId): array
    {
        $channels = ['sms', 'email', 'whatsapp', 'push'];

        return collect($channels)
            ->filter(fn ($channel) => $this->isChannelEnabled($tenantId, $subscriberId, $channel))
            ->filter(fn ($channel) => ! $this->isQuietHours($tenantId, $subscriberId, $channel))
            ->sortBy(fn ($channel) => $this->getChannelPriority($tenantId, $subscriberId, $channel))
            ->values()
            ->toArray();
    }

    /**
     * Dispatch a notification to the best available channel.
     *
     * @param  array<string, mixed>  $variables
     * @return array{success: bool, channel?: string, log_id?: int, error?: string}
     */
    public function dispatchBest(
        int $tenantId,
        ?string $subscriberId,
        string $templateCode,
        array $variables = [],
        array $recipients = [] // channel => recipient
    ): array {
        $availableChannels = $this->getAvailableChannels($tenantId, $subscriberId);

        foreach ($availableChannels as $channel) {
            if (! isset($recipients[$channel]) || empty($recipients[$channel])) {
                continue;
            }

            $template = $this->getTemplate($tenantId, $channel, $templateCode);

            if (! $template) {
                continue;
            }

            $rendered = $this->render($template, $variables);

            // Create log entry
            $logId = DB::table('notification_logs')->insertGetId([
                'tenant_id' => $tenantId,
                'subscriber_id' => $subscriberId,
                'channel' => $channel,
                'recipient' => $recipients[$channel],
                'template_code' => $templateCode,
                'content' => $rendered['body'],
                'status' => 'queued',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Dispatch job
            \App\Jobs\SendTransactionalNotificationJob::dispatch(
                $channel,
                $recipients[$channel],
                $templateCode,
                $rendered['body'],
                $rendered['subject'],
                $subscriberId,
                $tenantId,
                $logId
            )->onQueue('notifications');

            return [
                'success' => true,
                'channel' => $channel,
                'log_id' => $logId,
            ];
        }

        return [
            'success' => false,
            'error' => 'No available channels for delivery',
        ];
    }

    /**
     * Dispatch to all available channels (broadcast).
     *
     * @param  array<string, mixed>  $variables
     * @return array<int, array{success: bool, channel: string, log_id?: int}>
     */
    public function broadcast(
        int $tenantId,
        ?string $subscriberId,
        string $templateCode,
        array $variables = [],
        array $recipients = [] // channel => recipient
    ): array {
        $results = [];
        $availableChannels = $this->getAvailableChannels($tenantId, $subscriberId);

        foreach ($availableChannels as $channel) {
            if (! isset($recipients[$channel]) || empty($recipients[$channel])) {
                continue;
            }

            $template = $this->getTemplate($tenantId, $channel, $templateCode);

            if (! $template) {
                $results[] = [
                    'success' => false,
                    'channel' => $channel,
                    'error' => 'Template not found',
                ];
                continue;
            }

            $rendered = $this->render($template, $variables);

            $logId = DB::table('notification_logs')->insertGetId([
                'tenant_id' => $tenantId,
                'subscriber_id' => $subscriberId,
                'channel' => $channel,
                'recipient' => $recipients[$channel],
                'template_code' => $templateCode,
                'content' => $rendered['body'],
                'status' => 'queued',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            \App\Jobs\SendTransactionalNotificationJob::dispatch(
                $channel,
                $recipients[$channel],
                $templateCode,
                $rendered['body'],
                $rendered['subject'],
                $subscriberId,
                $tenantId,
                $logId
            )->onQueue('notifications');

            $results[] = [
                'success' => true,
                'channel' => $channel,
                'log_id' => $logId,
            ];
        }

        return $results;
    }
}