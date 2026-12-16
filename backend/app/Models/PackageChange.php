<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P0-8: Package Change History record.
 *
 * Represents a single subscriber plan/package change request, including the
 * change type (immediate / scheduled / cancel / approve), the target tariff,
 * the calculated pro-rata adjustment and the execution status.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $package_id
 * @property string|null $subscriber_id
 * @property string $change_type
 * @property int|null $new_tariff_id
 * @property \Carbon\Carbon|null $scheduled_at
 * @property \Carbon\Carbon|null $executed_at
 * @property float $net_adjustment_bdt
 * @property string $status
 * @property string|null $approval_notes
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 */
class PackageChange extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'package_changes';

    protected $primaryKey = 'id';

    public $timestamps = true;

    protected $fillable = [
        'tenant_id',
        'package_id',
        'subscriber_id',
        'change_type',
        'new_tariff_id',
        'scheduled_at',
        'executed_at',
        'net_adjustment_bdt',
        'status',
        'approval_notes',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'package_id' => 'integer',
            'new_tariff_id' => 'integer',
            'net_adjustment_bdt' => 'decimal:2',
            'scheduled_at' => 'datetime',
            'executed_at' => 'datetime',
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

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id', 'package_id');
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id', 'subscriber_id');
    }

    public function newTariff(): BelongsTo
    {
        return $this->belongsTo(Tariff::class, 'new_tariff_id', 'tariff_id');
    }
}
