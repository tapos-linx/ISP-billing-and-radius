<?php

declare(strict_types=1);

namespace App\Services\FieldOps;

use App\Models\FieldTechnician;
use App\Models\InventoryItem;
use App\Models\MobileSyncEvent;
use App\Models\Onu;
use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * P2-8: Advanced Field Ops Mobile App Offline Synchronization & Asset QR Scanning Service
 */
class MobileFieldOpsService
{
    /**
     * Decode and verify optical/CPE hardware asset QR code tag.
     *
     * Checks warehouse inventory first, then deployed ONUs strictly within the
     * authenticated tenant. Rejects cross-tenant or unknown technicians fail-closed.
     *
     * @return array<string, mixed>
     */
    public function scanAssetQr(int $tenantId, string $qrToken, string $technicianId): array
    {
        $technician = $this->assertTechnicianBelongsToTenant($tenantId, $technicianId);

        // QR Code formats: "ASSET:ONU:{serial}" or raw serial number
        $rawSerial = str_starts_with($qrToken, 'ASSET:ONU:')
            ? substr($qrToken, 10)
            : $qrToken;
        $serial = trim($rawSerial);

        if ($serial === '') {
            return [
                'verified' => false,
                'qr_token' => $qrToken,
                'serial_number' => '',
                'status' => 'invalid_token',
                'message' => 'Scanned QR token does not contain a valid asset serial number.',
            ];
        }

        return DB::transaction(function () use ($tenantId, $qrToken, $serial, $technician): array {
            $this->setTenantContext($tenantId);

            /** @var InventoryItem|null $item */
            $item = InventoryItem::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('serial_number', $serial)
                ->first();

            if ($item !== null) {
                return [
                    'verified' => true,
                    'asset_source' => 'inventory_item',
                    'item_id' => $item->item_id,
                    'serial_number' => $item->serial_number,
                    'model' => $item->model,
                    'item_type' => $item->item_type,
                    'status' => $item->status,
                    'warehouse_id' => $item->warehouse_id,
                    'subscriber_id' => $item->subscriber_id,
                    'scanned_by_technician_id' => (string) $technician->technician_id,
                ];
            }

            /** @var Onu|null $onu */
            $onu = Onu::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('serial_number', $serial)
                ->first();

            if ($onu !== null) {
                return [
                    'verified' => true,
                    'asset_source' => 'onu',
                    'onu_id' => $onu->onu_id,
                    'olt_id' => $onu->olt_id,
                    'serial_number' => $onu->serial_number,
                    'item_type' => 'onu',
                    'status' => $onu->status,
                    'subscriber_id' => $onu->subscriber_id,
                    'rx_power_dbm' => $onu->rx_power_dbm,
                    'scanned_by_technician_id' => (string) $technician->technician_id,
                ];
            }

            return [
                'verified' => false,
                'qr_token' => $qrToken,
                'serial_number' => $serial,
                'status' => 'not_found',
                'message' => 'Scanned hardware asset not recognized in warehouse inventory or deployed ONUs.',
            ];
        });
    }

    /**
     * Ingest batch of offline events queued during loss of field cellular signal.
     *
     * Idempotent per tenant/technician/device: events are keyed by client-supplied
     * `event_id` (UUID), `client_event_id` / `idempotency_key`, or a deterministic
     * SHA-256 fingerprint of the canonical event payload. Cross-tenant event or
     * technician collisions fail closed with HTTP 403.
     *
     * @param  array<int, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    public function syncOfflineEvents(int $tenantId, string $technicianId, string $deviceUuid, array $events): array
    {
        $technician = $this->assertTechnicianBelongsToTenant($tenantId, $technicianId);
        $resolvedTechId = (string) $technician->technician_id;

        return DB::transaction(function () use ($tenantId, $resolvedTechId, $deviceUuid, $events): array {
            $this->setTenantContext($tenantId);

            $syncedCount = 0;
            $duplicateCount = 0;
            $eventIds = [];

            foreach ($events as $event) {
                $eventType = (string) ($event['event_type'] ?? 'generic_action');
                /** @var array<string, mixed> $eventData */
                $eventData = is_array($event['event_data'] ?? null) ? $event['event_data'] : [];
                $eventId = $this->resolveIdempotentEventId($tenantId, $resolvedTechId, $deviceUuid, $eventType, $eventData, $event);

                /** @var MobileSyncEvent|null $existing */
                $existing = MobileSyncEvent::withoutGlobalScopes()
                    ->where('event_id', $eventId)
                    ->first();

                if ($existing !== null) {
                    if ((int) $existing->tenant_id !== $tenantId || (string) $existing->technician_id !== $resolvedTechId) {
                        throw new HttpException(403, 'Offline sync event conflicts with another tenant or technician.');
                    }

                    $duplicateCount++;
                    $eventIds[] = $eventId;

                    continue;
                }

                try {
                    MobileSyncEvent::create([
                        'event_id' => $eventId,
                        'tenant_id' => $tenantId,
                        'technician_id' => $resolvedTechId,
                        'device_uuid' => $deviceUuid,
                        'event_type' => $eventType,
                        'event_data' => $eventData,
                        'synced_at' => Carbon::now(),
                    ]);
                } catch (QueryException $e) {
                    // Under fail-closed RLS, a colliding explicit event_id owned by
                    // another tenant is invisible to the pre-check SELECT and fails on
                    // the primary-key constraint instead. Map it to 403 fail-closed.
                    if ((string) $e->getCode() === '23505') {
                        throw new HttpException(403, 'Offline sync event conflicts with another tenant or technician.', $e);
                    }

                    throw $e;
                }

                $syncedCount++;
                $eventIds[] = $eventId;
            }

            return [
                'status' => 'success',
                'synced_count' => $syncedCount,
                'duplicate_count' => $duplicateCount,
                'technician_id' => $resolvedTechId,
                'device_uuid' => $deviceUuid,
                'event_ids' => $eventIds,
            ];
        });
    }

    private function assertTechnicianBelongsToTenant(int $tenantId, string $technicianId): FieldTechnician
    {
        if ($tenantId <= 0) {
            throw new HttpException(403, 'Valid tenant context is required.');
        }

        /** @var FieldTechnician|null $technician */
        $technician = FieldTechnician::withoutGlobalScopes()
            ->where('technician_id', $technicianId)
            ->where('tenant_id', $tenantId)
            ->first();

        if ($technician === null) {
            throw new HttpException(403, 'Technician does not belong to the authenticated tenant.');
        }

        return $technician;
    }

    private function setTenantContext(int $tenantId): void
    {
        PostgresTenantGuc::set($tenantId);
    }

    /**
     * @param  array<string, mixed>  $eventData
     * @param  array<string, mixed>  $event
     */
    private function resolveIdempotentEventId(
        int $tenantId,
        string $technicianId,
        string $deviceUuid,
        string $eventType,
        array $eventData,
        array $event,
    ): string {
        if (isset($event['event_id']) && is_string($event['event_id']) && $event['event_id'] !== '') {
            return strtolower($event['event_id']);
        }

        $clientKey = $event['client_event_id'] ?? $event['idempotency_key'] ?? null;
        if (is_string($clientKey) && trim($clientKey) !== '') {
            return $this->deterministicUuid("{$tenantId}|{$technicianId}|{$deviceUuid}|key:".trim($clientKey));
        }

        $canonicalData = json_encode($this->canonicalizeForHash($eventData), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->deterministicUuid("{$tenantId}|{$technicianId}|{$deviceUuid}|{$eventType}|{$canonicalData}");
    }

    private function deterministicUuid(string $seed): string
    {
        $hex = substr(hash('sha256', $seed), 0, 32);
        $variant = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return sprintf(
            '%s-%s-5%s-%s%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 13, 3),
            $variant,
            substr($hex, 17, 3),
            substr($hex, 20, 12),
        );
    }

    private function canonicalizeForHash(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $k => $v) {
            $value[$k] = $this->canonicalizeForHash($v);
        }

        return $value;
    }
}
