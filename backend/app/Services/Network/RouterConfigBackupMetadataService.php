<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * SPEC-03: Tenant-scoped router configuration backup metadata recorder.
 * Stores checksum/size/storage path only — never raw secrets or router dumps.
 */
final class RouterConfigBackupMetadataService
{
    /**
     * @return array{
     *   id: string,
     *   tenant_id: int,
     *   nas_id: int,
     *   checksum_sha256: string,
     *   byte_size: int,
     *   storage_path: string,
     *   captured_at: string,
     *   idempotent_replay: bool
     * }
     */
    public function record(
        int $tenantId,
        int $nasId,
        string $checksumSha256,
        int $byteSize,
        string $storagePath,
        ?string $idempotencyKey = null,
        ?Carbon $capturedAt = null,
    ): array {
        if ($tenantId <= 0 || $nasId <= 0) {
            throw new InvalidArgumentException('Backup metadata requires valid positive tenant_id and nas_id.');
        }

        $checksum = strtolower(trim($checksumSha256));
        if (preg_match('/^[a-f0-9]{64}$/', $checksum) !== 1) {
            throw new InvalidArgumentException('checksum_sha256 must be a valid 64-character hexadecimal SHA-256 digest.');
        }

        if ($byteSize <= 0) {
            throw new InvalidArgumentException('byte_size must be strictly positive.');
        }

        $path = trim($storagePath);
        if ($path === '' || strlen($path) > 512) {
            throw new InvalidArgumentException('storage_path must be a non-empty path up to 512 characters.');
        }

        $key = ($idempotencyKey !== null && trim($idempotencyKey) !== '')
            ? trim($idempotencyKey)
            : hash('sha256', "{$tenantId}:{$nasId}:{$checksum}");
        $capturedAt = $capturedAt ?? Carbon::now();
        $now = Carbon::now();

        return DB::transaction(function () use ($tenantId, $nasId, $checksum, $byteSize, $path, $key, $capturedAt, $now): array {
            PostgresTenantGuc::set($tenantId);

            // [17.2] Serialize concurrent inserts for the same (tenant_id, idempotency_key).
            if (DB::connection()->getDriverName() === 'pgsql') {
                $unpacked = unpack('l', pack('l', crc32("spec03_backup:{$tenantId}:{$key}")));
                $lockKey = $unpacked !== false ? (int) $unpacked[1] : 0;
                DB::statement('SELECT pg_advisory_xact_lock(?, ?)', [$tenantId, $lockKey]);
            }

            $existing = DB::table('router_config_backups')
                ->where('tenant_id', $tenantId)
                ->where('idempotency_key', $key)
                ->first();

            if ($existing !== null) {
                return [
                    'id' => (string) $existing->id,
                    'tenant_id' => (int) $existing->tenant_id,
                    'nas_id' => (int) $existing->nas_id,
                    'checksum_sha256' => (string) $existing->checksum_sha256,
                    'byte_size' => (int) $existing->byte_size,
                    'storage_path' => (string) $existing->storage_path,
                    'captured_at' => (string) $existing->captured_at,
                    'idempotent_replay' => true,
                ];
            }

            $id = (string) Str::uuid();
            DB::table('router_config_backups')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'nas_id' => $nasId,
                'checksum_sha256' => $checksum,
                'byte_size' => $byteSize,
                'storage_path' => $path,
                'idempotency_key' => $key,
                'captured_at' => $capturedAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return [
                'id' => $id,
                'tenant_id' => $tenantId,
                'nas_id' => $nasId,
                'checksum_sha256' => $checksum,
                'byte_size' => $byteSize,
                'storage_path' => $path,
                'captured_at' => $capturedAt->toIso8601String(),
                'idempotent_replay' => false,
            ];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listBackups(int $tenantId, ?int $nasId = null, int $limit = 50): array
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Valid positive tenant_id is required.');
        }

        $limit = max(1, min($limit, 200));

        return DB::transaction(function () use ($tenantId, $nasId, $limit): array {
            PostgresTenantGuc::set($tenantId);

            $query = DB::table('router_config_backups')
                ->where('tenant_id', $tenantId)
                ->select(['id', 'tenant_id', 'nas_id', 'checksum_sha256', 'byte_size', 'storage_path', 'captured_at'])
                ->orderByDesc('captured_at')
                ->limit($limit);

            if ($nasId !== null && $nasId > 0) {
                $query->where('nas_id', $nasId);
            }

            return array_values($query->get()->map(static fn (object $row): array => (array) $row)->all());
        });
    }
}
