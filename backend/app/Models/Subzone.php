<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * P0-4: Geographic Hierarchy - Subzone Model
 *
 * Second-level geographic division within a zone.
 * Represents a smaller area/district within a zone like "Mirpur-10", "Gulshan", etc.
 *
 * @property int $subzone_id
 * @property int $zone_id
 * @property int $tenant_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string $status
 * @property float|null $latitude
 * @property float|null $longitude
 * @property array|null $metadata
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Zone $zone
 * @property-read Collection<int, Branch> $branches
 * @property-read Collection<int, Subscriber> $subscribers
 */
class Subzone extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'subzones';

    protected $primaryKey = 'subzone_id';

    protected $fillable = [
        'tenant_id',
        'zone_id',
        'code',
        'name',
        'description',
        'status',
        'latitude',
        'longitude',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'zone_id' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'metadata' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'zone_id', 'zone_id');
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class, 'subzone_id', 'subzone_id');
    }

    public function subscribers(): HasMany
    {
        return $this->hasMany(Subscriber::class, 'subzone_id', 'subzone_id');
    }

    public function distributionBoxes(): HasManyThrough
    {
        return $this->hasManyThrough(DistributionBox::class, Branch::class, 'subzone_id', 'branch_id', 'subzone_id', 'branch_id');
    }

    public function getActiveBranchesCountAttribute(): int
    {
        return $this->branches()->where('status', 'active')->count();
    }

    public function getActiveBoxesCountAttribute(): int
    {
        return $this->distributionBoxes()->where('distribution_boxes.status', 'active')->count();
    }

    public function getTotalPortsAttribute(): int
    {
        /** @var int $total */
        $total = $this->distributionBoxes()->sum('total_ports');

        return (int) $total;
    }

    public function getUsedPortsAttribute(): int
    {
        /** @var int $used */
        $used = $this->distributionBoxes()->sum('used_ports');

        return (int) $used;
    }

    public function getAvailablePortsAttribute(): int
    {
        /** @var int $available */
        $available = $this->distributionBoxes()->sum(\Illuminate\Support\Facades\DB::raw('total_ports - used_ports - reserved_ports'));

        return (int) $available;
    }

    public function getUtilizationPercentageAttribute(): float
    {
        $total = $this->total_ports;
        if ($total === 0) {
            return 0.0;
        }

        return round(($this->used_ports / $total) * 100, 2);
    }
}
