<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Carbon\Carbon;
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
        'mac_address',
        'vlan_id',
        'bandwidth_profile',
        'status',
        'expires_at',
        'grace_until',
        'vacation_until',
        'auto_pay_enabled',
        'pro_rata_balance',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'tariff_id' => 'integer',
            'vlan_id' => 'integer',
            'auto_pay_enabled' => 'boolean',
            'pro_rata_balance' => 'float',
            'expires_at' => 'datetime',
            'grace_until' => 'datetime',
            'vacation_until' => 'datetime',
            'created_at' => 'datetime',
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
}
