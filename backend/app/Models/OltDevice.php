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
 *
 * @deprecated Use canonical {@see Olt} (`olts` table + `OltResource`
 *             at `/admin/{tenant}/olts`). Kept temporarily for non-destructive
 *             migration compatibility with `2026_12_13_000001_create_olt_devices_table`.
 *
 * snmp_community and auth_secret are encrypted at rest via Casts.
 * They are never exposed in plain text in the UI.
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

    /**
     * Encrypted fields via Laravel Casts.
     * These are stored encrypted in the database and decrypted transparently
     * when accessed. Never stored or transmitted in plain text.
     */
    protected $fillable = [
        'olt_device_id',
        'tenant_id',
        'olt_id',
        'name',
        'vendor',
        'ip_address',
        'management_port',
        'auth_user',
        'snmp_community',
        'auth_secret',
        'status',
        'created_at',
    ];

    /**
     * Encrypted fields via Laravel Casts.
     * These are stored encrypted in the database and decrypted transparently
     * when accessed. Never stored or transmitted in plain text.
     */
    protected $casts = [
        'snmp_community' => 'encrypted',
        'auth_secret' => 'encrypted',
    ];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'tenant_id' => 'integer',
            'management_port' => 'integer',
            'created_at' => 'datetime',
            'snmp_community' => 'encrypted',
            'auth_secret' => 'encrypted',
        ]);
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    public function onuses(): HasMany
    {
        return $this->hasMany(Onu::class, 'olt_id', 'olt_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
