<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\CustomerSearchScope;
use App\Models\Scopes\TenantScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 6: Multi-Tenant Scoped Subscriber Model
 *
 * @property string $username
 * @property int $tenant_id
 * @property int|string|null $tariff_id
 * @property string $mac_address
 * @property int $vlan_id
 * @property string $bandwidth_profile
 * @property string $status
 * @property Carbon|null $expires_at
 * @property Carbon|null $grace_until
 * @property Carbon|null $vacation_until
 * @property Carbon|null $created_at
 * @property int|null $zone_id
 * @property int|null $subzone_id
 * @property int|null $branch_id
 * @property int|null $box_id
 * @property int|null $port_number
 * @property int|null $nas_id
 */
class Subscriber extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'subscribers';

    protected $primaryKey = 'subscriber_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'subscriber_id',
        'tenant_id',
        'tariff_id',
        'username',
        'phone_number',
        'mac_address',
        'vlan_id',
        'bandwidth_profile',
        'status',
        'expires_at',
        'grace_until',
        'vacation_until',
        'delinquency_exempt',
        'delinquency_exempt_reason',
        'delinquency_exempt_until',
        'credit_balance_bdt',
        'auto_pay_enabled',
        'pro_rata_balance',
        'created_at',
        'zone_id',
        'subzone_id',
        'branch_id',
        'box_id',
        'port_number',
        'onu_serial',
        'olt_id',
        'olt_record_id',
        'splitter_id',
        'latitude',
        'longitude',
        'nas_id',
        'nas_ip',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'tariff_id' => 'integer',
            'vlan_id' => 'integer',
            'auto_pay_enabled' => 'boolean',
            'delinquency_exempt' => 'boolean',
            'delinquency_exempt_reason' => 'string',
            'delinquency_exempt_until' => 'datetime',
            'credit_balance_bdt' => 'decimal:2',
            'pro_rata_balance' => 'float',
            'expires_at' => 'datetime',
            'grace_until' => 'datetime',
            'vacation_until' => 'datetime',
            'created_at' => 'datetime',
            'zone_id' => 'integer',
            'subzone_id' => 'integer',
            'branch_id' => 'integer',
            'box_id' => 'integer',
            'port_number' => 'integer',
            'onu_serial' => 'string',
            'olt_id' => 'string',
            'olt_record_id' => 'integer',
            'splitter_id' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'nas_id' => 'integer',
            'nas_ip' => 'string',
            'phone_number' => 'string',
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

    public function tariff(): BelongsTo
    {
        return $this->belongsTo(Tariff::class, 'tariff_id', 'tariff_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'subscriber_id', 'subscriber_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'subscriber_id', 'subscriber_id');
    }

    // P0-4: Geographic Hierarchy Relationships
    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'zone_id', 'zone_id');
    }

    public function subzone(): BelongsTo
    {
        return $this->belongsTo(Subzone::class, 'subzone_id', 'subzone_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id', 'branch_id');
    }

    public function distributionBox(): BelongsTo
    {
        return $this->belongsTo(DistributionBox::class, 'box_id', 'box_id');
    }

    /**
     * @return BelongsTo<Olt, $this>
     */
    public function olt(): BelongsTo
    {
        return $this->belongsTo(Olt::class, 'olt_record_id', 'id');
    }

    /**
     * @return BelongsTo<Splitter, $this>
     */
    public function splitter(): BelongsTo
    {
        return $this->belongsTo(Splitter::class, 'splitter_id', 'id');
    }

    /**
     * @return BelongsTo<Nas, $this>
     */
    public function nas(): BelongsTo
    {
        return $this->belongsTo(Nas::class, 'nas_id', 'id');
    }

    public function moveHistory(): HasMany
    {
        return $this->hasMany(SubscriberMoveHistory::class, 'subscriber_id', 'subscriber_id');
    }

    public function getLocationPathAttribute(): string
    {
        $parts = [];
        if (data_get($this->zone, 'name')) {
            $parts[] = data_get($this->zone, 'name');
        }
        if (data_get($this->subzone, 'name')) {
            $parts[] = data_get($this->subzone, 'name');
        }
        if (data_get($this->branch, 'name')) {
            $parts[] = data_get($this->branch, 'name');
        }
        if (data_get($this->distributionBox, 'name')) {
            $parts[] = data_get($this->distributionBox, 'name');
            if ($this->port_number) {
                $parts[] = "Port {$this->port_number}";
            }
        }

        return implode(' > ', $parts) ?: 'Unassigned';
    }

    public function getFullLocationAttribute(): ?array
    {
        return [
            'zone' => $this->zone?->only(['zone_id', 'code', 'name']),
            'subzone' => $this->subzone?->only(['subzone_id', 'code', 'name']),
            'branch' => $this->branch?->only(['branch_id', 'code', 'name', 'address']),
            'box' => $this->distributionBox?->only(['box_id', 'code', 'name', 'address', 'port_number' => $this->port_number]),
        ];
    }

    public function moveTo(
        ?int $zoneId = null,
        ?int $subzoneId = null,
        ?int $branchId = null,
        ?int $boxId = null,
        ?int $portNumber = null,
        string $reason = 'relocation',
        ?string $notes = null,
        ?int $requestedByUserId = null
    ): SubscriberMoveHistory {
        $move = SubscriberMoveHistory::create([
            'tenant_id' => $this->tenant_id,
            'subscriber_id' => $this->subscriber_id,
            'from_zone_id' => $this->zone_id,
            'from_subzone_id' => $this->subzone_id,
            'from_branch_id' => $this->branch_id,
            'from_box_id' => $this->box_id,
            'to_zone_id' => $zoneId ?? $this->zone_id,
            'to_subzone_id' => $subzoneId ?? $this->subzone_id,
            'to_branch_id' => $branchId ?? $this->branch_id,
            'to_box_id' => $boxId ?? $this->box_id,
            'reason' => $reason,
            'notes' => $notes,
            'requested_by_user_id' => $requestedByUserId,
            'status' => 'pending',
        ]);

        return $move;
    }

    public function applyMove(SubscriberMoveHistory $move): bool
    {
        if (! $move->isApproved() && $move->status !== 'in_progress') {
            return false;
        }

        // Release old box port if changing boxes
        if ($this->box_id && $this->box_id !== $move->to_box_id) {
            $oldBox = DistributionBox::find($this->box_id);
            if ($oldBox) {
                $oldBox->releasePorts(1);
            }
        }

        // Allocate new box port
        if ($move->to_box_id) {
            $newBox = DistributionBox::find($move->to_box_id);
            if ($newBox && ! $newBox->allocatePorts(1)) {
                return false; // No available ports
            }
        }

        $this->update([
            'zone_id' => $move->to_zone_id,
            'subzone_id' => $move->to_subzone_id,
            'branch_id' => $move->to_branch_id,
            'box_id' => $move->to_box_id,
            'port_number' => $move->to_box_id ? ($this->port_number ?? 1) : null,
        ]);

        $move->complete();

        return true;
    }

    /**
     * Search subscribers by multiple fields using CustomerSearchScope.
     *
     * @param  Builder|null  $query  Optional query builder
     * @param  array  $params  Search parameters
     */
    public static function search(?Builder $query, array $params): Builder
    {
        $query = $query ?? static::query();

        return CustomerSearchScope::search($query, $params);
    }

    /**
     * Scope subscribers by geographic hierarchy level.
     */
    public function scopeByLocation(Builder $query, string $locationLevel, int|string $locationId): Builder
    {
        $column = match ($locationLevel) {
            'zone' => 'zone_id',
            'subzone' => 'subzone_id',
            'branch' => 'branch_id',
            'box' => 'box_id',
            default => null,
        };

        if ($column === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where($column, $locationId);
    }

    /**
     * Scope subscribers to a specific NAS router while preserving TenantScope.
     *
     * When $includeUnassigned is true, also includes legacy rows with nas_id IS NULL
     * within the same tenant boundary.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForNas(Builder $query, int|string $nasId, bool $includeUnassigned = false): Builder
    {
        if ($includeUnassigned) {
            return $query->where(function (Builder $q) use ($nasId): void {
                $q->where('nas_id', $nasId)
                    ->orWhereNull('nas_id');
            });
        }

        return $query->where('nas_id', $nasId);
    }
}
