<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Services\Subscriber\ImportService;
use App\Traits\InteractsWithTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Phase 5: Bulk Subscriber Import Job
 *
 * Processes a batch of subscriber rows in the background with progress
 * tracking and duplicate detection. Dispatchable via ImportService.
 */
class ImportSubscriberJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, InteractsWithTenant, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 60, 120];

    public function __construct(
        public string $batchId,
        public array $rows,
        public int $tenantId,
        public bool $migrationMode = false
    ) {
        $this->onQueue('imports');
    }

    public function handle(): void
    {
        $this->withTenantContext(function () {
            $batch = ImportBatch::where('batch_id', $this->batchId)
                ->where('tenant_id', $this->tenantId)
                ->first();

            if (! $batch) {
                Log::error('Import batch not found', [
                    'batch_id' => $this->batchId,
                    'tenant_id' => $this->tenantId,
                ]);

                return;
            }

            $batch->update(['status' => 'processing', 'started_at' => now()]);

            $importService = app(ImportService::class);

            // Detect duplicates first
            $detection = $importService->detectDuplicates($this->rows);

            $batch->update([
                'duplicate_rows' => count($detection['duplicates']),
                'duplicate_preview' => array_slice($detection['duplicates'], 0, 10),
                'total_rows' => count($this->rows),
            ]);

            // Import unique rows
            $result = $importService->importRows(
                $detection['unique'],
                $this->migrationMode
            );

            $status = $result['failed'] > 0 ? 'partially_completed' : 'completed';

            $batch->update([
                'status' => $status,
                'processed_rows' => count($this->rows),
                'success_rows' => $result['imported'],
                'failed_rows' => $result['failed'],
                'completed_at' => now(),
                'errors' => array_merge(
                    $batch->errors ?? [],
                    $result['errors']
                ),
            ]);

            Log::info('Import batch processed', [
                'batch_id' => $this->batchId,
                'imported' => $result['imported'],
                'failed' => $result['failed'],
                'duplicates' => count($detection['duplicates']),
            ]);
        });
    }
}
