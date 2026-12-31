<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * SPEC-06: Per-item audit & reversible rollback record for bulk import batches.
 */
class ImportBatchItem extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'import_batch_items';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'tenant_id',
        'batch_id',
        'entity_type',
        'entity_id',
        'username',
        'action',
        'prior_snapshot',
        'applied_snapshot',
        'applied_fingerprint',
        'snapshot_schema_version',
        'radius_synced',
        'rollback_status',
        'rolled_back_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'prior_snapshot' => 'array',
        'applied_snapshot' => 'array',
        'snapshot_schema_version' => 'integer',
        'radius_synced' => 'boolean',
        'rolled_back_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }
}
