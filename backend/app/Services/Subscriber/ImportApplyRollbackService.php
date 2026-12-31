<?php

declare(strict_types=1);

namespace App\Services\Subscriber;

use App\Models\ImportBatch;
use App\Services\Radius\RadiusSyncService;
use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * SPEC-06: Transactional import apply & idempotent rollback workflow.
 *
 * Reuses existing ImportBatch / RadiusSyncService with strict tenant isolation
 * (PostgresTenantGuc::set($tenantId)), atomic conflict rejection, reversible
 * per-item snapshots in `import_batch_items`, and fail-closed status checks.
 */
final class ImportApplyRollbackService
{
    /**
     * Sensitive radcheck attributes whose values MUST be encrypted at rest in snapshots.
     *
     * @var list<string>
     */
    private const SENSITIVE_RADCHECK_ATTRIBUTES = [
        'cleartext-password',
        'user-password',
        'nt-password',
        'crypt-password',
        'md5-password',
        'sha-password',
        'ssha-password',
    ];

    public function __construct(
        private readonly RadiusSyncService $radiusSyncService,
    ) {}

    /**
     * [15.1] Create a persisted, tenant-scoped preview/validated import batch that
     * apply() can consume end-to-end. NEVER stores plaintext passwords in preview_payload.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{
     *   tenant_id: int,
     *   batch_id: string,
     *   status: string,
     *   total_rows: int,
     *   to_create: int,
     *   to_update: int,
     *   duplicate_rows: int,
     *   has_conflicts: bool,
     *   rows: list<array<string, mixed>>
     * }
     */
    public function createPreviewBatch(int $tenantId, array $rows, string $fileName = 'mikrotik_preview.json'): array
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Import preview requires a valid positive tenant_id.');
        }

        if ($rows === []) {
            throw new InvalidArgumentException('Import preview requires at least one row.');
        }

        $safeFileName = mb_substr(trim($fileName) !== '' ? trim($fileName) : 'mikrotik_preview.json', 0, 255, 'UTF-8');
        $batchId = 'BATCH-'.strtoupper(Str::random(12));
        $now = Carbon::now();

        return DB::transaction(function () use ($tenantId, $rows, $safeFileName, $batchId, $now): array {
            PostgresTenantGuc::set($tenantId);

            // Prefix keys with 'u:' to prevent PHP int-key coercion on numeric usernames.
            $existingMap = [];
            foreach (
                DB::table('subscribers')
                    ->where('tenant_id', $tenantId)
                    ->get(['subscriber_id', 'username']) as $sub
            ) {
                $existingMap['u:'.(string) $sub->username] = (string) $sub->subscriber_id;
            }

            $seenKeys = [];
            $normalized = [];
            $duplicatePreview = [];
            $errors = [];
            $toCreate = 0;
            $toUpdate = 0;
            $duplicateRows = 0;
            $hasConflicts = false;

            foreach ($rows as $idx => $entry) {
                if (! is_array($entry)) {
                    $hasConflicts = true;
                    $errors[] = ['row' => $idx, 'message' => 'Row must be an object.'];

                    continue;
                }

                $username = trim((string) ($entry['username'] ?? $entry['name'] ?? ''));
                if ($username === '') {
                    $hasConflicts = true;
                    $errors[] = ['row' => $idx, 'message' => 'Username is required.'];

                    continue;
                }

                $mapKey = 'u:'.$username;
                $rowConflicts = [];
                if (isset($seenKeys[$mapKey])) {
                    $rowConflicts[] = 'duplicate_in_payload';
                    $duplicatePreview[] = ['row' => $idx, 'username' => $username, 'code' => 'duplicate_in_payload'];
                    $duplicateRows++;
                    $hasConflicts = true;
                } else {
                    $seenKeys[$mapKey] = true;
                }

                $existingSubId = $existingMap[$mapKey] ?? null;
                if ($existingSubId !== null) {
                    $actionPreview = 'update';
                    $toUpdate++;
                } else {
                    $actionPreview = 'create';
                    $toCreate++;
                }

                $passwordProvided = trim((string) ($entry['password'] ?? '')) !== '';

                // Strip plaintext passwords and secret-bearing fields before persisting preview_payload.
                $row = [
                    'username' => $username,
                    'password_provided' => $passwordProvided,
                    'bandwidth_profile' => (string) ($entry['bandwidth_profile'] ?? $entry['rate_limit'] ?? $entry['profile'] ?? '20M/20M'),
                    'status' => (string) ($entry['status'] ?? 'active'),
                    'vlan_id' => isset($entry['vlan_id']) ? (int) $entry['vlan_id'] : null,
                    'mac_address' => isset($entry['mac_address']) ? (string) $entry['mac_address'] : null,
                    'phone_number' => isset($entry['phone_number']) ? (string) $entry['phone_number'] : null,
                    'action_preview' => $actionPreview,
                    'existing_subscriber_id' => $existingSubId,
                ];
                if ($rowConflicts !== []) {
                    $row['conflicts'] = $rowConflicts;
                }

                $normalized[] = $row;
            }

            $status = $hasConflicts ? 'previewed' : 'validated';

            ImportBatch::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'batch_id' => $batchId,
                'file_name' => $safeFileName,
                'file_path' => 'subscriber-imports/'.$safeFileName,
                'status' => $status,
                'total_rows' => count($normalized),
                'processed_rows' => 0,
                'success_rows' => 0,
                'failed_rows' => count($errors),
                'duplicate_rows' => $duplicateRows,
                'errors' => $errors !== [] ? $errors : null,
                'duplicate_preview' => $duplicatePreview !== [] ? $duplicatePreview : null,
                'preview_payload' => $normalized,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return [
                'tenant_id' => $tenantId,
                'batch_id' => $batchId,
                'status' => $status,
                'total_rows' => count($normalized),
                'to_create' => $toCreate,
                'to_update' => $toUpdate,
                'duplicate_rows' => $duplicateRows,
                'has_conflicts' => $hasConflicts,
                'rows' => $normalized,
            ];
        });
    }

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
        /** @var list<array{subscriber_id: string, username: string, password: string, rate_limit: string, status: string, tenant_id: int, action: string}> $radiusTargets */
        $radiusTargets = [];
        $replayed = false;

        $result = DB::transaction(function () use ($tenantId, $batchId, $rowsOverride, $now, &$radiusTargets, &$replayed): array {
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
                $replayed = true;
                $existingItems = DB::table('import_batch_items')
                    ->where('tenant_id', $tenantId)
                    ->where('batch_id', $batchId)
                    ->get(['entity_id', 'username', 'action', 'applied_snapshot', 'radius_synced', 'rollback_status']);

                // [15.6] Re-queue any items whose post-commit RADIUS sync did not yet succeed.
                $passwordMap = $this->buildPasswordLookup($rowsOverride ?? (is_array($batch->preview_payload) ? $batch->preview_payload : []));
                foreach ($existingItems as $item) {
                    if (! (bool) $item->radius_synced && (string) $item->rollback_status === 'applied') {
                        /** @var array<string, mixed> $snap */
                        $snap = is_string($item->applied_snapshot) ? (json_decode($item->applied_snapshot, true) ?: []) : [];
                        $itemUser = (string) $item->username;
                        $radiusTargets[] = [
                            'subscriber_id' => (string) $item->entity_id,
                            'username' => $itemUser,
                            'password' => $passwordMap[$itemUser] ?? '',
                            'rate_limit' => (string) ($snap['bandwidth_profile'] ?? '20M/20M'),
                            'status' => (string) ($snap['status'] ?? 'active'),
                            'tenant_id' => $tenantId,
                            'action' => (string) $item->action,
                        ];
                    }
                }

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
                // [15.2] Serialize concurrent cross-batch lookup/insert for the same (tenant_id, username).
                // Advisory xact locks run on the coordinator and auto-release at transaction end.
                if (DB::connection()->getDriverName() === 'pgsql') {
                    $unpacked = unpack('l', pack('l', crc32("spec06_import:{$tenantId}:{$row['username']}")));
                    $lockKey = $unpacked !== false ? (int) $unpacked[1] : 0;
                    DB::statement('SELECT pg_advisory_xact_lock(?, ?)', [$tenantId, $lockKey]);
                }

                $existing = DB::table('subscribers')
                    ->where('tenant_id', $tenantId)
                    ->where('username', $row['username'])
                    ->first();

                $priorSnapshot = null;
                $itemId = (string) Str::uuid();
                $snapshotSchemaVersion = 1;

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

                    // [15.3] Capture full prior RADIUS state before mutating subscriber/RADIUS rows.
                    $this->captureRadiusSnapshot($tenantId, $itemId, $subId, $row['username'], $now);
                    $snapshotSchemaVersion = 2;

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

                // [15.4] Sync RADIUS for both passworded rows and passwordless status/bandwidth updates.
                // [15.6] Persist radius_synced = false inside the tx; flip true only after post-commit sync succeeds.
                if ($row['password'] !== '' || $action === 'updated') {
                    $radiusTargets[] = [
                        'subscriber_id' => $subId,
                        'username' => $row['username'],
                        'password' => $row['password'],
                        'rate_limit' => $row['bandwidth_profile'],
                        'status' => $row['status'],
                        'tenant_id' => $tenantId,
                        'action' => $action,
                    ];
                }

                // [15.5] Never store plaintext passwords or secrets in audit snapshots.
                $appliedSnapshot = [
                    'username' => $row['username'],
                    'password_provided' => $row['password'] !== '',
                    'bandwidth_profile' => $row['bandwidth_profile'],
                    'status' => $row['status'],
                    'vlan_id' => $row['vlan_id'],
                    'mac_address' => $row['mac_address'],
                    'phone_number' => $row['phone_number'],
                ];

                $appliedFingerprint = $this->computeStateFingerprint($tenantId, $subId);

                DB::table('import_batch_items')->insert([
                    'id' => $itemId,
                    'tenant_id' => $tenantId,
                    'batch_id' => $batchId,
                    'entity_type' => 'subscriber',
                    'entity_id' => $subId,
                    'username' => $row['username'],
                    'action' => $action,
                    'prior_snapshot' => $priorSnapshot !== null ? json_encode($priorSnapshot, JSON_THROW_ON_ERROR) : null,
                    'applied_snapshot' => json_encode($appliedSnapshot, JSON_THROW_ON_ERROR),
                    'applied_fingerprint' => $appliedFingerprint,
                    'snapshot_schema_version' => $snapshotSchemaVersion,
                    'radius_synced' => false,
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

        // [15.4 / 15.6] Sync RADIUS outside the main batch DB lock, flipping radius_synced = true
        // ONLY after each sync completes successfully so failures are retried on re-apply.
        foreach ($radiusTargets as $target) {
            if ($target['password'] !== '') {
                $this->radiusSyncService->syncSubscriber([
                    'subscriber_id' => $target['subscriber_id'],
                    'username' => $target['username'],
                    'password' => $target['password'],
                    'rate_limit' => $target['rate_limit'],
                    'status' => $target['status'],
                    'tenant_id' => $target['tenant_id'],
                ]);
            } else {
                $this->syncPasswordlessAttributes($target['tenant_id'], $target['subscriber_id'], $target['username'], $target['rate_limit'], $target['status']);
            }

            DB::transaction(function () use ($tenantId, $batchId, $target, $now): void {
                PostgresTenantGuc::set($tenantId);
                DB::table('import_batch_items')
                    ->where('tenant_id', $tenantId)
                    ->where('batch_id', $batchId)
                    ->where('username', $target['username'])
                    ->update([
                        'radius_synced' => true,
                        'applied_fingerprint' => $this->computeStateFingerprint($tenantId, $target['subscriber_id']),
                        'updated_at' => $now,
                    ]);
            });
        }

        unset($replayed);

        return $result;
    }

    /**
     * Idempotently roll back an applied import batch for a tenant.
     *
     * [15.7] When applied_fingerprint is present and $force === false, verifies the
     * current DB state still matches what apply() wrote. Any drifted item is marked
     * rollback_status = 'conflict' and left untouched (fail closed).
     *
     * @return array{
     *   tenant_id: int,
     *   batch_id: string,
     *   status: string,
     *   idempotent_replay: bool,
     *   deleted_created: int,
     *   restored_updated: int,
     *   conflicts: int,
     *   conflict_items: list<array{id: string, username: string, reason: string}>
     * }
     */
    public function rollback(int $tenantId, string $batchId, ?string $reason = null, bool $force = false): array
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

        $result = DB::transaction(function () use ($tenantId, $batchId, $reason, $force, $now, &$evictTargets): array {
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
                    'conflicts' => 0,
                    'conflict_items' => [],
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
                ->whereIn('rollback_status', ['applied', 'conflict'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            $deletedCreated = 0;
            $restoredUpdated = 0;
            $conflicts = 0;
            $conflictItems = [];

            foreach ($items as $item) {
                $subId = (string) $item->entity_id;
                $username = (string) $item->username;
                $storedFingerprint = isset($item->applied_fingerprint) && is_string($item->applied_fingerprint) && $item->applied_fingerprint !== ''
                    ? $item->applied_fingerprint
                    : null;

                // [15.7] Fail closed on post-apply drift unless explicitly overridden with $force = true.
                if ($storedFingerprint !== null && ! $force) {
                    $currentFingerprint = $this->computeStateFingerprint($tenantId, $subId);
                    if (! hash_equals($storedFingerprint, $currentFingerprint)) {
                        DB::table('import_batch_items')
                            ->where('tenant_id', $tenantId)
                            ->where('id', (string) $item->id)
                            ->update([
                                'rollback_status' => 'conflict',
                                'updated_at' => $now,
                            ]);

                        $conflicts++;
                        $conflictItems[] = [
                            'id' => (string) $item->id,
                            'username' => $username,
                            'reason' => 'Subscriber state changed after batch apply; pass force=true to override.',
                        ];

                        continue;
                    }
                }

                if ((string) $item->action === 'created') {
                    DB::table('radcheck')
                        ->where('tenant_id', $tenantId)
                        ->where(function ($q) use ($subId, $username): void {
                            $q->where('subscriber_id', $subId)
                                ->orWhere('username', $username);
                        })
                        ->delete();
                    DB::table('radreply')
                        ->where('tenant_id', $tenantId)
                        ->where(function ($q) use ($subId, $username): void {
                            $q->where('subscriber_id', $subId)
                                ->orWhere('username', $username);
                        })
                        ->delete();
                    if (Schema::hasColumn('radusergroup', 'tenant_id')) {
                        DB::table('radusergroup')
                            ->where('tenant_id', $tenantId)
                            ->where('username', $username)
                            ->delete();
                    }
                    DB::table('aaa_user_directory')
                        ->where('tenant_id', $tenantId)
                        ->where(function ($q) use ($subId, $username): void {
                            $q->where('subscriber_id', $subId)
                                ->orWhere('username', $username);
                        })
                        ->delete();
                    DB::table('subscribers')
                        ->where('tenant_id', $tenantId)
                        ->where('subscriber_id', $subId)
                        ->delete();

                    $evictTargets[] = [
                        'subscriber_id' => $subId,
                        'username' => $username,
                        'action' => (string) $item->action,
                    ];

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
                    }

                    $itemId = (string) $item->id;
                    $snapshotVersion = isset($item->snapshot_schema_version) ? (int) $item->snapshot_schema_version : 1;
                    $snapshotRows = DB::table('import_batch_item_radius_snapshots')
                        ->where('tenant_id', $tenantId)
                        ->where('item_id', $itemId)
                        ->orderBy('table_name')
                        ->orderBy('row_key')
                        ->get(['table_name', 'row_key', 'payload_json']);

                    $evictUsernames = [$username];

                    if ($snapshotVersion >= 2 || $snapshotRows->isNotEmpty()) {
                        // [15.3 PR B] Full v2 RADIUS state restore from encrypted snapshot rows.
                        $restoredUsernames = $this->restoreRadiusSnapshot(
                            $tenantId,
                            $itemId,
                            $subId,
                            $username,
                            array_values($snapshotRows->all()),
                            $now,
                        );
                        $evictUsernames = array_values(array_unique(array_merge($evictUsernames, $restoredUsernames)));
                    } elseif (is_array($prior) && isset($prior['framed_pool']) && is_string($prior['framed_pool'])) {
                        // Legacy v1 fallback when no v2 RADIUS snapshot rows were captured.
                        DB::table('radreply')
                            ->where('tenant_id', $tenantId)
                            ->where('subscriber_id', $subId)
                            ->where('attribute', 'Framed-Pool')
                            ->update(['value' => $prior['framed_pool']]);
                    }

                    foreach ($evictUsernames as $evictUser) {
                        $evictTargets[] = [
                            'subscriber_id' => $subId,
                            'username' => $evictUser,
                            'action' => (string) $item->action,
                        ];
                    }

                    $restoredUpdated++;
                }

                DB::table('import_batch_items')
                    ->where('tenant_id', $tenantId)
                    ->where('id', (string) $item->id)
                    ->update([
                        'rollback_status' => 'rolled_back',
                        'rolled_back_at' => $now,
                        'updated_at' => $now,
                    ]);
            }

            if ($conflicts > 0) {
                return [
                    'tenant_id' => $tenantId,
                    'batch_id' => $batchId,
                    'status' => 'conflict',
                    'idempotent_replay' => false,
                    'deleted_created' => $deletedCreated,
                    'restored_updated' => $restoredUpdated,
                    'conflicts' => $conflicts,
                    'conflict_items' => $conflictItems,
                ];
            }

            $batch->update([
                'status' => 'rolled_back',
                'rolled_back_at' => $now,
                'rollback_reason' => $reason !== null ? mb_substr(trim($reason), 0, 255, 'UTF-8') : null,
            ]);

            return [
                'tenant_id' => $tenantId,
                'batch_id' => $batchId,
                'status' => 'rolled_back',
                'idempotent_replay' => false,
                'deleted_created' => $deletedCreated,
                'restored_updated' => $restoredUpdated,
                'conflicts' => 0,
                'conflict_items' => [],
            ];
        });

        // Fail-closed Redis cache eviction outside DB lock.
        foreach ($evictTargets as $target) {
            $this->radiusSyncService->invalidateFastPathCache($tenantId, $target['username']);
        }

        return $result;
    }

    /**
     * [15.4] Enforce status & bandwidth changes in radreply/aaa_user_directory and evict
     * Redis auth cache WITHOUT overwriting or clearing the existing SSHA-Password row.
     */
    private function syncPasswordlessAttributes(
        int $tenantId,
        string $subscriberId,
        string $username,
        string $rateLimit,
        string $status,
    ): void {
        $pool = $status === 'active' ? 'pppoe_active_pool' : 'walled_garden_pool';

        DB::transaction(function () use ($tenantId, $subscriberId, $username, $rateLimit, $status, $pool): void {
            PostgresTenantGuc::set($tenantId);

            $updatedPool = DB::table('radreply')
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $subscriberId)
                ->where('username', $username)
                ->where('attribute', 'Framed-Pool')
                ->update(['op' => ':=', 'value' => $pool]);

            if ($updatedPool === 0) {
                DB::table('radreply')->insert([
                    'tenant_id' => $tenantId,
                    'subscriber_id' => $subscriberId,
                    'username' => $username,
                    'attribute' => 'Framed-Pool',
                    'op' => ':=',
                    'value' => $pool,
                ]);
            }

            $updatedRate = DB::table('radreply')
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $subscriberId)
                ->where('username', $username)
                ->where('attribute', 'Mikrotik-Rate-Limit')
                ->update(['op' => ':=', 'value' => $rateLimit]);

            if ($updatedRate === 0) {
                DB::table('radreply')->insert([
                    'tenant_id' => $tenantId,
                    'subscriber_id' => $subscriberId,
                    'username' => $username,
                    'attribute' => 'Mikrotik-Rate-Limit',
                    'op' => ':=',
                    'value' => $rateLimit,
                ]);
            }

            DB::table('aaa_user_directory')
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $subscriberId)
                ->where('username', $username)
                ->update(['status' => $status, 'updated_at' => Carbon::now()]);
        });

        $this->radiusSyncService->invalidateFastPathCache($tenantId, $username);
    }

    /**
     * [15.7] Compute a deterministic SHA-256 fingerprint over the exact subscriber
     * fields and Framed-Pool state managed by apply() / rollback().
     */
    public function computeStateFingerprint(int $tenantId, string $subscriberId): string
    {
        $sub = DB::table('subscribers')
            ->where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->first(['status', 'bandwidth_profile', 'vlan_id', 'mac_address', 'phone_number']);

        $framedPool = DB::table('radreply')
            ->where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->where('attribute', 'Framed-Pool')
            ->value('value');

        $canonical = [
            'exists' => $sub !== null,
            'status' => $sub !== null ? (string) $sub->status : null,
            'bandwidth_profile' => ($sub !== null && $sub->bandwidth_profile !== null) ? (string) $sub->bandwidth_profile : null,
            'vlan_id' => ($sub !== null && $sub->vlan_id !== null) ? (int) $sub->vlan_id : null,
            'mac_address' => ($sub !== null && $sub->mac_address !== null) ? (string) $sub->mac_address : null,
            'phone_number' => ($sub !== null && $sub->phone_number !== null) ? (string) $sub->phone_number : null,
            'framed_pool' => $framedPool !== null ? (string) $framedPool : null,
        ];

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    /**
     * [15.3] Capture full prior RADIUS state for an existing tenant-owned subscriber
     * across radcheck, radreply, radusergroup, and aaa_user_directory before mutation.
     * Sensitive radcheck password attributes are encrypted at rest via Crypt::encryptString().
     */
    private function captureRadiusSnapshot(
        int $tenantId,
        string $itemId,
        string $subscriberId,
        string $username,
        Carbon $now,
    ): void {
        $rows = [];

        $radcheckRows = DB::table('radcheck')
            ->where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->where('username', $username)
            ->get(['id', 'subscriber_id', 'username', 'attribute', 'op', 'value']);

        foreach ($radcheckRows as $rc) {
            $attribute = (string) $rc->attribute;
            $isSensitive = in_array(strtolower($attribute), self::SENSITIVE_RADCHECK_ATTRIBUTES, true);
            $value = (string) $rc->value;

            $payload = [
                'id' => (int) $rc->id,
                'subscriber_id' => (string) $rc->subscriber_id,
                'username' => (string) $rc->username,
                'attribute' => $attribute,
                'op' => (string) $rc->op,
                'value' => $isSensitive ? Crypt::encryptString($value) : $value,
                'encrypted' => $isSensitive,
            ];

            $rows[] = [
                'tenant_id' => $tenantId,
                'item_id' => $itemId,
                'table_name' => 'radcheck',
                'row_key' => (string) $rc->id,
                'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ];
        }

        $radreplyRows = DB::table('radreply')
            ->where('tenant_id', $tenantId)
            ->where('subscriber_id', $subscriberId)
            ->where('username', $username)
            ->get(['id', 'subscriber_id', 'username', 'attribute', 'op', 'value']);

        foreach ($radreplyRows as $rr) {
            $payload = [
                'id' => (int) $rr->id,
                'subscriber_id' => (string) $rr->subscriber_id,
                'username' => (string) $rr->username,
                'attribute' => (string) $rr->attribute,
                'op' => (string) $rr->op,
                'value' => (string) $rr->value,
            ];

            $rows[] = [
                'tenant_id' => $tenantId,
                'item_id' => $itemId,
                'table_name' => 'radreply',
                'row_key' => (string) $rr->id,
                'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ];
        }

        // radusergroup is a reference table without tenant_id; only read rows for this
        // already-verified tenant-owned subscriber username.
        $radusergroupRows = DB::table('radusergroup')
            ->where('username', $username)
            ->get(['id', 'username', 'groupname', 'priority']);

        foreach ($radusergroupRows as $rug) {
            $payload = [
                'id' => (int) $rug->id,
                'username' => (string) $rug->username,
                'groupname' => (string) $rug->groupname,
                'priority' => (int) $rug->priority,
            ];

            $rows[] = [
                'tenant_id' => $tenantId,
                'item_id' => $itemId,
                'table_name' => 'radusergroup',
                'row_key' => (string) $rug->id,
                'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ];
        }

        $directoryRows = DB::table('aaa_user_directory')
            ->where('tenant_id', $tenantId)
            ->where('username', $username)
            ->get(['username', 'tenant_id', 'subscriber_id', 'status']);

        foreach ($directoryRows as $aud) {
            $payload = [
                'username' => (string) $aud->username,
                'tenant_id' => (int) $aud->tenant_id,
                'subscriber_id' => (string) $aud->subscriber_id,
                'status' => (string) $aud->status,
            ];

            $rows[] = [
                'tenant_id' => $tenantId,
                'item_id' => $itemId,
                'table_name' => 'aaa_user_directory',
                'row_key' => (string) $aud->username,
                'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::table('import_batch_item_radius_snapshots')->upsert(
                $rows,
                ['tenant_id', 'item_id', 'table_name', 'row_key'],
                ['payload_json']
            );
        }
    }

    /**
     * [15.3 PR B] Restore full prior RADIUS state from import_batch_item_radius_snapshots.
     *
     * Validates and decrypts all snapshotted rows BEFORE deleting current rows so any
     * corrupted/undecryptable payload fails closed and rolls back the transaction cleanly
     * without leaking secret values.
     *
     * @param  list<\stdClass>  $snapshotRows
     * @return list<string>
     */
    private function restoreRadiusSnapshot(
        int $tenantId,
        string $itemId,
        string $subscriberId,
        string $appliedUsername,
        array $snapshotRows,
        Carbon $now,
    ): array {
        /** @var list<array<string, mixed>> $radcheckToInsert */
        $radcheckToInsert = [];
        /** @var list<array<string, mixed>> $radreplyToInsert */
        $radreplyToInsert = [];
        /** @var list<array<string, mixed>> $radusergroupToRestore */
        $radusergroupToRestore = [];
        /** @var list<array<string, mixed>> $directoryToInsert */
        $directoryToInsert = [];

        $targetUsernames = [$appliedUsername];

        foreach ($snapshotRows as $row) {
            $tableName = (string) $row->table_name;
            $rowKey = (string) $row->row_key;
            $rawJson = is_string($row->payload_json) ? $row->payload_json : json_encode($row->payload_json, JSON_THROW_ON_ERROR);

            try {
                $payload = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new RuntimeException(
                    "Invalid JSON payload in RADIUS snapshot for item '{$itemId}' table '{$tableName}' row_key '{$rowKey}'.",
                    0,
                    $e
                );
            }

            if (! is_array($payload)) {
                throw new RuntimeException(
                    "Malformed RADIUS snapshot payload for item '{$itemId}' table '{$tableName}' row_key '{$rowKey}'."
                );
            }

            if (isset($payload['username']) && is_string($payload['username']) && $payload['username'] !== '') {
                $targetUsernames[] = $payload['username'];
            }

            if ($tableName === 'radcheck') {
                $value = (string) ($payload['value'] ?? '');
                if (($payload['encrypted'] ?? false) === true) {
                    try {
                        $value = Crypt::decryptString($value);
                    } catch (DecryptException $e) {
                        throw new RuntimeException(
                            "Failed to decrypt snapshotted radcheck value for item '{$itemId}' row_key '{$rowKey}'.",
                            0,
                            $e
                        );
                    }
                }

                $insertRow = [
                    'tenant_id' => $tenantId,
                    'subscriber_id' => (string) ($payload['subscriber_id'] ?? $subscriberId),
                    'username' => (string) ($payload['username'] ?? $appliedUsername),
                    'attribute' => (string) ($payload['attribute'] ?? ''),
                    'op' => (string) ($payload['op'] ?? ':='),
                    'value' => $value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (isset($payload['id']) && is_numeric($payload['id'])) {
                    $insertRow['id'] = (int) $payload['id'];
                }
                $radcheckToInsert[] = $insertRow;
            } elseif ($tableName === 'radreply') {
                $insertRow = [
                    'tenant_id' => $tenantId,
                    'subscriber_id' => (string) ($payload['subscriber_id'] ?? $subscriberId),
                    'username' => (string) ($payload['username'] ?? $appliedUsername),
                    'attribute' => (string) ($payload['attribute'] ?? ''),
                    'op' => (string) ($payload['op'] ?? ':='),
                    'value' => (string) ($payload['value'] ?? ''),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (isset($payload['id']) && is_numeric($payload['id'])) {
                    $insertRow['id'] = (int) $payload['id'];
                }
                $radreplyToInsert[] = $insertRow;
            } elseif ($tableName === 'radusergroup') {
                $groupRow = [
                    'username' => (string) ($payload['username'] ?? $appliedUsername),
                    'groupname' => (string) ($payload['groupname'] ?? ''),
                    'priority' => (int) ($payload['priority'] ?? 1),
                ];
                if (isset($payload['id']) && is_numeric($payload['id'])) {
                    $groupRow['id'] = (int) $payload['id'];
                }
                $radusergroupToRestore[] = $groupRow;
            } elseif ($tableName === 'aaa_user_directory') {
                $directoryToInsert[] = [
                    'tenant_id' => $tenantId,
                    'username' => (string) ($payload['username'] ?? $appliedUsername),
                    'subscriber_id' => (string) ($payload['subscriber_id'] ?? $subscriberId),
                    'status' => (string) ($payload['status'] ?? 'active'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        $targetUsernames = array_values(array_unique($targetUsernames));

        // Delete current tenant-scoped RADIUS rows for both applied and prior usernames.
        DB::table('radcheck')
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($subscriberId, $targetUsernames): void {
                $q->where('subscriber_id', $subscriberId)
                    ->orWhereIn('username', $targetUsernames);
            })
            ->delete();

        if ($radcheckToInsert !== []) {
            DB::table('radcheck')->insert($radcheckToInsert);
        }

        DB::table('radreply')
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($subscriberId, $targetUsernames): void {
                $q->where('subscriber_id', $subscriberId)
                    ->orWhereIn('username', $targetUsernames);
            })
            ->delete();

        if ($radreplyToInsert !== []) {
            DB::table('radreply')->insert($radreplyToInsert);
        }

        // radusergroup is a reference table without tenant_id in the current schema:
        // restore snapshotted rows by id (updateOrInsert) so another tenant sharing an
        // identical username is never mutated. When tenant_id exists, scope deletes strictly.
        if (Schema::hasColumn('radusergroup', 'tenant_id')) {
            DB::table('radusergroup')
                ->where('tenant_id', $tenantId)
                ->whereIn('username', $targetUsernames)
                ->delete();
            if ($radusergroupToRestore !== []) {
                foreach ($radusergroupToRestore as &$groupRow) {
                    $groupRow['tenant_id'] = $tenantId;
                }
                unset($groupRow);
                DB::table('radusergroup')->insert($radusergroupToRestore);
            }
        } elseif ($radusergroupToRestore !== []) {
            foreach ($radusergroupToRestore as $groupRow) {
                if (isset($groupRow['id'])) {
                    DB::table('radusergroup')->updateOrInsert(
                        ['id' => (int) $groupRow['id']],
                        [
                            'username' => $groupRow['username'],
                            'groupname' => $groupRow['groupname'],
                            'priority' => $groupRow['priority'],
                        ]
                    );
                } else {
                    DB::table('radusergroup')->insert($groupRow);
                }
            }
        }

        DB::table('aaa_user_directory')
            ->where('tenant_id', $tenantId)
            ->where(function ($q) use ($subscriberId, $targetUsernames): void {
                $q->where('subscriber_id', $subscriberId)
                    ->orWhereIn('username', $targetUsernames);
            })
            ->delete();

        if ($directoryToInsert !== []) {
            DB::table('aaa_user_directory')->insert($directoryToInsert);
        }

        return $targetUsernames;
    }

    /**
     * @param  array<mixed>  $rows
     * @return array<string, string>
     */
    private function buildPasswordLookup(array $rows): array
    {
        $map = [];
        foreach ($rows as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $username = trim((string) ($entry['username'] ?? $entry['name'] ?? ''));
            if ($username !== '') {
                $map[$username] = (string) ($entry['password'] ?? '');
            }
        }

        return $map;
    }
}
