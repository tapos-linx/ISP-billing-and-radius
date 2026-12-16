<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Notification Preference Model
 *
 * Stores per-subscriber, per-channel notification preferences
 * including enable/disable, priority, quiet hours, and conditions.
 */
class NotificationPreference extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'notification_preferences';

    protected $fillable = [
        'tenant_id',
        'subscriber_id',
        'channel',
        'enabled',
        'priority',
        'quiet_hours',
        'conditions',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'enabled' => 'boolean',
        'priority' => 'integer',
        'quiet_hours' => 'array',
        'conditions' => 'array',
    ];

    /**
     * The subscriber associated with the preference.
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id', 'subscriber_id');
    }

    /**
     * Get default preferences for a subscriber.
     *
     * @return array<int, array{channel: string, enabled: bool, priority: int}>
     */
    public static function getDefaults(): array
    {
        return [
            ['channel' => 'sms', 'enabled' => true, 'priority' => 10],
            ['channel' => 'email', 'enabled' => true, 'priority' => 20],
            ['channel' => 'whatsapp', 'enabled' => false, 'priority' => 30],
            ['channel' => 'push', 'enabled' => true, 'priority' => 40],
        ];
    }

    /**
     * Check if a channel is enabled for a subscriber.
     */
    public static function isEnabled(int $tenantId, ?string $subscriberId, string $channel): bool
    {
        $preference = static::where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->where('channel', $channel)
            ->first();

        // If no preference exists, check defaults
        if (! $preference) {
            $defaults = self::getDefaults();
            $default = collect($defaults)->firstWhere('channel', $channel);

            return $default['enabled'] ?? true;
        }

        return $preference->enabled;
    }

    /**
     * Get the priority for a channel.
     */
    public static function getPriority(int $tenantId, ?string $subscriberId, string $channel): int
    {
        $preference = static::where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->where('channel', $channel)
            ->first();

        if (! $preference) {
            $defaults = self::getDefaults();
            $default = collect($defaults)->firstWhere('channel', $channel);

            return $default['priority'] ?? 100;
        }

        return $preference->priority;
    }

    /**
     * Check if current time is within quiet hours.
     */
    public static function isQuietHours(int $tenantId, ?string $subscriberId, string $channel): bool
    {
        $preference = static::where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->where('channel', $channel)
            ->first();

        if (! $preference || ! $preference->quiet_hours) {
            return false;
        }

        $quietHours = $preference->quiet_hours;
        $timezone = $quietHours['timezone'] ?? config('app.timezone', 'UTC');
        $now = now($timezone);
        $currentTime = $now->format('H:i');

        $start = $quietHours['start'] ?? '22:00';
        $end = $quietHours['end'] ?? '08:00';

        // Handle overnight quiet hours (e.g., 22:00 to 08:00)
        if ($start > $end) {
            return $currentTime >= $start || $currentTime <= $end;
        }

        return $currentTime >= $start && $currentTime <= $end;
    }

    /**
     * Check if conditions are met for sending.
     */
    public function checkConditions(array $context = []): bool
    {
        if (! $this->conditions) {
            return true;
        }

        foreach ($this->conditions as $key => $expected) {
            if (! isset($context[$key]) || $context[$key] !== $expected) {
                return false;
            }
        }

        return true;
    }
}
