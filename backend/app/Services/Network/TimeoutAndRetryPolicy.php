<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Models\Nas;

/**
 * TimeoutAndRetryPolicy - Per-vendor timeout and retry configuration
 * Loaded from nas.driver_config with sensible vendor defaults
 */
final class TimeoutAndRetryPolicy
{
    public function __construct(
        public readonly int $coaTimeout,
        public readonly int $coaRetries,
        public readonly int $sshTimeout,
        public readonly int $apiTimeout,
        public readonly int $netconfTimeout,
        public readonly int $tr069Timeout,
        public readonly bool $enableFallback,
    ) {}

    /**
     * Create policy from NAS model (reads from driver_config with vendor defaults)
     */
    public static function fromNas(Nas $nas): self
    {
        $config = $nas->getDriverConfig();

        return new self(
            coaTimeout: (int) ($config['coa_timeout'] ?? 2),
            coaRetries: (int) ($config['coa_retries'] ?? 2),
            sshTimeout: (int) ($config['ssh_timeout'] ?? 10),
            apiTimeout: (int) ($config['api_timeout'] ?? 10),
            netconfTimeout: (int) ($config['netconf_timeout'] ?? 15),
            tr069Timeout: (int) ($config['tr069_timeout'] ?? 15),
            enableFallback: (bool) ($config['enable_fallback'] ?? true),
        );
    }

    /**
     * Create policy from raw config array
     */
    public static function fromArray(array $config): self
    {
        return new self(
            coaTimeout: (int) ($config['coa_timeout'] ?? 2),
            coaRetries: (int) ($config['coa_retries'] ?? 2),
            sshTimeout: (int) ($config['ssh_timeout'] ?? 10),
            apiTimeout: (int) ($config['api_timeout'] ?? 10),
            netconfTimeout: (int) ($config['netconf_timeout'] ?? 15),
            tr069Timeout: (int) ($config['tr069_timeout'] ?? 15),
            enableFallback: (bool) ($config['enable_fallback'] ?? true),
        );
    }

    /**
     * Get timeout for specific operation type
     */
    public function getTimeout(string $operation): int
    {
        return match ($operation) {
            'coa', 'pod' => $this->coaTimeout,
            'ssh' => $this->sshTimeout,
            'api' => $this->apiTimeout,
            'netconf' => $this->netconfTimeout,
            'tr069' => $this->tr069Timeout,
            default => 5,
        };
    }

    /**
     * Get retry count for specific operation type
     */
    public function getRetries(string $operation): int
    {
        return match ($operation) {
            'coa', 'pod' => $this->coaRetries,
            default => 2,
        };
    }

    /**
     * Get vendor-specific defaults
     */
    public static function getVendorDefaults(string $vendor): array
    {
        return match (strtolower($vendor)) {
            'mikrotik', 'routeros' => [
                'coa_timeout' => 2,
                'coa_retries' => 2,
                'api_timeout' => 10,
                'api_port' => 8728,
                'api_use_tls' => true,
                'enable_fallback' => true,
            ],
            'cisco', 'cisco_ios', 'asr' => [
                'coa_timeout' => 3,
                'coa_retries' => 2,
                'ssh_timeout' => 10,
                'ssh_port' => 22,
                'netconf_port' => 830,
                'netconf_timeout' => 15,
                'enable_fallback' => true,
            ],
            'huawei', 'huawei_vrp' => [
                'coa_timeout' => 3,
                'coa_retries' => 2,
                'ssh_timeout' => 10,
                'ssh_port' => 22,
                'netconf_port' => 830,
                'netconf_timeout' => 15,
                'enable_fallback' => true,
            ],
            'juniper', 'junos' => [
                'coa_timeout' => 3,
                'coa_retries' => 2,
                'ssh_timeout' => 10,
                'ssh_port' => 22,
                'netconf_port' => 830,
                'netconf_timeout' => 15,
                'enable_fallback' => true,
            ],
            'accel_ppp', 'accel', 'radius' => [
                'coa_timeout' => 2,
                'coa_retries' => 3,
                'ssh_timeout' => 10,
                'ssh_port' => 22,
                'enable_fallback' => true,
            ],
            'olt_tr069', 'olt', 'tr069', 'gpon', 'xgspon' => [
                'coa_timeout' => 5,
                'coa_retries' => 2,
                'tr069_timeout' => 15,
                'tr069_port' => 7557,
                'ssh_timeout' => 15,
                'ssh_port' => 22,
                'enable_fallback' => true,
            ],
            default => [
                'coa_timeout' => 2,
                'coa_retries' => 2,
                'enable_fallback' => true,
            ],
        };
    }
}
