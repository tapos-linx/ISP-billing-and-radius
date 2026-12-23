<?php

declare(strict_types=1);

namespace App\Services\Subscriber;

use App\Models\ExportBatch;
use App\Models\Subscriber;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use League\Csv\Writer;
use RuntimeException;

/**
 * Phase 5: Bulk Subscriber Export Service
 *
 * Handles background export of subscribers to CSV/Excel with filtering,
 * progress tracking, and download link generation.
 */
class ExportService
{
    private function requireTenantId(): int
    {
        $tenantId = app(TenantContext::class)->getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            throw new RuntimeException('Tenant context is required for subscriber export operations.');
        }

        return $tenantId;
    }

    /**
     * Supported export formats.
     *
     * @return array<int, string>
     */
    public static function formats(): array
    {
        return ['csv', 'xlsx'];
    }

    /**
     * Create a new export batch record.
     *
     * @param  array<string, mixed>  $filters  Query filters for export
     * @param  string  $format  Export format (csv, xlsx)
     */
    public function createBatch(array $filters = [], string $format = 'csv'): ExportBatch
    {
        $tenantId = $this->requireTenantId();

        return ExportBatch::create([
            'tenant_id' => $tenantId,
            'batch_id' => 'export_'.strtoupper(Str::random(12)),
            'format' => $format,
            'filters' => $filters,
            'status' => 'pending',
            'total_rows' => 0,
            'processed_rows' => 0,
            'file_path' => null,
            'file_size' => 0,
            'errors' => [],
        ]);
    }

    /**
     * Build the export query based on filters.
     */
    protected function buildExportQuery(ExportBatch $batch): Builder
    {
        $query = Subscriber::query()->withoutGlobalScopes(); // Remove tenant scope for admin exports

        // Apply filters from batch
        $filters = $batch->filters ?? [];

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['zone_id'])) {
            $query->where('zone_id', $filters['zone_id']);
        }

        if (! empty($filters['subzone_id'])) {
            $query->where('subzone_id', $filters['subzone_id']);
        }

        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', $filters['branch_id']);
        }

        if (! empty($filters['tariff_id'])) {
            $query->where('tariff_id', $filters['tariff_id']);
        }

        if (! empty($filters['search'])) {
            $query->where(function ($q) use ($filters) {
                $q->where('username', 'like', '%'.$filters['search'].'%')
                    ->orWhere('subscriber_id', 'like', '%'.$filters['search'].'%')
                    ->orWhere('mac_address', 'like', '%'.$filters['search'].'%')
                    ->orWhere('onu_serial', 'like', '%'.$filters['search'].'%')
                    ->orWhere('nas_ip', 'like', '%'.$filters['search'].'%');
            });
        }

        // Date range filters
        if (! empty($filters['created_from'])) {
            $query->where('created_at', '>=', $filters['created_from']);
        }

        if (! empty($filters['created_to'])) {
            $query->where('created_at', '<=', $filters['created_to']);
        }

        if (! empty($filters['expires_from'])) {
            $query->where('expires_at', '>=', $filters['expires_from']);
        }

        if (! empty($filters['expires_to'])) {
            $query->where('expires_at', '<=', $filters['expires_to']);
        }

        return $query;
    }

    /**
     * Get the column definitions for export.
     *
     * @return array<int, array{field: string, header: string, formatter?: callable}>
     */
    protected function getColumns(): array
    {
        return [
            ['field' => 'subscriber_id', 'header' => 'Subscriber ID'],
            ['field' => 'username', 'header' => 'Username'],
            ['field' => 'phone_number', 'header' => 'Phone Number'],
            ['field' => 'mac_address', 'header' => 'MAC Address'],
            ['field' => 'onu_serial', 'header' => 'ONU Serial'],
            ['field' => 'olt_id', 'header' => 'OLT ID'],
            ['field' => 'nas_ip', 'header' => 'NAS IP'],
            ['field' => 'vlan_id', 'header' => 'VLAN ID'],
            ['field' => 'bandwidth_profile', 'header' => 'Bandwidth Profile'],
            ['field' => 'status', 'header' => 'Status'],
            ['field' => 'tariff_id', 'header' => 'Tariff ID'],
            ['field' => 'zone_id', 'header' => 'Zone ID'],
            ['field' => 'subzone_id', 'header' => 'Subzone ID'],
            ['field' => 'branch_id', 'header' => 'Branch ID'],
            ['field' => 'box_id', 'header' => 'Box ID'],
            ['field' => 'port_number', 'header' => 'Port Number'],
            ['field' => 'expires_at', 'header' => 'Expires At', 'formatter' => fn ($v) => $v?->toDateTimeString() ?? ''],
            ['field' => 'grace_until', 'header' => 'Grace Until', 'formatter' => fn ($v) => $v?->toDateTimeString() ?? ''],
            ['field' => 'vacation_until', 'header' => 'Vacation Until', 'formatter' => fn ($v) => $v?->toDateTimeString() ?? ''],
            ['field' => 'auto_pay_enabled', 'header' => 'Auto Pay', 'formatter' => fn ($v) => $v ? 'Yes' : 'No'],
            ['field' => 'pro_rata_balance', 'header' => 'Pro-rata Balance'],
            ['field' => 'created_at', 'header' => 'Created At', 'formatter' => fn ($v) => $v?->toDateTimeString() ?? ''],
        ];
    }

    /**
     * Export subscribers to CSV file.
     *
     * @param  ExportBatch  $batch  The export batch record
     * @return array{exported: int, file_path: string, file_size: int}
     */
    public function exportToCsv(ExportBatch $batch): array
    {
        $query = $this->buildExportQuery($batch);
        $columns = $this->getColumns();

        // Update total rows
        $totalRows = $query->count();
        $batch->update([
            'status' => 'processing',
            'total_rows' => $totalRows,
            'started_at' => now(),
        ]);

        $fileName = 'subscriber_export_'.$batch->batch_id.'.csv';
        $filePath = 'subscriber-exports/'.$fileName;

        // Create CSV writer
        $writer = Writer::createFromFileObject(new \SplTempFileObject);
        $writer->insertOne(array_column($columns, 'header'));

        $exported = 0;
        $chunkSize = 1000;

        $query->orderBy('subscriber_id')->chunk($chunkSize, function ($subscribers) use ($writer, $columns, &$exported, $batch) {
            foreach ($subscribers as $subscriber) {
                $row = [];
                foreach ($columns as $col) {
                    $value = $subscriber->getAttribute($col['field']);
                    if (isset($col['formatter'])) {
                        $value = $col['formatter']($value);
                    }
                    $row[] = $value;
                }
                $writer->insertOne($row);
                $exported++;
            }

            // Update progress
            $batch->update(['processed_rows' => $exported]);
        });

        // Save to storage
        $writer->output($filePath);

        $fileSize = \Storage::disk('local')->size($filePath);

        return [
            'exported' => $exported,
            'file_path' => $filePath,
            'file_size' => $fileSize,
        ];
    }

    /**
     * Complete an export batch.
     */
    public function completeBatch(ExportBatch $batch, string $filePath, int $fileSize, int $exported): ExportBatch
    {
        $batch->update([
            'status' => 'completed',
            'completed_at' => now(),
            'processed_rows' => $exported,
            'file_path' => $filePath,
            'file_size' => $fileSize,
        ]);

        return $batch;
    }

    /**
     * Mark a batch as failed.
     */
    public function failBatch(ExportBatch $batch, string $errorMessage): ExportBatch
    {
        $errors = $batch->errors ?? [];
        $errors[] = $errorMessage;

        $batch->update([
            'status' => 'failed',
            'completed_at' => now(),
            'errors' => $errors,
        ]);

        return $batch;
    }

    /**
     * Get export statistics.
     *
     * @return array{total: int, pending: int, processing: int, completed: int, failed: int}
     */
    public function getStatistics(): array
    {
        return [
            'total' => ExportBatch::count(),
            'pending' => ExportBatch::where('status', 'pending')->count(),
            'processing' => ExportBatch::where('status', 'processing')->count(),
            'completed' => ExportBatch::where('status', 'completed')->count(),
            'failed' => ExportBatch::where('status', 'failed')->count(),
        ];
    }
}
