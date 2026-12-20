<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * P2-8: Collection Strategy Model
 */
class CollectionStrategy extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'collection_strategies';

    protected $primaryKey = 'strategy_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'strategy_id',
        'tenant_id',
        'name',
        'credit_tier',
        'days_overdue_min',
        'days_overdue_max',
        'actions',
        'is_active',
        'priority',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'days_overdue_min' => 'integer',
            'days_overdue_max' => 'integer',
            'actions' => 'array',
            'is_active' => 'boolean',
            'priority' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }
}
