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
 * Phase 5: Point of Presence (POP) Model.
 */
class Pop extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'pops';

    protected $fillable = [
        'pop_id',
        'tenant_id',
        'code',
        'name',
        'zone_id',
        'address',
        'latitude',
        'longitude',
        'status',
        'notes',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'zone_id' => 'integer',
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

        static::creating(function (self $pop): void {
            if (empty($pop->pop_id)) {
                $pop->pop_id = (string) Str::uuid();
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
     * @return BelongsTo<Zone, $this>
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'zone_id', 'zone_id');
    }

    /**
     * @return HasMany<Olt, $this>
     */
    public function olts(): HasMany
    {
        return $this->hasMany(Olt::class, 'pop_id', 'id');
    }
}
