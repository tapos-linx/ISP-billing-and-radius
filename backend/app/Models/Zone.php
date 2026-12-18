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
 * P0-4: Geographic Hierarchy - Zone Model
 *
 * Top-level geographic division within a tenant.
 * Represents a major region/area like "Dhaka North", "Chittagong South", etc.
 *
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
 * @property-read Collection<int, Subzone> $subzones
 * @property-read Collection<int, Subscriber> $subscribers
 */
class Zone extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'zones';

    protected $primaryKey = 'zone_id';

    protected $fillable = [
        'tenant_id',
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

    public function subzones(): HasMany
    {
        return $this->hasMany(Subzone::class, 'zone_id', 'zone_id');
    }

    public function subscribers(): HasMany
    {
        return $this->hasMany(Subscriber::class, 'zone_id', 'zone_id');
    }

    public function branches(): HasManyThrough
    {
        return $this->hasManyThrough(Branch::class, Subzone::class, 'zone_id', 'subzone_id', 'zone_id', 'subzone_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<DistributionBox>
     */
    public function distributionBoxes(): \Illuminate\Database\Eloquent\Builder
    {
        return DistributionBox::query()
            ->join('branches', 'distribution_boxes.branch_id', '=', 'branches.branch_id')
            ->join('subzones', 'branches.subzone_id', '=', 'subzones.subzone_id')
            ->where('subzones.zone_id', $this->zone_id)
            ->select('distribution_boxes.*');
    }

    public function getActiveSubzonesCountAttribute(): int
    {
        return $this->subzones()->where('status', 'active')->count();
    }

    public function getActiveBranchesCountAttribute(): int
    {
        return $this->branches()->where('branches.status', 'active')->count();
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
