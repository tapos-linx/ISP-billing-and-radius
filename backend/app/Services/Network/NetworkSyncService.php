<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Models\NetworkSyncEvent;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\Log;

/**
 * Phase 4: Network Sync Service
 *
 * Logs network synchronization events (OLT, ONU, NAS, CPE), tracks sync
 * status (pending, syncing, completed, failed), supports automatic retry
 * with configurable backoff, and provides conflict detection for sync history.
 */
class NetworkSyncService
{
    /**
     * Create a new network sync event record.
     *
     * @param  array<string, mixed>  $payload  The sync payload
     * @return NetworkSyncEvent
     */
    public function createSyncEvent(
        string $deviceType,
        string $deviceId,
        string $syncType,
        array $payload = [],
        ?string $syncId = null
    ): NetworkSyncEvent {
        $tenantId = app(TenantContext::class)->getTenantId() ?? 1;

        return NetworkSyncEvent::create([
            'tenant_id' => $tenantId,
            'sync_id' => $syncId ?? 'sync_'.strtoupper(\Str::random(10)),
            'device_type' => $deviceType,
            'device_id' => $deviceId,
            'sync_type' => $syncType,
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => 3,
            'payload' => $payload,
        ]);
    }

    /**
     * Begin processing a sync event (marks as syncing, increments attempts).
     */
    public function beginSync(NetworkSyncEvent $event): NetworkSyncEvent
    {
        return $event->markAsSyncing();
    }

    /**
     * Mark a sync event as completed with an optional result.
     */
    public function completeSync(NetworkSyncEvent $event, array $result = []): NetworkSyncEvent
    {
        Log::info('Network sync completed', [
            'sync_id' => $event->sync_id,
            'device_type' => $event->device_type,
            'device_id' => $event->device_id,
        ]);

        return $event->markAsCompleted($result);
    }

    /**
     * Mark a sync event as failed and schedule retry if attempts remain.
     */
    public function failSync(NetworkSyncEvent $event, string $errorMessage): NetworkSyncEvent
    {
        $event->markAsFailed($errorMessage);

        if ($event->isMaxAttemptsReached()) {
            Log::error('Network sync max attempts reached', [
                'sync_id' => $event->sync_id,
                'attempts' => $event->attempts,
            ]);
        } else {
            Log::warning('Network sync failed, retry scheduled', [
                'sync_id' => $event->sync_id,
                'attempts' => $event->attempts,
                'max_attempts' => $event->max_attempts,
                'error' => $errorMessage,
            ]);
        }

        return $event->fresh();
    }

    /**
     * Get pending and failed sync events eligible for retry.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, NetworkSyncEvent>
     */
    public function getRetryableEvents()
    {
        $maxAttempts = config('network.sync.max_attempts', 3);

        return NetworkSyncEvent::whereIn('status', ['pending', 'failed'])
            ->where('attempts', '<', $maxAttempts)
            ->orderBy('attempts', 'asc')
            ->orderBy('created_at', 'asc')
            ->get();
    }

    /**
     * Get sync history for a device, ordered newest first.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, NetworkSyncEvent>
     */
    public function getDeviceHistory(string $deviceType, string $deviceId, int $limit = 50)
    {
        $tenantId = app(TenantContext::class)->getTenantId() ?? 1;

        return NetworkSyncEvent::where('tenant_id', $tenantId)
            ->where('device_type', $deviceType)
            ->where('device_id', $deviceId)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Get sync statistics for a time period.
     *
     * @return array{total: int, pending: int, syncing: int, completed: int, failed: int}
     */
    public function getStatistics(?\Illuminate\Support\Carbon $from = null, ?\Illuminate\Support\Carbon $to = null): array
    {
        $tenantId = app(TenantContext::class)->getTenantId() ?? 1;

        $query = NetworkSyncEvent::where('tenant_id', $tenantId);

        if ($from) {
            $query->where('created_at', '>=', $from);
        }
        if ($to) {
            $query->where('created_at', '<=', $to);
        }

        return [
            'total' => $query->count(),
            'pending' => (clone $query)->where('status', 'pending')->count(),
            'syncing' => (clone $query)->where('status', 'syncing')->count(),
            'completed' => (clone $query)->where('status', 'completed')->count(),
            'failed' => (clone $query)->where('status', 'failed')->count(),
        ];
    }

    /**
     * Detect potential sync conflicts for a device (multiple pending events).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, NetworkSyncEvent>
     */
    public function detectConflicts(string $deviceType, string $deviceId)
    {
        $tenantId = app(TenantContext::class)->getTenantId() ?? 1;

        return NetworkSyncEvent::where('tenant_id', $tenantId)
            ->where('device_type', $deviceType)
            ->where('device_id', $deviceId)
            ->whereIn('status', ['pending', 'syncing'])
            ->orderByDesc('created_at')
            ->get();
    }
}
