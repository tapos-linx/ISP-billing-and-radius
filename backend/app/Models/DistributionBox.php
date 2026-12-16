<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * P0-4: Geographic Hierarchy - DistributionBox Model
 *
 * Physical distribution point within a branch.
 * Represents a fiber/copper distribution box with port capacity tracking.
 *
 * @property int $box_id
 * @property int $branch_id
 * @property int $tenant_id
 * @property string $code
 * @property string $name
 * @property string|null $address
 * @property int $total_ports
 * @property int $used_ports
 * @property int $reserved_ports
 * @property string $box_type
 * @property string $status
 * @property float|null $latitude
 * @property float|null $longitude
 * @property string|null $notes
 * @property array|null $metadata
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Branch $branch
 * @property-read Subzone $subzone
 * @property-read Zone $zone
 * @property-read Collection<int, Subscriber> $subscribers
 */
class DistributionBox extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'distribution_boxes';

    protected $primaryKey = 'box_id';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'code',
        'name',
        'address',
        'total_ports',
        'used_ports',
        'reserved_ports',
        'box_type',
        'status',
        'latitude',
        'longitude',
        'notes',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'branch_id' => 'integer',
            'total_ports' => 'integer',
            'used_ports' => 'integer',
            'reserved_ports' => 'integer',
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

        // Update branch utilization when box ports change
        static::saved(function (self $box) {
            $box->branch?->touch();
        });

        static::deleted(function (self $box) {
            $box->branch?->touch();
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id', 'branch_id');
    }

    public function subzone(): BelongsTo
    {
        return $this->hasOneThrough(Subzone::class, Branch::class, 'branch_id', 'subzone_id', 'branch_id', 'subzone_id');
    }

    public function zone(): BelongsTo
    {
        return $this->hasOneThrough(Zone::class, Subzone::class, 'subzone_id', 'zone_id', 'subzone_id', 'subzone_id')
            ->join('branches', 'subzones.subzone_id', '=', 'branches.subzone_id')
            ->join('subzones', 'distribution_boxes.branch_id', '=', 'branches.branch_id');
    }

    public function subscribers(): HasMany
    {
        return $this->hasMany(Subscriber::class, 'box_id', 'box_id');
    }

    public function getAvailablePortsAttribute(): int
    {
        return max(0, $this->total_ports - $this->used_ports - $this->reserved_ports);
    }

    public function getUtilizationPercentageAttribute(): float
    {
        if ($this->total_ports === 0) {
            return 0.0;
        }

        return round(($this->used_ports / $this->total_ports) * 100, 2);
    }

    public function getIsFullAttribute(): bool
    {
        return $this->available_ports <= 0;
    }

    public function getIsNearCapacityAttribute(): bool
    {
        return $this->utilization_percentage >= 80.0;
    }

    public function canAllocatePorts(int $count = 1): bool
    {
        return $this->available_ports >= $count;
    }

    public function allocatePorts(int $count = 1): bool
    {
        if (! $this->canAllocatePorts($count)) {
            return false;
        }

        $this->increment('used_ports', $count);
        $this->refresh();

        // Auto-update status if full
        if ($this->is_full) {
            $this->update(['status' => 'full']);
        }

        return true;
    }

    public function releasePorts(int $count = 1): bool
    {
        $newUsed = max(0, $this->used_ports - $count);
        $this->update(['used_ports' => $newUsed]);

        // Update status if no longer full
        if ($this->status === 'full' && ! $this->is_full) {
            $this->update(['status' => 'active']);
        }

        return true;
    }

    public function reservePorts(int $count = 1): bool
    {
        if ($this->available_ports < $count) {
            return false;
        }

        $this->increment('reserved_ports', $count);

        return true;
    }

    public function releaseReservedPorts(int $count = 1): bool
    {
        $newReserved = max(0, $this->reserved_ports - $count);
        $this->update(['reserved_ports' => $newReserved]);

        return true;
    }
}
