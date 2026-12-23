<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Models\NetworkSyncEvent;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

class NetworkSyncService
{
    /**
     * Sync network state from external devices (MikroTik, OLT, etc.).
     *
     * @param  array  $deviceData  Raw device data from external system
     * @param  string  $deviceType  Type of device (mikrotik, olt, etc.)
     * @return NetworkSyncEvent The sync event record
     */
    public function syncFromDevice(array $deviceData, string $deviceType): NetworkSyncEvent
    {
        $event = NetworkSyncEvent::create([
            'tenant_id' => $deviceData['tenant_id'] ?? null,
            'device_id' => $deviceData['device_id'] ?? null,
            'device_type' => $deviceType,
            'sync_type' => $deviceData['sync_type'] ?? 'state_sync',
            'raw_data' => json_encode($deviceData),
            'status' => 'processing',
            'processed' => false,
        ]);

        try {
            // Process based on device type
            switch ($deviceType) {
                case 'mikrotik':
                    $this->processMikrotikSync($event, $deviceData);
                    break;
                case 'olt':
                    $this->processOltSync($event, $deviceData);
                    break;
                default:
                    $this->processGenericSync($event, $deviceData);
                    break;
            }

            $event->status = 'completed';
            $event->processed = true;
            $event->save();

            return $event;
        } catch (\Throwable $e) {
            Log::error("Network sync failed for {$deviceType}", [
                'device_id' => $deviceData['device_id'] ?? 'unknown',
                'error' => $e->getMessage(),
            ]);

            $event->status = 'failed';
            $event->error_message = $e->getMessage();
            $event->processed = false;
            $event->save();

            throw $e;
        }
    }

    /**
     * Process MikroTik sync data.
     */
    protected function processMikrotikSync(NetworkSyncEvent $event, array $data): void
    {
        // Process MikroTik router state, sessions, etc.
        // This is a placeholder for actual implementation
        Log::info('Processing MikroTik sync', [
            'event_id' => $event->id,
            'data_keys' => array_keys($data),
        ]);
    }

    /**
     * Process OLT sync data.
     */
    protected function processOltSync(NetworkSyncEvent $event, array $data): void
    {
        // Process OLT ONT data, provisioning, etc.
        Log::info('Processing OLT sync', [
            'event_id' => $event->id,
            'data_keys' => array_keys($data),
        ]);
    }

    /**
     * Process generic sync data.
     */
    protected function processGenericSync(NetworkSyncEvent $event, array $data): void
    {
        Log::info('Processing generic network sync', [
            'event_id' => $event->id,
            'data_keys' => array_keys($data),
        ]);
    }

    /**
     * Retry a failed network sync event.
     */
    public function retrySync(NetworkSyncEvent $event): NetworkSyncEvent
    {
        if ($event->status === 'completed') {
            Log::warning("Cannot retry completed sync event {$event->id}");

            return $event;
        }

        $event->status = 'processing';
        $event->processed = false;
        $event->error_message = null;
        $event->save();

        return $event;
    }

    /**
     * Get sync events for a tenant.
     */
    public function getEventsByTenant(int $tenantId, ?string $status = null): Collection
    {
        $query = NetworkSyncEvent::where('tenant_id', $tenantId);

        if ($status) {
            $query->where('status', $status);
        }

        return $query->orderByDesc('created_at')->get();
    }

    /**
     * Get retryable sync events.
     */
    public function getRetryableEvents(): Collection
    {
        return NetworkSyncEvent::where('status', 'failed')
            ->whereNotNull('error_message')
            ->orderBy('created_at', 'asc')
            ->get();
    }

    /**
     * Get statistics for network sync.
     */
    public function getStatistics(): array
    {
        return [
            'total' => NetworkSyncEvent::count(),
            'completed' => NetworkSyncEvent::where('status', 'completed')->count(),
            'failed' => NetworkSyncEvent::where('status', 'failed')->count(),
            'processing' => NetworkSyncEvent::where('status', 'processing')->count(),
        ];
    }
}
