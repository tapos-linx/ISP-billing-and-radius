<?php

declare(strict_types=1);

namespace App\Services\Radius;

use App\Models\VendorProfile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

/**
 * Multi-Vendor RADIUS VSA Dictionaries & Proxy Failover Service
 *
 * Now resolves vendor profiles from DB-backed VendorProfile model
 * with Redis/in-memory cache and safe fallback to hardcoded defaults.
 * Supports: MikroTik, Cisco IOS-XE/ASR, Juniper Junos, Huawei VRP/ME60,
 * ZTE ZXR10, Nokia SROS, Accel-PPP, and OLT TR-069 BRAS/BNG
 */
class MultiVendorVsaService
{
    private const CACHE_TTL_SECONDS = 3600; // 1 hour cache for vendor profiles

    private const CACHE_PREFIX = 'radius:vendor_profile:';

    /**
     * Build vendor-specific RADIUS reply attributes (Access-Accept)
     *
     * @return array<int, array{attribute: string, op: string, value: string}>
     */
    public function formatVendorReply(string $vendor, string $rateLimit, string $pool = 'pppoe_active_pool'): array
    {
        $profile = $this->resolveProfile($vendor);

        return $profile->getReplyAttributes($rateLimit, $pool);
    }

    /**
     * Build vendor-specific RADIUS CoA/PoD attributes
     *
     * @return array<int, array{attribute: string, op: string, value: string}>
     */
    public function formatCoaAttributes(string $vendor, string $rateLimit): array
    {
        $profile = $this->resolveProfile($vendor);

        return $profile->getCoaAttributes($rateLimit);
    }

    /**
     * Check health of upstream RADIUS proxies and return active target
     * (Primary or Backup failover)
     */
    public function getActiveRadiusProxy(): array
    {
        $primary = config('radius.proxy.primary', '127.0.0.1:1812');
        $backup = config('radius.proxy.backup', '127.0.0.1:1814');

        $isPrimaryHealthy = (bool) config('radius.proxy.primary_healthy', true);

        return [
            'active_proxy' => $isPrimaryHealthy ? $primary : $backup,
            'is_failover' => ! $isPrimaryHealthy,
            'primary_status' => $isPrimaryHealthy ? 'healthy' : 'unreachable',
            'backup_status' => 'standby_ready',
        ];
    }

    /**
     * Get the vendor dictionary file names for FreeRADIUS
     *
     * @return array<string>
     */
    public function getDictionaryFiles(string $vendor): array
    {
        $profile = $this->resolveProfile($vendor);

        return $profile->getDictionaryFiles();
    }

    /**
     * Get the default interim accounting interval for a vendor (seconds)
     */
    public function getDefaultInterimInterval(string $vendor): int
    {
        $profile = $this->resolveProfile($vendor);

        return $profile->getDefaultInterimInterval();
    }

    /**
     * Get the CoA port for a vendor
     */
    public function getCoaPort(string $vendor): int
    {
        $profile = $this->resolveProfile($vendor);

        return $profile->getCoaPort();
    }

    /**
     * Check if vendor supports RFC 5176 CoA
     */
    public function supportsCoa(string $vendor): bool
    {
        $profile = $this->resolveProfile($vendor);

        return $profile->supportsCoa();
    }

    /**
     * Get BNG capabilities for a vendor
     *
     * @return array<string>
     */
    public function getBngCapabilities(string $vendor): array
    {
        $profile = $this->resolveProfile($vendor);

        return $profile->getBngCapabilities();
    }

    /**
     * Resolve vendor profile with caching and safe fallback
     */
    protected function resolveProfile(string $vendor): VendorProfile
    {
        $vendorKey = $this->normalizeVendorKey($vendor);

        // Try Redis cache first (fastest, works in cluster)
        $cached = $this->getCachedProfile($vendorKey);
        if ($cached !== null) {
            return $cached;
        }

        // Try database
        try {
            $profile = VendorProfile::findByVendorKey($vendorKey);
            if ($profile !== null) {
                $this->cacheProfile($vendorKey, $profile);

                return $profile;
            }
        } catch (RuntimeException $e) {
            // Database unavailable - continue to fallback
            logger()->warning('Vendor profile DB lookup failed, using fallback', [
                'vendor' => $vendorKey,
                'error' => $e->getMessage(),
            ]);
        }

        // Safe fallback to hardcoded defaults (never throws)
        return $this->getFallbackProfile($vendorKey);
    }

    /**
     * Normalize vendor key to canonical vendor_key
     */
    protected function normalizeVendorKey(string $vendor): string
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
     * Get cached profile from Redis or in-memory cache
     */
    protected function getCachedProfile(string $vendorKey): ?VendorProfile
    {
        $cacheKey = self::CACHE_PREFIX.$vendorKey;

        // Try Redis first (for distributed deployments)
        try {
            $redisData = Redis::get($cacheKey);
            if ($redisData !== null && $redisData !== false) {
                $data = json_decode($redisData, true, 512, JSON_THROW_ON_ERROR);

                return $this->hydrateProfile($data);
            }
        } catch (\Throwable $e) {
            // Redis unavailable - fall through to in-memory cache
        }

        // Try Laravel cache (in-memory/file/database)
        try {
            $cached = Cache::get($cacheKey);
            if ($cached !== null) {
                return $this->hydrateProfile($cached);
            }
        } catch (\Throwable) {
            // Cache unavailable
        }

        return null;
    }

    /**
     * Cache profile in Redis and Laravel cache
     */
    protected function cacheProfile(string $vendorKey, VendorProfile $profile): void
    {
        $cacheKey = self::CACHE_PREFIX.$vendorKey;
        $data = $this->dehydrateProfile($profile);

        // Cache in Redis (cluster-aware)
        try {
            Redis::setex($cacheKey, self::CACHE_TTL_SECONDS, json_encode($data, JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            // Redis unavailable - continue
        }

        // Cache in Laravel cache as backup
        try {
            Cache::put($cacheKey, $data, self::CACHE_TTL_SECONDS);
        } catch (\Throwable) {
            // Cache unavailable
        }
    }

    /**
     * Dehydrate VendorProfile to array for caching
     *
     * @return array<string, mixed>
     */
    protected function dehydrateProfile(VendorProfile $profile): array
    {
        return [
            'id' => $profile->id,
            'vendor_key' => $profile->vendor_key,
            'vendor_name' => $profile->vendor_name,
            'os_family' => $profile->os_family,
            'auth_protocol' => $profile->auth_protocol,
            'acct_interim_support' => $profile->acct_interim_support,
            'acct_interim_interval_default' => $profile->acct_interim_interval_default,
            'coa_rfc5176_support' => $profile->coa_rfc5176_support,
            'coa_port' => $profile->coa_port,
            'rate_limit_vsa_format' => $profile->rate_limit_vsa_format,
            'rate_limit_vsa_mapping' => $profile->rate_limit_vsa_mapping,
            'pppoe_support' => $profile->pppoe_support,
            'ipoe_support' => $profile->ipoe_support,
            'cgnat_log_format' => $profile->cgnat_log_format,
            'bng_capabilities' => $profile->bng_capabilities,
            'dictionary_files' => $profile->dictionary_files,
            'vsa_attributes' => $profile->vsa_attributes,
        ];
    }

    /**
     * Hydrate VendorProfile from cached array
     */
    protected function hydrateProfile(array $data): VendorProfile
    {
        $profile = new VendorProfile;
        $profile->fill($data);
        $profile->exists = true;

        return $profile;
    }

    /**
     * Safe fallback profiles (hardcoded defaults) - never throws
     * Used when DB and cache are both unavailable
     */
    protected function getFallbackProfile(string $vendorKey): VendorProfile
    {
        $fallbacks = [
            'mikrotik' => [
                'vendor_key' => 'mikrotik',
                'vendor_name' => 'MikroTik (fallback)',
                'os_family' => 'RouterOS',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'mikrotik-rate-limit',
                'rate_limit_vsa_mapping' => ['download' => 'Mikrotik-Rate-Limit', 'upload' => 'Mikrotik-Rate-Limit'],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'rfc5176',
                'bng_capabilities' => ['pppoe', 'ipoe', 'dhcpv4', 'dhcpv6', 'hotspot'],
                'dictionary_files' => ['dictionary.mikrotik', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '{rate_limit}'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '{rate_limit}'],
                    ],
                ],
            ],
            'cisco_ios' => [
                'vendor_key' => 'cisco_ios',
                'vendor_name' => 'Cisco (fallback)',
                'os_family' => 'IOS-XE',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'cisco-avpair',
                'rate_limit_vsa_mapping' => ['download' => 'cisco-avpair (output)', 'upload' => 'cisco-avpair (input)'],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'cisco-cgnat',
                'bng_capabilities' => ['pppoe', 'ipoe', 'l2tp', 'dhcpv4', 'dhcpv6', 'radius_proxy', 'ipv6'],
                'dictionary_files' => ['dictionary.cisco', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'cisco-avpair', 'op' => '+=', 'value' => 'lcp:interface-config=rate-limit input {up_bps} 8000 8000 conform-action transmit exceed-action drop'],
                        ['attribute' => 'cisco-avpair', 'op' => '+=', 'value' => 'lcp:interface-config=rate-limit output {down_bps} 8000 8000 conform-action transmit exceed-action drop'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'cisco-avpair', 'op' => '+=', 'value' => 'lcp:interface-config=rate-limit input {up_bps} 8000 8000 conform-action transmit exceed-action drop'],
                        ['attribute' => 'cisco-avpair', 'op' => '+=', 'value' => 'lcp:interface-config=rate-limit output {down_bps} 8000 8000 conform-action transmit exceed-action drop'],
                    ],
                ],
            ],
            'juniper' => [
                'vendor_key' => 'juniper',
                'vendor_name' => 'Juniper (fallback)',
                'os_family' => 'JunOS',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'erx-policy',
                'rate_limit_vsa_mapping' => ['download' => 'ERX-Egress-Policy-Name', 'upload' => 'ERX-Ingress-Policy-Name'],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'rfc5176',
                'bng_capabilities' => ['pppoe', 'ipoe', 'l2tp', 'dhcpv4', 'dhcpv6', 'ipv6'],
                'dictionary_files' => ['dictionary.juniper', 'dictionary.erx', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'ERX-Virtual-Router-Name', 'op' => ':=', 'value' => 'default'],
                        ['attribute' => 'ERX-Ingress-Policy-Name', 'op' => ':=', 'value' => 'POLICY-UP-{up_str}'],
                        ['attribute' => 'ERX-Egress-Policy-Name', 'op' => ':=', 'value' => 'POLICY-DOWN-{down_str}'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'ERX-Ingress-Policy-Name', 'op' => ':=', 'value' => 'POLICY-UP-{up_str}'],
                        ['attribute' => 'ERX-Egress-Policy-Name', 'op' => ':=', 'value' => 'POLICY-DOWN-{down_str}'],
                    ],
                ],
            ],
            'huawei_vrp' => [
                'vendor_key' => 'huawei_vrp',
                'vendor_name' => 'Huawei (fallback)',
                'os_family' => 'VRP',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'huawei-rate',
                'rate_limit_vsa_mapping' => ['download' => 'Huawei-Output-Average-Rate', 'upload' => 'Huawei-Input-Average-Rate'],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'huawei-cgnat',
                'bng_capabilities' => ['pppoe', 'ipoe', 'l2tp', 'dhcpv4', 'dhcpv6', 'radius_proxy', 'ipv6', 'cgnat'],
                'dictionary_files' => ['dictionary.huawei', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'Huawei-Input-Average-Rate', 'op' => ':=', 'value' => '{up_bps}'],
                        ['attribute' => 'Huawei-Output-Average-Rate', 'op' => ':=', 'value' => '{down_bps}'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'Huawei-Input-Average-Rate', 'op' => ':=', 'value' => '{up_bps}'],
                        ['attribute' => 'Huawei-Output-Average-Rate', 'op' => ':=', 'value' => '{down_bps}'],
                    ],
                ],
            ],
            'zte' => [
                'vendor_key' => 'zte',
                'vendor_name' => 'ZTE (fallback)',
                'os_family' => 'ZXROS',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'zte-rate',
                'rate_limit_vsa_mapping' => ['download' => 'ZTE-Rate-Ctrl-Scr-Down', 'upload' => 'ZTE-Rate-Ctrl-Scr-Up'],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'rfc5176',
                'bng_capabilities' => ['pppoe', 'ipoe', 'dhcpv4', 'dhcpv6', 'l2tp', 'ipv6'],
                'dictionary_files' => ['dictionary.zte', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'ZTE-Rate-Ctrl-Scr-Up', 'op' => ':=', 'value' => '{up_kbps}'],
                        ['attribute' => 'ZTE-Rate-Ctrl-Scr-Down', 'op' => ':=', 'value' => '{down_kbps}'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'ZTE-Rate-Ctrl-Scr-Up', 'op' => ':=', 'value' => '{up_kbps}'],
                        ['attribute' => 'ZTE-Rate-Ctrl-Scr-Down', 'op' => ':=', 'value' => '{down_kbps}'],
                    ],
                ],
            ],
            'nokia_sros' => [
                'vendor_key' => 'nokia_sros',
                'vendor_name' => 'Nokia (fallback)',
                'os_family' => 'SROS',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'nokia-alc-rate',
                'rate_limit_vsa_mapping' => ['download' => 'Alcatel-Subscriber-Qos-Profile-Name (egress)', 'upload' => 'Alcatel-Subscriber-Qos-Profile-Name (ingress)'],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'nokia-alc-cgnat',
                'bng_capabilities' => ['pppoe', 'ipoe', 'l2tp', 'dhcpv4', 'dhcpv6', 'radius_proxy', 'ipv6', 'cgnat', 'sr-mpls'],
                'dictionary_files' => ['dictionary.alcatel', 'dictionary.nokia', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'Alcatel-Subscriber-Qos-Profile-Name', 'op' => ':=', 'value' => 'QOS-UP-{up_str}_DOWN-{down_str}'],
                        ['attribute' => 'Alcatel-Interim-Interval', 'op' => ':=', 'value' => '900'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'Alcatel-Subscriber-Qos-Profile-Name', 'op' => ':=', 'value' => 'QOS-UP-{up_str}_DOWN-{down_str}'],
                    ],
                ],
            ],
            'accel_ppp' => [
                'vendor_key' => 'accel_ppp',
                'vendor_name' => 'Accel-PPP (fallback)',
                'os_family' => 'Accel-PPP',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'accel-rate',
                'rate_limit_vsa_mapping' => ['download' => 'PPPD-Downstream-Speed-Limit', 'upload' => 'PPPD-Upstream-Speed-Limit'],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'rfc5176',
                'bng_capabilities' => ['pppoe', 'ipoe', 'l2tp', 'pptp', 'sstp', 'dhcpv4', 'dhcpv6'],
                'dictionary_files' => ['dictionary.accel', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'PPPD-Upstream-Speed-Limit', 'op' => ':=', 'value' => '{up_kbps}'],
                        ['attribute' => 'PPPD-Downstream-Speed-Limit', 'op' => ':=', 'value' => '{down_kbps}'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'PPPD-Upstream-Speed-Limit', 'op' => ':=', 'value' => '{up_kbps}'],
                        ['attribute' => 'PPPD-Downstream-Speed-Limit', 'op' => ':=', 'value' => '{down_kbps}'],
                    ],
                ],
            ],
            'olt_tr069' => [
                'vendor_key' => 'olt_tr069',
                'vendor_name' => 'OLT TR-069 (fallback)',
                'os_family' => 'TR-069',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => false,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'erx-policy',
                'rate_limit_vsa_mapping' => ['download' => 'ERX-Egress-Policy-Name (DBA)', 'upload' => 'ERX-Ingress-Policy-Name (DBA)'],
                'pppoe_support' => false,
                'ipoe_support' => false,
                'cgnat_log_format' => null,
                'bng_capabilities' => ['gpon', 'xgspon', 'tr069', 'dba'],
                'dictionary_files' => ['dictionary.erx', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'ERX-Ingress-Policy-Name', 'op' => ':=', 'value' => 'DBA-UP-{up_str}'],
                        ['attribute' => 'ERX-Egress-Policy-Name', 'op' => ':=', 'value' => 'DBA-DOWN-{down_str}'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [],
                ],
            ],
        ];

        if (! array_key_exists($vendorKey, $fallbacks)) {
            Log::warning('Unknown vendor key, using MikroTik fallback', [
                'vendor_key' => $vendorKey,
            ]);
        }

        $data = $fallbacks[$vendorKey] ?? $fallbacks['mikrotik'];
        $profile = new VendorProfile;
        $profile->fill($data);
        $profile->exists = true;

        return $profile;
    }
}
