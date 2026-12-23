<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Multi-Vendor RADIUS VSA Profile
 * DB-backed replacement for hardcoded match() logic in MultiVendorVsaService
 */
class VendorProfile extends Model
{
    use HasFactory;

    protected $table = 'vendor_profiles';

    public $timestamps = true;

    protected $fillable = [
        'vendor_key',
        'vendor_name',
        'os_family',
        'auth_protocol',
        'acct_interim_support',
        'acct_interim_interval_default',
        'coa_rfc5176_support',
        'coa_port',
        'rate_limit_vsa_format',
        'rate_limit_vsa_mapping',
        'pppoe_support',
        'ipoe_support',
        'cgnat_log_format',
        'bng_capabilities',
        'dictionary_files',
        'vsa_attributes',
        'code_status',
        'hardware_lab_status',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'acct_interim_support' => 'boolean',
            'acct_interim_interval_default' => 'integer',
            'coa_rfc5176_support' => 'boolean',
            'coa_port' => 'integer',
            'pppoe_support' => 'boolean',
            'ipoe_support' => 'boolean',
            'rate_limit_vsa_mapping' => 'array',
            'bng_capabilities' => 'array',
            'dictionary_files' => 'array',
            'vsa_attributes' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Normalize vendor key to canonical form matching MultiVendorVsaService::normalizeVendorKey()
     */
    protected static function normalizeVendorKey(string $vendor): string
    {
        $vendor = strtolower(trim($vendor));

        return match ($vendor) {
            'mikrotik', 'routeros' => 'mikrotik',
            'cisco', 'cisco_ios', 'asr', 'ios-xe' => 'cisco_ios',
            'juniper', 'junos' => 'juniper',
            'huawei', 'huawei_vrp', 'vrp', 'me60' => 'huawei_vrp',
            'zte', 'zxros', 'zxr10' => 'zte',
            'nokia', 'nokia_sros', 'sros', '7750', 'sr' => 'nokia_sros',
            'accel_ppp', 'accel', 'radius', 'accel-ppp' => 'accel_ppp',
            'olt_tr069', 'olt', 'tr069', 'gpon', 'xgspon', 'xgs-pon' => 'olt_tr069',
            default => $vendor,
        };
    }

    /**
     * Boot the model, registering cache cleanup hooks
     */
    protected static function booted(): void
    {
        static::saved(function ($model) {
            $normalizedKey = static::normalizeVendorKey($model->vendor_key);
            Cache::forget('radius:vendor_profile:'.$normalizedKey);
        });

        static::deleted(function ($model) {
            $normalizedKey = static::normalizeVendorKey($model->vendor_key);
            Cache::forget('radius:vendor_profile:'.$normalizedKey);
        });
    }

    /**
     * Get the VSA attributes for RADIUS reply (Access-Accept)
     *
     * @return array<int, array{attribute: string, op: string, value: string}>
     */
    public function getReplyAttributes(string $rateLimit, string $pool = 'pppoe_active_pool'): array
    {
        $vsaAttributes = $this->vsa_attributes ?? [];
        $replyAttrs = $vsaAttributes['reply'] ?? [];

        // Parse rate string for vendor-specific formatting
        [$downStr, $upStr] = explode('/', $rateLimit);
        $downBps = $this->parseRateToBps($downStr);
        $upBps = $this->parseRateToBps($upStr);
        $downKbps = $downBps / 1000;
        $upKbps = $upBps / 1000;

        $attributes = [];
        if ($replyAttrs) {
            foreach ($replyAttrs as $attr) {
                $value = $attr['value'] ?? '';
                $value = str_replace(
                    ['{down_bps}', '{up_bps}', '{down_kbps}', '{up_kbps}', '{down_str}', '{up_str}', '{rate_limit}', '{pool}'],
                    [(string) $downBps, (string) $upBps, (string) $downKbps, (string) $upKbps, (string) $downStr, (string) $upStr, (string) $rateLimit, (string) $pool],
                    $value
                );
                $attributes[] = [
                    'attribute' => $attr['attribute'],
                    'op' => $attr['op'] ?? ':=',
                    'value' => $value,
                ];
            }
        }

        return $attributes;
    }

    /**
     * Get the VSA attributes for CoA/PoD requests
     *
     * @return array<int, array{attribute: string, op: string, value: string}>
     */
    public function getCoaAttributes(string $rateLimit): array
    {
        $vsaAttributes = $this->vsa_attributes ?? [];
        $coaAttrs = $vsaAttributes['coa'] ?? [];

        [$downStr, $upStr] = explode('/', $rateLimit);
        $downBps = $this->parseRateToBps($downStr);
        $upBps = $this->parseRateToBps($upStr);
        $downKbps = $downBps / 1000;
        $upKbps = $upBps / 1000;

        $attributes = [];
        if ($coaAttrs) {
            foreach ($coaAttrs as $attr) {
                $value = $attr['value'] ?? '';
                $value = str_replace(
                    ['{down_bps}', '{up_bps}', '{down_kbps}', '{up_kbps}', '{down_str}', '{up_str}', '{rate_limit}'],
                    [(string) $downBps, (string) $upBps, (string) $downKbps, (string) $upKbps, (string) $downStr, (string) $upStr, (string) $rateLimit],
                    $value
                );
                $attributes[] = [
                    'attribute' => $attr['attribute'],
                    'op' => $attr['op'] ?? ':=',
                    'value' => $value,
                ];
            }
        }

        return $attributes;
    }

    /**
     * Get the FreeRADIUS dictionary files for this vendor
     *
     * @return array<string>
     */
    public function getDictionaryFiles(): array
    {
        return (array) ($this->dictionary_files ?? ['dictionary']);
    }

    /**
     * Get the default interim accounting interval for this vendor
     */
    public function getDefaultInterimInterval(): int
    {
        return $this->acct_interim_interval_default ?? 900;
    }

    /**
     * Get the CoA port for this vendor
     */
    public function getCoaPort(): int
    {
        return $this->coa_port ?? 3799;
    }

    /**
     * Check if vendor supports RFC 5176 CoA
     */
    public function supportsCoa(): bool
    {
        return $this->coa_rfc5176_support ?? true;
    }

    /**
     * Get BNG capabilities
     *
     * @return array<string>
     */
    public function getBngCapabilities(): array
    {
        return (array) ($this->bng_capabilities ?? []);
    }

    /**
     * Parse rate string to bits per second
     */
    protected function parseRateToBps(string $rate): int
    {
        $rate = strtoupper(trim($rate));
        if (str_ends_with($rate, 'M')) {
            return ((int) substr($rate, 0, -1)) * 1_000_000;
        }
        if (str_ends_with($rate, 'K')) {
            return ((int) substr($rate, 0, -1)) * 1_000;
        }

        return (int) $rate;
    }

    /**
     * Scope for active profiles
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Find profile by vendor key (with caching)
     */
    public static function findByVendorKey(string $vendorKey): ?self
    {
        return static::query()
            ->active()
            ->where('vendor_key', $vendorKey)
            ->first();
    }

    /**
     * Find profile by vendor key with fallback
     */
    public static function findByVendorKeyOrFail(string $vendorKey): self
    {
        $profile = static::findByVendorKey($vendorKey);
        if ($profile === null) {
            // Fallback to mikrotik as default
            $profile = static::findByVendorKey('mikrotik');
        }
        if ($profile === null) {
            throw new \InvalidArgumentException("No vendor profile found for {$vendorKey} and no fallback available");
        }

        return $profile;
    }
}
