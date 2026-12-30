<?php

declare(strict_types=1);

namespace App\Services\Olt;

use Carbon\Carbon;
use InvalidArgumentException;

/**
 * SPEC-04: Multi-vendor OLT/ONU SNMP trap & poll payload normalizer.
 *
 * Supports VSOL, BDCOM, C-Data, Huawei, and ZTE deterministically offline.
 * Fails closed on unsupported vendor or missing serial number and strips
 * any credential/SNMP community keys before persistence or response output.
 */
final class OltTelemetryNormalizer
{
    /** @var list<string> */
    public const SUPPORTED_VENDORS = ['vsol', 'bdcom', 'cdata', 'huawei', 'zte'];

    /** @var list<string> */
    private const REDACTED_KEYS = ['community', 'snmp_community', 'password', 'secret', 'token', 'auth_key', 'priv_key'];

    /** @var array<string, array<int|string, string>> */
    private const DOWN_CAUSE_MAP = [
        'vsol' => [
            'dying-gasp' => 'dying_gasp',
            'dyinggasp' => 'dying_gasp',
            'power-off' => 'dying_gasp',
            'los' => 'los',
            'losi' => 'los',
            'wire-down' => 'los',
            'lof' => 'lof',
        ],
        'bdcom' => [
            'dying-gasp' => 'dying_gasp',
            'power-off' => 'dying_gasp',
            '2' => 'dying_gasp',
            'los' => 'los',
            'wire-down' => 'los',
            '1' => 'los',
            'lof' => 'lof',
        ],
        'cdata' => [
            'dyinggasp' => 'dying_gasp',
            'dying-gasp' => 'dying_gasp',
            'power-down' => 'dying_gasp',
            'los' => 'los',
            'fiber-cut' => 'los',
            'lof' => 'lof',
        ],
        'huawei' => [
            'dying-gasp' => 'dying_gasp',
            '13' => 'dying_gasp',
            'los' => 'los',
            'losi' => 'los',
            '1' => 'los',
            '2' => 'los',
            'lofi' => 'lof',
        ],
        'zte' => [
            'dyinggasp' => 'dying_gasp',
            'dying-gasp' => 'dying_gasp',
            'poweroff' => 'dying_gasp',
            'los' => 'los',
            'losi' => 'los',
            'lof' => 'lof',
        ],
    ];

    /**
     * @param  array<string, mixed>  $rawPayload
     * @return array{
     *   vendor: string,
     *   olt_id: int|null,
     *   onu_id: int|null,
     *   serial_number: string,
     *   pon_port: string|null,
     *   rx_power_dbm: string|null,
     *   tx_power_dbm: string|null,
     *   temperature_c: string|null,
     *   last_down_cause: string|null,
     *   raw_down_cause: string|null,
     *   status: string,
     *   observed_at: string
     * }
     */
    public function normalize(string $vendor, array $rawPayload): array
    {
        $normalizedVendor = strtolower(trim($vendor));
        if (! in_array($normalizedVendor, self::SUPPORTED_VENDORS, true)) {
            throw new InvalidArgumentException("Unsupported OLT vendor '{$vendor}'.");
        }

        // Strip any SNMP community strings or secrets immediately.
        $safe = $this->stripSensitiveKeys($rawPayload);

        $serial = $this->extractFirstString($safe, ['serial_number', 'onu_serial', 'sn', 'ont_sn', 'mac']);
        if ($serial === null || $serial === '') {
            throw new InvalidArgumentException("Telemetry payload for vendor '{$normalizedVendor}' is missing serial_number.");
        }
        if (mb_strlen($serial, 'UTF-8') > 64) {
            throw new InvalidArgumentException('serial_number must not exceed 64 characters.');
        }

        $ponPort = $this->extractFirstString($safe, ['pon_port', 'port', 'interface']);
        if ($ponPort !== null && mb_strlen($ponPort, 'UTF-8') > 32) {
            throw new InvalidArgumentException('pon_port must not exceed 32 characters.');
        }

        $rawCause = $this->extractFirstString($safe, ['last_down_cause', 'down_cause', 'dereg_reason', 'alarm_code', 'trap_cause']);
        if ($rawCause !== null && mb_strlen($rawCause, 'UTF-8') > 64) {
            throw new InvalidArgumentException('last_down_cause must not exceed 64 characters.');
        }
        $canonicalCause = $this->normalizeDownCause($normalizedVendor, $rawCause);

        $rxPower = $this->normalizeDecimalNullable($safe['rx_power_dbm'] ?? $safe['rx_power'] ?? $safe['optical_rx'] ?? null);
        $txPower = $this->normalizeDecimalNullable($safe['tx_power_dbm'] ?? $safe['tx_power'] ?? $safe['optical_tx'] ?? null);
        $tempC = $this->normalizeDecimalNullable($safe['temperature_c'] ?? $safe['temp_c'] ?? $safe['temperature'] ?? null);

        $statusRaw = strtolower((string) ($safe['status'] ?? $safe['onu_status'] ?? ($canonicalCause !== null ? 'offline' : 'online')));
        $status = in_array($statusRaw, ['online', 'offline', 'degraded', 'los', 'power_off'], true) ? $statusRaw : 'offline';

        // [19.2] Normalize all timestamps with timezone offsets to UTC instead of stripping the offset.
        $observedRaw = $this->extractFirstString($safe, ['observed_at', 'timestamp']);
        $observedAt = $observedRaw !== null
            ? Carbon::parse($observedRaw)->utc()->toDateTimeString()
            : Carbon::now()->utc()->toDateTimeString();

        return [
            'vendor' => $normalizedVendor,
            'olt_id' => isset($safe['olt_id']) && is_numeric($safe['olt_id']) ? (int) $safe['olt_id'] : null,
            'onu_id' => isset($safe['onu_id']) && is_numeric($safe['onu_id']) ? (int) $safe['onu_id'] : null,
            'serial_number' => strtoupper($serial),
            'pon_port' => $ponPort,
            'rx_power_dbm' => $rxPower,
            'tx_power_dbm' => $txPower,
            'temperature_c' => $tempC,
            'last_down_cause' => $canonicalCause,
            'raw_down_cause' => $rawCause,
            'status' => $status,
            'observed_at' => $observedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function stripSensitiveKeys(array $payload): array
    {
        $clean = [];
        foreach ($payload as $key => $value) {
            if (in_array(strtolower((string) $key), self::REDACTED_KEYS, true)) {
                continue;
            }
            $clean[$key] = $value;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $keys
     */
    private function extractFirstString(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($payload[$key]) && is_scalar($payload[$key])) {
                $val = trim((string) $payload[$key]);
                if ($val !== '') {
                    return $val;
                }
            }
        }

        return null;
    }

    private function normalizeDownCause(string $vendor, ?string $rawCause): ?string
    {
        if ($rawCause === null) {
            return null;
        }

        $lookup = strtolower(trim($rawCause));
        if ($lookup === '' || $lookup === 'none') {
            return null;
        }

        // [19.3] Recognize canonical cause names across all vendors.
        if (in_array($lookup, ['dying_gasp', 'power_off', 'los', 'lof', 'link_down'], true)) {
            return $lookup;
        }

        // [19.4] Unrecognized causes map to 'unknown' (never default to 'link_down' / fiber_cut).
        return self::DOWN_CAUSE_MAP[$vendor][$lookup] ?? 'unknown';
    }

    private function normalizeDecimalNullable(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $str = trim((string) $value);
        // [19.5] Reject scientific/exponent notation (e.g. '-2e1') before calling bcadd().
        if (! is_numeric($str) || preg_match('/^[+-]?\d+(?:\.\d+)?$/', $str) !== 1) {
            throw new InvalidArgumentException("Invalid decimal telemetry reading '{$str}'.");
        }

        return bcadd($str, '0', 2);
    }
}
