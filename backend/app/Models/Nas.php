<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 6: Multi-Tenant Scoped NAS Router Model
 * Phase 2: Multi-vendor support with vendor_type, firmware_family, driver_config
 *
 * @property string $nasname
 * @property string $shortname
 * @property string $type
 * @property int $ports
 * @property string $secret
 * @property int $coa_port
 * @property string $description
 * @property string $server
 * @property int $tenant_id
 * @property string $vendor
 * @property string $vendor_type
 * @property string $firmware_family
 * @property string $transport_protocol
 * @property int $ssh_port
 * @property int $netconf_port
 * @property string $api_host
 * @property int $api_port
 * @property string $api_username
 * @property string $api_password_encrypted
 * @property bool $api_use_tls
 * @property array $capabilities
 * @property array $driver_config
 */
class Nas extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $table = 'nas';

    public $timestamps = false;

    protected $fillable = [
        'nasname',
        'shortname',
        'type',
        'ports',
        'secret',
        'coa_port',
        'description',
        'server',
        'tenant_id',
        'vendor',
        'vendor_type',
        'firmware_family',
        'transport_protocol',
        'ssh_port',
        'netconf_port',
        'api_host',
        'api_port',
        'api_username',
        'api_password_encrypted',
        'api_use_tls',
        'capabilities',
        'driver_config',
    ];

    /**
     * P2-03: Never serialize RADIUS secrets or API credentials.
     *
     * @var list<string>
     */
    protected $hidden = [
        'secret',
        'api_password_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'ports' => 'integer',
            'coa_port' => 'integer',
            'tenant_id' => 'integer',
            'ssh_port' => 'integer',
            'netconf_port' => 'integer',
            'api_port' => 'integer',
            'api_use_tls' => 'boolean',
            'capabilities' => 'array',
            'driver_config' => 'array',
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

    /**
     * Get the vendor type for driver resolution (falls back to legacy vendor column)
     */
    public function getDriverVendorType(): string
    {
        return $this->vendor_type ?? $this->vendor ?? 'mikrotik';
    }

    /**
     * Get driver config with sensible defaults per vendor
     */
    public function getDriverConfig(): array
    {
        $defaults = $this->getDefaultDriverConfig();
        $custom = (array) ($this->driver_config ?? []);

        return array_merge($defaults, $custom);
    }

    /**
     * Default driver configuration per vendor
     */
    protected function getDefaultDriverConfig(): array
    {
        $vendor = $this->getDriverVendorType();

        return match ($vendor) {
            'mikrotik', 'routeros' => [
                'coa_timeout' => 2,
                'coa_retries' => 2,
                'api_timeout' => 10,
                'api_port' => 8728,
                'api_use_tls' => true,
            ],
            'cisco', 'cisco_ios', 'asr' => [
                'coa_timeout' => 3,
                'coa_retries' => 2,
                'ssh_timeout' => 10,
                'ssh_port' => 22,
                'netconf_port' => 830,
            ],
            'huawei', 'huawei_vrp' => [
                'coa_timeout' => 3,
                'coa_retries' => 2,
                'ssh_timeout' => 10,
                'ssh_port' => 22,
                'netconf_port' => 830,
            ],
            'juniper', 'junos' => [
                'coa_timeout' => 3,
                'coa_retries' => 2,
                'ssh_timeout' => 10,
                'ssh_port' => 22,
                'netconf_port' => 830,
            ],
            'accel_ppp', 'accel', 'radius' => [
                'coa_timeout' => 2,
                'coa_retries' => 3,
                'ssh_timeout' => 10,
                'ssh_port' => 22,
            ],
            'olt_tr069', 'olt', 'tr069', 'gpon', 'xgspon' => [
                'coa_timeout' => 5,
                'coa_retries' => 2,
                'tr069_timeout' => 15,
                'tr069_port' => 7557,
                'ssh_timeout' => 15,
                'ssh_port' => 22,
            ],
            default => [
                'coa_timeout' => 2,
                'coa_retries' => 2,
            ],
        };
    }
}
