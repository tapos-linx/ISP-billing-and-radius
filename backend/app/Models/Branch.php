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
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

/**
 * P0-4: Geographic Hierarchy - Branch Model
 *
 * Third-level geographic division within a subzone.
 * Represents a local office/branch serving customers in a specific neighborhood.
 *
 * @property int $branch_id
 * @property int $subzone_id
 * @property int $tenant_id
 * @property string $code
 * @property string $name
 * @property string|null $address
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $manager_name
 * @property string $status
 * @property float|null $latitude
 * @property float|null $longitude
 * @property array|null $metadata
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Subzone $subzone
 * @property-read Zone $zone
 * @property-read Collection<int, DistributionBox> $distributionBoxes
 * @property-read Collection<int, Subscriber> $subscribers
 */
class Branch extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'branches';

    protected $primaryKey = 'branch_id';

    protected $fillable = [
        'tenant_id',
        'subzone_id',
        'code',
        'name',
        'address',
        'phone',
        'email',
        'manager_name',
        'status',
        'latitude',
        'longitude',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'subzone_id' => 'integer',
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

    public function subzone(): BelongsTo
    {
        return $this->belongsTo(Subzone::class, 'subzone_id', 'subzone_id');
    }

    public function zone(): HasOneThrough
    {
        return $this->hasOneThrough(Zone::class, Subzone::class, 'subzone_id', 'zone_id', 'subzone_id', 'zone_id');
    }

    public function distributionBoxes(): HasMany
    {
        return $this->hasMany(DistributionBox::class, 'branch_id', 'branch_id');
    }

    public function subscribers(): HasMany
    {
        return $this->hasMany(Subscriber::class, 'branch_id', 'branch_id');
    }

    public function getActiveBoxesCountAttribute(): int
    {
        return $this->distributionBoxes()->where('status', 'active')->count();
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

    public function isFull(): bool
    {
        return $this->available_ports <= 0;
    }
}
