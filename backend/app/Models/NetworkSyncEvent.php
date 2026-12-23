<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NetworkSyncEvent extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'network_sync_events';

    protected $fillable = [
        'tenant_id',
        'device_id',
        'device_type',
        'sync_type',
        'raw_data',
        'status',
        'processed',
        'error_message',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'device_id' => 'string',
        'device_type' => 'string',
        'sync_type' => 'string',
        'raw_data' => 'array',
        'processed' => 'boolean',
        'error_message' => 'string',
    ];

    /**
     * Get the tenant associated with the sync event.
     */
    public function tenant(): ?BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * Scope to completed events.
     */
    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', 'completed');
    }

    /**
     * Scope to failed events.
     */
    public function scopeFailed(Builder $query): Builder
    {
        return $query->where('status', 'failed');
    }

    /**
     * Scope to processing events.
     */
    public function scopeProcessing(Builder $query): Builder
    {
        return $query->where('status', 'processing');
    }

    /**
     * Scope to events by device type.
     */
    public function scopeByDeviceType(Builder $query, string $deviceType): Builder
    {
        return $query->where('device_type', $deviceType);
    }

    /**
     * Scope to retryable events.
     */
    public function scopeRetryable(Builder $query): Builder
    {
        return $query->where('status', 'failed')
            ->whereNotNull('error_message');
    }
}
