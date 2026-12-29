<?php

declare(strict_types=1);

namespace App\Services\Subscriber;

use App\Models\ImportBatch;
use App\Services\Radius\RadiusSyncService;
use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * SPEC-06: Transactional import apply & idempotent rollback workflow.
 *
 * Reuses existing ImportBatch / RadiusSyncService with strict tenant isolation
 * (PostgresTenantGuc::set($tenantId)), atomic conflict rejection, reversible
 * per-item snapshots in `import_batch_items`, and fail-closed status checks.
 */
final class ImportApplyRollbackService
{
    public function __construct(
        private readonly RadiusSyncService $radiusSyncService,
    ) {}

    /**
     * Atomically apply a previewed/validated import batch for a tenant.
     *
     * @param  list<array<string, mixed>>|null  $rowsOverride
     * @return array{
     *   tenant_id: int,
     *   batch_id: string,
     *   status: string,
     *   idempotent_replay: bool,
     *   created: int,
     *   updated: int,
     *   total_items: int
     * }
     */
    public function apply(int $tenantId, string $batchId, ?array $rowsOverride = null): array
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Import apply requires a valid positive tenant_id.');
        }

        $batchId = trim($batchId);
        if ($batchId === '') {
            throw new InvalidArgumentException('Import apply requires a non-empty batch_id.');
        }

        $now = Carbon::now();
        /** @var list<array{subscriber_id: string, username: string, password: string, rate_limit: string, status: string, tenant_id: int}> $radiusTargets */
        $radiusTargets = [];

        $result = DB::transaction(function () use ($tenantId, $batchId, $rowsOverride, $now, &$radiusTargets): array {
            PostgresTenantGuc::set($tenantId);

            /** @var ImportBatch|null $batch */
            $batch = ImportBatch::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('batch_id', $batchId)
                ->lockForUpdate()
                ->first();

            if ($batch === null) {
                throw new ModelNotFoundException("Import batch '{$batchId}' not found for tenant {$tenantId}.");
            }

            if ($batch->status === 'applied') {
                $existingItems = DB::table('import_batch_items')
                    ->where('tenant_id', $tenantId)
                    ->where('batch_id', $batchId)
                    ->get(['action']);

                return [
                    'tenant_id' => $tenantId,
                    'batch_id' => $batchId,
                    'status' => 'applied',
                    'idempotent_replay' => true,
                    'created' => $existingItems->where('action', 'created')->count(),
                    'updated' => $existingItems->where('action', 'updated')->count(),
                    'total_items' => $existingItems->count(),
                ];
            }

            if (! in_array($batch->status, ['previewed', 'validated'], true)) {
                throw new InvalidArgumentException(
                    "Import batch '{$batchId}' cannot be applied from status '{$batch->status}'."
                );
            }

            /** @var mixed $rawPayload */
            $rawPayload = $rowsOverride ?? $batch->preview_payload;
            if (! is_array($rawPayload) || $rawPayload === []) {
                throw new InvalidArgumentException("Import batch '{$batchId}' has no validated preview rows to apply.");
            }

            // Fail closed before mutating any row if any entry carries preview conflicts.
            $seenUsernames = [];
            $normalizedRows = [];
            foreach ($rawPayload as $idx => $entry) {
                if (! is_array($entry)) {
                    throw new InvalidArgumentException("Row {$idx} in batch '{$batchId}' is not a valid object.");
                }

                $conflicts = $entry['conflicts'] ?? [];
                if (is_array($conflicts) && $conflicts !== []) {
                    throw new InvalidArgumentException(
                        "Import batch '{$batchId}' has unresolved conflict at row {$idx}: ".implode(', ', array_map('strval', $conflicts))
                    );
                }

                $username = trim((string) ($entry['username'] ?? $entry['name'] ?? ''));
                if ($username === '') {
                    throw new InvalidArgumentException("Import batch '{$batchId}' has an empty username at row {$idx}.");
                }

                if (isset($seenUsernames[$username])) {
                    throw new InvalidArgumentException(
                        "Import batch '{$batchId}' contains duplicate username '{$username}'."
                    );
                }
                $seenUsernames[$username] = true;

                $normalizedRows[] = [
                    'username' => $username,
                    'password' => (string) ($entry['password'] ?? ''),
                    'bandwidth_profile' => (string) ($entry['bandwidth_profile'] ?? $entry['rate_limit'] ?? $entry['profile'] ?? '20M/20M'),
                    'status' => (string) ($entry['status'] ?? 'active'),
                    'vlan_id' => isset($entry['vlan_id']) ? (int) $entry['vlan_id'] : null,
                    'mac_address' => isset($entry['mac_address']) ? (string) $entry['mac_address'] : null,
                    'phone_number' => isset($entry['phone_number']) ? (string) $entry['phone_number'] : null,
                ];
            }

            $created = 0;
            $updated = 0;

            foreach ($normalizedRows as $row) {
                // subscribers is distributed by subscriber_id on Citus, so FOR UPDATE
                // cannot filter solely on (tenant_id, username); the enclosing batch row
                // is already locked via lockForUpdate().
                $existing = DB::table('subscribers')
                    ->where('tenant_id', $tenantId)
                    ->where('username', $row['username'])
                    ->first();

                $priorSnapshot = null;
                $radiusSynced = false;

                if ($existing !== null) {
                    $subId = (string) $existing->subscriber_id;
                    $priorRadreply = DB::table('radreply')
                        ->where('tenant_id', $tenantId)
                        ->where('subscriber_id', $subId)
                        ->where('attribute', 'Framed-Pool')
                        ->value('value');

                    $priorSnapshot = [
                        'status' => (string) $existing->status,
                        'bandwidth_profile' => $existing->bandwidth_profile !== null ? (string) $existing->bandwidth_profile : null,
                        'vlan_id' => $existing->vlan_id !== null ? (int) $existing->vlan_id : null,
                        'mac_address' => $existing->mac_address !== null ? (string) $existing->mac_address : null,
                        'phone_number' => $existing->phone_number !== null ? (string) $existing->phone_number : null,
                        'framed_pool' => $priorRadreply !== null ? (string) $priorRadreply : null,
                    ];

                    $updateData = [
                        'bandwidth_profile' => $row['bandwidth_profile'],
                        'status' => $row['status'],
                    ];
                    if ($row['vlan_id'] !== null) {
                        $updateData['vlan_id'] = $row['vlan_id'];
                    }
                    if ($row['mac_address'] !== null) {
                        $updateData['mac_address'] = $row['mac_address'];
                    }
                    if ($row['phone_number'] !== null) {
                        $updateData['phone_number'] = $row['phone_number'];
                    }

                    DB::table('subscribers')
                        ->where('tenant_id', $tenantId)
                        ->where('subscriber_id', $subId)
                        ->update($updateData);

                    $action = 'updated';
                    $updated++;
                } else {
                    $subId = (string) Str::uuid();
                    DB::table('subscribers')->insert([
                        'subscriber_id' => $subId,
                        'tenant_id' => $tenantId,
                        'username' => $row['username'],
                        'bandwidth_profile' => $row['bandwidth_profile'],
                        'status' => $row['status'],
                        'vlan_id' => $row['vlan_id'],
                        'mac_address' => $row['mac_address'],
                        'phone_number' => $row['phone_number'],
                        'created_at' => $now,
                    ]);

                    $action = 'created';
                    $created++;
                }

                if ($row['password'] !== '') {
                    $radiusTargets[] = [
                        'subscriber_id' => $subId,
                        'username' => $row['username'],
                        'password' => $row['password'],
                        'rate_limit' => $row['bandwidth_profile'],
                        'status' => $row['status'],
                        'tenant_id' => $tenantId,
                    ];
                    $radiusSynced = true;
                }

                DB::table('import_batch_items')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'batch_id' => $batchId,
                    'entity_type' => 'subscriber',
                    'entity_id' => $subId,
                    'username' => $row['username'],
                    'action' => $action,
                    'prior_snapshot' => $priorSnapshot !== null ? json_encode($priorSnapshot, JSON_THROW_ON_ERROR) : null,
                    'applied_snapshot' => json_encode($row, JSON_THROW_ON_ERROR),
                    'radius_synced' => $radiusSynced,
                    'rollback_status' => 'applied',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $batch->update([
                'status' => 'applied',
                'total_rows' => count($normalizedRows),
                'processed_rows' => count($normalizedRows),
                'success_rows' => count($normalizedRows),
                'failed_rows' => 0,
                'applied_at' => $now,
            ]);

            return [
                'tenant_id' => $tenantId,
                'batch_id' => $batchId,
                'status' => 'applied',
                'idempotent_replay' => false,
                'created' => $created,
                'updated' => $updated,
                'total_items' => count($normalizedRows),
            ];
        });

        // Sync RADIUS outside the main batch DB lock so Redis/cache writes never hold row locks.
        foreach ($radiusTargets as $target) {
            $this->radiusSyncService->syncSubscriber($target);
        }

        return $result;
    }

    /**
     * Idempotently roll back an applied import batch for a tenant.
     *
     * @return array{
     *   tenant_id: int,
     *   batch_id: string,
     *   status: string,
     *   idempotent_replay: bool,
     *   deleted_created: int,
     *   restored_updated: int
     * }
     */
    public function rollback(int $tenantId, string $batchId, ?string $reason = null): array
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Import rollback requires a valid positive tenant_id.');
        }

        $batchId = trim($batchId);
        if ($batchId === '') {
            throw new InvalidArgumentException('Import rollback requires a non-empty batch_id.');
        }

        $now = Carbon::now();
        /** @var list<array{subscriber_id: string, username: string, action: string}> $evictTargets */
        $evictTargets = [];

        $result = DB::transaction(function () use ($tenantId, $batchId, $reason, $now, &$evictTargets): array {
            PostgresTenantGuc::set($tenantId);

            /** @var ImportBatch|null $batch */
            $batch = ImportBatch::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('batch_id', $batchId)
                ->lockForUpdate()
                ->first();

            if ($batch === null) {
                throw new ModelNotFoundException("Import batch '{$batchId}' not found for tenant {$tenantId}.");
            }

            if ($batch->status === 'rolled_back') {
                $existingItems = DB::table('import_batch_items')
                    ->where('tenant_id', $tenantId)
                    ->where('batch_id', $batchId)
                    ->get(['action']);

                return [
                    'tenant_id' => $tenantId,
                    'batch_id' => $batchId,
                    'status' => 'rolled_back',
                    'idempotent_replay' => true,
                    'deleted_created' => $existingItems->where('action', 'created')->count(),
                    'restored_updated' => $existingItems->where('action', 'updated')->count(),
                ];
            }

            if ($batch->status !== 'applied') {
                throw new InvalidArgumentException(
                    "Import batch '{$batchId}' cannot be rolled back from status '{$batch->status}'."
                );
            }

            $items = DB::table('import_batch_items')
                ->where('tenant_id', $tenantId)
                ->where('batch_id', $batchId)
                ->where('rollback_status', 'applied')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            $deletedCreated = 0;
            $restoredUpdated = 0;

            foreach ($items as $item) {
                $subId = (string) $item->entity_id;
                $username = (string) $item->username;

                if ((string) $item->action === 'created') {
                    DB::table('radcheck')
                        ->where('tenant_id', $tenantId)
                        ->where('subscriber_id', $subId)
                        ->delete();
                    DB::table('radreply')
                        ->where('tenant_id', $tenantId)
                        ->where('subscriber_id', $subId)
                        ->delete();
                    DB::table('aaa_user_directory')
                        ->where('tenant_id', $tenantId)
                        ->where('subscriber_id', $subId)
                        ->delete();
                    DB::table('subscribers')
                        ->where('tenant_id', $tenantId)
                        ->where('subscriber_id', $subId)
                        ->delete();

                    $deletedCreated++;
                } else {
                    /** @var array<string, mixed>|null $prior */
                    $prior = $item->prior_snapshot !== null
                        ? json_decode((string) $item->prior_snapshot, true)
                        : null;

                    if (is_array($prior)) {
                        $restore = [];
                        foreach (['status', 'bandwidth_profile', 'vlan_id', 'mac_address', 'phone_number'] as $field) {
                            if (array_key_exists($field, $prior)) {
                                $restore[$field] = $prior[$field];
                            }
                        }
                        if ($restore !== []) {
                            DB::table('subscribers')
                                ->where('tenant_id', $tenantId)
                                ->where('subscriber_id', $subId)
                                ->update($restore);
                        }

                        if (isset($prior['framed_pool']) && is_string($prior['framed_pool'])) {
                            DB::table('radreply')
                                ->where('tenant_id', $tenantId)
                                ->where('subscriber_id', $subId)
                                ->where('attribute', 'Framed-Pool')
                                ->update(['value' => $prior['framed_pool']]);
                        }
                    }

                    $restoredUpdated++;
                }

                $evictTargets[] = [
                    'subscriber_id' => $subId,
                    'username' => $username,
                    'action' => (string) $item->action,
                ];

                DB::table('import_batch_items')
                    ->where('tenant_id', $tenantId)
                    ->where('id', (string) $item->id)
                    ->update([
                        'rollback_status' => 'rolled_back',
                        'rolled_back_at' => $now,
                        'updated_at' => $now,
                    ]);
            }

            $batch->update([
                'status' => 'rolled_back',
                'rolled_back_at' => $now,
                'rollback_reason' => $reason !== null ? substr(trim($reason), 0, 255) : null,
            ]);

            return [
                'tenant_id' => $tenantId,
                'batch_id' => $batchId,
                'status' => 'rolled_back',
                'idempotent_replay' => false,
                'deleted_created' => $deletedCreated,
                'restored_updated' => $restoredUpdated,
            ];
        });

        // Fail-closed Redis cache eviction outside DB lock.
        foreach ($evictTargets as $target) {
            $this->radiusSyncService->invalidateFastPathCache($tenantId, $target['username']);
        }

        return $result;
    }
}
