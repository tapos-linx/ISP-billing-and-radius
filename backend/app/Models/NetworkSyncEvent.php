<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 4: Network Sync Event Model
 *
 * Tracks network synchronization events (OLT, ONU, NAS, CPE) with status,
 * retry counting, and conflict detection for sync history and retry.
 */
class NetworkSyncEvent extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'network_sync_events';

    protected $primaryKey = 'id';

    protected $fillable = [
        'tenant_id',
        'sync_id',
        'device_type',
        'device_id',
        'sync_type',
        'status',
        'attempts',
        'max_attempts',
        'payload',
        'result',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'payload' => 'array',
        'result' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    /**
     * Check if the sync event has reached max attempts.
     */
    public function isMaxAttemptsReached(): bool
    {
        return $this->attempts >= $this->max_attempts;
    }

    /**
     * Mark the event as syncing.
     */
    public function markAsSyncing(): static
    {
        $this->update([
            'status' => 'syncing',
            'started_at' => now(),
            'attempts' => $this->attempts + 1,
        ]);

        return $this;
    }

    /**
     * Mark the event as completed.
     */
    public function markAsCompleted(array $result = []): static
    {
        $this->update([
            'status' => 'completed',
            'completed_at' => now(),
            'result' => $result,
        ]);

        return $this;
    }

    /**
     * Mark the event as failed.
     */
    public function markAsFailed(string $errorMessage): static
    {
        $this->update([
            'status' => 'failed',
            'error_message' => $errorMessage,
            'attempts' => $this->attempts + 1,
        ]);

        return $this;
    }

    /**
     * Get the list of supported device types.
     *
     * @return array<int, string>
     */
    public static function deviceTypes(): array
    {
        return ['olt', 'onu', 'nas', 'cpe'];
    }

    /**
     * Get the list of supported sync types.
     *
     * @return array<int, string>
     */
    public static function syncTypes(): array
    {
        return ['provision', 'backup', 'config_push', 'firmware', 'discovery'];
    }
}
