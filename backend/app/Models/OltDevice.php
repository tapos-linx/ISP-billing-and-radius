<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * P0-10: Optical Line Device (OltDevice) Model
 */
class OltDevice extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'olt_devices';

    protected $primaryKey = 'olt_device_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'olt_device_id',
        'tenant_id',
        'olt_id',
        'name',
        'vendor',
        'ip_address',
        'snmp_community',
        'management_port',
        'auth_user',
        'auth_secret',
        'status',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'management_port' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function onus(): HasMany
    {
        return $this->hasMany(Onu::class, 'olt_id', 'olt_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
