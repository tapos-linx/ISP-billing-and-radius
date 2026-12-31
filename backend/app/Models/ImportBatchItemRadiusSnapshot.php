<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * SPEC-06 (15.3): Full per-row RADIUS state snapshot captured before an import apply() mutates
 * an existing subscriber across radcheck, radreply, radusergroup, and aaa_user_directory.
 */
class ImportBatchItemRadiusSnapshot extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'import_batch_item_radius_snapshots';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'item_id',
        'table_name',
        'row_key',
        'payload_json',
        'created_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'payload_json' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }
}
