<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 5: Bulk Subscriber Export Batch Model
 *
 * Tracks CSV/Excel bulk export batches with progress tracking
 * and download link generation.
 */
class ExportBatch extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'export_batches';

    protected $fillable = [
        'tenant_id',
        'batch_id',
        'format',
        'filters',
        'status',
        'total_rows',
        'processed_rows',
        'file_path',
        'file_size',
        'errors',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'filters' => 'array',
        'total_rows' => 'integer',
        'processed_rows' => 'integer',
        'file_size' => 'integer',
        'errors' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /**
     * Get the completion percentage.
     */
    public function getProgressPercentAttribute(): float
    {
        if ($this->total_rows <= 0) {
            return 0.0;
        }

        return round(($this->processed_rows / $this->total_rows) * 100, 2);
    }

    /**
     * Get the download URL for the export file.
     */
    public function getDownloadUrlAttribute(): ?string
    {
        if ($this->status !== 'completed' || ! $this->file_path) {
            return null;
        }

        return \Storage::disk('local')->url($this->file_path);
    }

    /**
     * Get the file size in human readable format.
     */
    public function getFileSizeHumanAttribute(): string
    {
        $bytes = $this->file_size ?? 0;

        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2).' GB';
        } elseif ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2).' MB';
        } elseif ($bytes >= 1024) {
            return number_format($bytes / 1024, 2).' KB';
        } else {
            return $bytes.' bytes';
        }
    }

    /**
     * Check if the batch is still processing.
     */
    public function isProcessing(): bool
    {
        return in_array($this->status, ['pending', 'processing'], true);
    }

    /**
     * Check if the batch completed successfully.
     */
    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    /**
     * Get the list of supported statuses.
     *
     * @return array<int, string>
     */
    public static function statuses(): array
    {
        return ['pending', 'processing', 'completed', 'failed'];
    }

    /**
     * Get the list of supported formats.
     *
     * @return array<int, string>
     */
    public static function formats(): array
    {
        return ['csv', 'xlsx'];
    }
}
