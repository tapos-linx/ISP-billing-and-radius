<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 5: Bulk Subscriber Import Batch Model
 *
 * Tracks CSV/Excel bulk import batches with progress, duplicate detection,
 * and background job processing.
 */
class ImportBatch extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'import_batches';

    protected $fillable = [
        'tenant_id',
        'batch_id',
        'file_name',
        'file_path',
        'status',
        'total_rows',
        'processed_rows',
        'success_rows',
        'failed_rows',
        'duplicate_rows',
        'errors',
        'duplicate_preview',
        'preview_payload',
        'started_at',
        'completed_at',
        'applied_at',
        'rolled_back_at',
        'rollback_reason',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'total_rows' => 'integer',
        'processed_rows' => 'integer',
        'success_rows' => 'integer',
        'failed_rows' => 'integer',
        'duplicate_rows' => 'integer',
        'errors' => 'array',
        'duplicate_preview' => 'array',
        'preview_payload' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'applied_at' => 'datetime',
        'rolled_back_at' => 'datetime',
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
        return ['pending', 'previewed', 'validated', 'processing', 'applied', 'rolled_back', 'completed', 'failed', 'partially_completed'];
    }
}
