<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Phase 5: Optical Splitter Model (linked to OLT and PON port).
 */
class Splitter extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'splitters';

    protected $fillable = [
        'splitter_id',
        'tenant_id',
        'olt_record_id',
        'pon_port',
        'distribution_box_id',
        'code',
        'name',
        'split_ratio',
        'total_ports',
        'used_ports',
        'latitude',
        'longitude',
        'status',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'olt_record_id' => 'integer',
            'distribution_box_id' => 'integer',
            'total_ports' => 'integer',
            'used_ports' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'metadata' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (self $splitter): void {
            if (empty($splitter->splitter_id)) {
                $splitter->splitter_id = (string) Str::uuid();
            }
        });
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * @return BelongsTo<Olt, $this>
     */
    public function olt(): BelongsTo
    {
        return $this->belongsTo(Olt::class, 'olt_record_id', 'id');
    }

    /**
     * @return BelongsTo<DistributionBox, $this>
     */
    public function distributionBox(): BelongsTo
    {
        return $this->belongsTo(DistributionBox::class, 'distribution_box_id', 'box_id');
    }

    /**
     * @return HasMany<Subscriber, $this>
     */
    public function subscribers(): HasMany
    {
        return $this->hasMany(Subscriber::class, 'splitter_id', 'id');
    }
}
