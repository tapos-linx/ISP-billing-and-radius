<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 3: Notification Template Model
 *
 * Stores named, per-channel notification templates with JSON bodies and
 * placeholder variables for multi-channel delivery (SMS, WhatsApp, Email, Push).
 */
class NotificationTemplate extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'notification_templates';

    protected $fillable = [
        'tenant_id',
        'channel',
        'code',
        'subject',
        'body',
        'variables',
        'is_active',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'variables' => 'array',
        'is_active' => 'boolean',
    ];

    /**
     * Get the variables expected by this template.
     *
     * @return array<string, mixed>
     */
    public function getVariablesAttribute(?array $value): array
    {
        return $value ?? [];
    }

    /**
     * Scope to active templates.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope by channel.
     */
    public function scopeByChannel(Builder $query, string $channel): Builder
    {
        return $query->where('channel', $channel);
    }
}
