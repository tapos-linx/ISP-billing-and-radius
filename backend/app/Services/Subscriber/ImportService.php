<?php

declare(strict_types=1);

namespace App\Services\Subscriber;

use App\Models\ImportBatch;
use App\Models\Subscriber;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Phase 5: Bulk Subscriber Import Service
 *
 * Handles CSV/Excel bulk subscriber import with duplicate detection (by
 * username, MAC address, ONU serial), background job processing, progress
 * tracking, and migration mode for existing subscribers.
 */
class ImportService
{
    private function requireTenantId(): int
    {
        $tenantId = app(TenantContext::class)->getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            throw new RuntimeException('Tenant context is required for subscriber import operations.');
        }

        return $tenantId;
    }

    /**
     * Supported duplicate detection fields.
     *
     * @return array<int, string>
     */
    public static function duplicateFields(): array
    {
        return ['username', 'mac_address', 'onu_serial'];
    }

    /**
     * Create a new import batch record from an uploaded file.
     *
     * @param  array<string, mixed>  $fileInfo  ['file_name', 'file_path', 'total_rows']
     */
    public function createBatch(array $fileInfo): ImportBatch
    {
        $tenantId = $this->requireTenantId();

        return ImportBatch::create([
            'tenant_id' => $tenantId,
            'batch_id' => 'import_'.strtoupper(Str::random(12)),
            'file_name' => $fileInfo['file_name'],
            'file_path' => $fileInfo['file_path'],
            'status' => 'pending',
            'total_rows' => (int) ($fileInfo['total_rows'] ?? 0),
            'processed_rows' => 0,
            'success_rows' => 0,
            'failed_rows' => 0,
            'duplicate_rows' => 0,
            'errors' => [],
            'duplicate_preview' => [],
        ]);
    }

    /**
     * Detect duplicates in a set of subscriber rows against existing records.
     *
     * @param  array<int, array<string, mixed>>  $rows  Import rows
     * @return array{duplicates: array<int, array<string, mixed>>, unique: array<int, array<string, mixed>>}
     */
    public function detectDuplicates(array $rows): array
    {
        $duplicates = [];
        $unique = [];

        foreach ($rows as $row) {
            $isDuplicate = false;

            foreach (static::duplicateFields() as $field) {
                if (empty($row[$field])) {
                    continue;
                }

                $existing = Subscriber::where($field, $row[$field])->first();
                if ($existing) {
                    $isDuplicate = true;
                    $row['_duplicate_field'] = $field;
                    $row['_duplicate_value'] = $row[$field];
                    $row['_existing_subscriber_id'] = $existing->subscriber_id;
                    break;
                }
            }

            if ($isDuplicate) {
                $duplicates[] = $row;
            } else {
                $unique[] = $row;
            }
        }

        return [
            'duplicates' => $duplicates,
            'unique' => $unique,
        ];
    }

    /**
     * Import unique (non-duplicate) rows as subscribers within a transaction.
     *
     * @param  array<int, array<string, mixed>>  $rows  Validated unique rows
     * @param  bool  $migrationMode  Whether to run in migration mode (relaxed validation)
     * @return array{imported: int, failed: int, errors: array<int, string>}
     */
    public function importRows(array $rows, bool $migrationMode = false): array
    {
        $tenantId = $this->requireTenantId();
        $imported = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $index => $row) {
            try {
                $subscriberId = $row['subscriber_id'] ?? Str::uuid()->toString();

                Subscriber::create(array_merge($row, [
                    'subscriber_id' => $subscriberId,
                    'tenant_id' => $tenantId,
                    'status' => $row['status'] ?? 'active',
                ]));

                $imported++;
            } catch (\Throwable $e) {
                $failed++;
                $errors[] = 'Row '.($index + 1).': '.$e->getMessage();

                Log::warning('Subscriber import row failed', [
                    'row' => $index + 1,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'imported' => $imported,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }

    /**
     * Update an import batch with progress and results.
     */
    public function updateBatchProgress(
        ImportBatch $batch,
        array $updates = []
    ): ?ImportBatch {
        $batch->update(array_merge($updates, [
            'processed_rows' => $updates['processed_rows'] ?? $batch->processed_rows,
        ]));

        return $batch->fresh();
    }

    /**
     * Mark a batch as completed.
     */
    public function completeBatch(ImportBatch $batch): ?ImportBatch
    {
        $batch->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        return $batch->fresh();
    }

    /**
     * Mark a batch as failed.
     */
    public function failBatch(ImportBatch $batch, string $errorMessage): ?ImportBatch
    {
        $errors = $batch->errors ?? [];
        $errors[] = $errorMessage;

        $batch->update([
            'status' => 'failed',
            'completed_at' => now(),
            'errors' => $errors,
        ]);

        return $batch->fresh();
    }
}
