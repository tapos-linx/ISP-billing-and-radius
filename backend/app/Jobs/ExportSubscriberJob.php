<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ExportBatch;
use App\Services\Subscriber\ExportService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Background job for exporting subscribers.
 */
class ExportSubscriberJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [30, 120, 300];

    public function __construct(
        public string $batchId,
        public array $filters,
        public int $tenantId,
        public string $format = 'csv'
    ) {
        $this->onQueue('exports');
    }

    public function handle(): void
    {
        if ($this->tenantId <= 0) {
            throw new InvalidArgumentException('ExportSubscriberJob requires a positive tenantId.');
        }

        $context = app(TenantContext::class);
        $context->setTenantId($this->tenantId);
        $context->setSuperAdmin(false);

        try {
            $batch = ExportBatch::where('batch_id', $this->batchId)->first();

            if (! $batch) {
                Log::error('Export batch not found', ['batch_id' => $this->batchId]);

                return;
            }

            try {
                $exportService = app(ExportService::class);

                $result = DB::transaction(function () use ($exportService, $batch): array {
                    PostgresTenantGuc::set($this->tenantId);

                    return match ($this->format) {
                        'csv' => $exportService->exportToCsv($batch),
                        default => throw new \Exception("Unsupported export format: {$this->format}"),
                    };
                });

                $exportService->completeBatch(
                    $batch,
                    $result['file_path'],
                    $result['file_size'],
                    $result['exported']
                );

                Log::info('Subscriber export completed', [
                    'batch_id' => $this->batchId,
                    'exported' => $result['exported'],
                    'file_size' => $result['file_size'],
                ]);
            } catch (Throwable $e) {
                Log::error('Subscriber export failed', [
                    'batch_id' => $this->batchId,
                    'error' => $e->getMessage(),
                ]);

                $exportService = app(ExportService::class);
                $exportService->failBatch($batch, $e->getMessage());

                throw $e;
            }
        } finally {
            $context->reset();
        }
    }
}
