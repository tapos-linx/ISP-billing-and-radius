<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P0-4: Geographic Hierarchy - Subscriber Move History Model
 *
 * Tracks subscriber location changes across the geographic hierarchy.
 * Records moves between zones, subzones, branches, and distribution boxes.
 *
 * @property int $move_id
 * @property string $subscriber_id
 * @property int $tenant_id
 * @property int|null $from_zone_id
 * @property int|null $from_subzone_id
 * @property int|null $from_branch_id
 * @property int|null $from_box_id
 * @property int|null $to_zone_id
 * @property int|null $to_subzone_id
 * @property int|null $to_branch_id
 * @property int|null $to_box_id
 * @property string $reason
 * @property string|null $notes
 * @property int|null $requested_by_user_id
 * @property int|null $approved_by_user_id
 * @property string $status
 * @property \Carbon\Carbon|null $scheduled_at
 * @property \Carbon\Carbon|null $completed_at
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 * @property-read Subscriber $subscriber
 * @property-read Zone|null $fromZone
 * @property-read Subzone|null $fromSubzone
 * @property-read Branch|null $fromBranch
 * @property-read DistributionBox|null $fromBox
 * @property-read Zone|null $toZone
 * @property-read Subzone|null $toSubzone
 * @property-read Branch|null $toBranch
 * @property-read DistributionBox|null $toBox
 * @property-read User|null $requestedBy
 * @property-read User|null $approvedBy
 */
class SubscriberMoveHistory extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'subscriber_move_history';

    protected $primaryKey = 'move_id';

    protected $fillable = [
        'tenant_id',
        'subscriber_id',
        'from_zone_id',
        'from_subzone_id',
        'from_branch_id',
        'from_box_id',
        'to_zone_id',
        'to_subzone_id',
        'to_branch_id',
        'to_box_id',
        'reason',
        'notes',
        'requested_by_user_id',
        'approved_by_user_id',
        'status',
        'scheduled_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'from_zone_id' => 'integer',
            'from_subzone_id' => 'integer',
            'from_branch_id' => 'integer',
            'from_box_id' => 'integer',
            'to_zone_id' => 'integer',
            'to_subzone_id' => 'integer',
            'to_branch_id' => 'integer',
            'to_box_id' => 'integer',
            'requested_by_user_id' => 'integer',
            'approved_by_user_id' => 'integer',
            'scheduled_at' => 'datetime',
            'completed_at' => 'datetime',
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

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id', 'subscriber_id');
    }

    public function fromZone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'from_zone_id', 'zone_id');
    }

    public function fromSubzone(): BelongsTo
    {
        return $this->belongsTo(Subzone::class, 'from_subzone_id', 'subzone_id');
    }

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id', 'branch_id');
    }

    public function fromBox(): BelongsTo
    {
        return $this->belongsTo(DistributionBox::class, 'from_box_id', 'box_id');
    }

    public function toZone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'to_zone_id', 'zone_id');
    }

    public function toSubzone(): BelongsTo
    {
        return $this->belongsTo(Subzone::class, 'to_subzone_id', 'subzone_id');
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id', 'branch_id');
    }

    public function toBox(): BelongsTo
    {
        return $this->belongsTo(DistributionBox::class, 'to_box_id', 'box_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id', 'id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id', 'id');
    }

    public const REASONS = [
        'relocation' => 'Customer Relocation',
        'upgrade' => 'Service Upgrade/Downgrade',
        'maintenance' => 'Network Maintenance',
        'service_change' => 'Service Plan Change',
        'technician_request' => 'Technician Request',
        'capacity_optimization' => 'Capacity Optimization',
        'equipment_replacement' => 'Equipment Replacement',
        'other' => 'Other',
    ];

    public const STATUSES = [
        'pending' => 'Pending Approval',
        'approved' => 'Approved',
        'in_progress' => 'In Progress',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        'rolled_back' => 'Rolled Back',
    ];

    public function getReasonLabel(): string
    {
        return self::REASONS[$this->reason] ?? $this->reason;
    }

    public function getStatusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function canBeCancelled(): bool
    {
        return in_array($this->status, ['pending', 'approved', 'in_progress']);
    }

    public function approve(int $approvedByUserId): bool
    {
        if (! $this->isPending()) {
            return false;
        }

        $this->update([
            'status' => 'approved',
            'approved_by_user_id' => $approvedByUserId,
        ]);

        return true;
    }

    public function start(): bool
    {
        if (! $this->isApproved()) {
            return false;
        }

        $this->update(['status' => 'in_progress']);
        return true;
    }

    public function complete(): bool
    {
        if (! $this->isApproved() && ! $this->status === 'in_progress') {
            return false;
        }

        $this->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        return true;
    }

    public function cancel(): bool
    {
        if (! $this->canBeCancelled()) {
            return false;
        }

        $this->update(['status' => 'cancelled']);
        return true;
    }

    public function rollback(): bool
    {
        if (! $this->isCompleted()) {
            return false;
        }

        $this->update(['status' => 'rolled_back']);
        return true;
    }
}