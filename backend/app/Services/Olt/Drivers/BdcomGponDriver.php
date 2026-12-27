<?php

declare(strict_types=1);

namespace App\Services\Olt\Drivers;

use App\Models\Olt;
use App\Models\Onu;
use App\Services\Olt\OltDriverInterface;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * P2-02: BDCOM GPON OLT Driver (P3310 / P3310B / OLT series).
 *
 * Simulated / log-only driver: every method returns a deterministic simulated
 * result and writes to the application log. No socket, SSH, Telnet, or
 * TR-069 connection is ever opened. Live access is gated behind
 * network.dry_run / MIKROTIK_MOCK_MODE (default true), so the driver is
 * safe to run in test/CI against zero live devices.
 *
 * @return array{success: bool, onu_index: int, pon_port: string, serial_number: string, vlan_id: int, status: string} The ONU provisioning result.
 * @return array{rx_power_dbm: float, tx_power_dbm: float, distance_m: int, status: string} The optical diagnostics result.
 *
 * @see App\Services\Olt\OltManagerService for registration.
 * @see App\Services\Olt\OltDriverInterface for the implemented contract.
 */
class BdcomGponDriver implements OltDriverInterface
{
    public function discoverUnconfiguredOnus(Olt $olt): array
    {
        if (! Config::get('network.dry_run', true)) {
            Log::warning('[BDCOM GPON] Dry-run disabled: refusing to touch live BDCOM OLT '.$olt->ip_address);

            return [];
        }

        Log::info(sprintf('[BDCOM GPON] Scanning unconfigured ONUs on %s (%s)', $olt->name, $olt->ip_address));

        return [
            [
                'pon_port' => 'EPON0/1',
                'serial_number' => 'BDCOM'.strtoupper(substr(md5($olt->name.'bdcom1'), 0, 8)),
                'vendor_id' => 'BDCM',
                'discovered_at' => now()->toIso8601String(),
                'simulated' => true,
                'transport' => 'mock',
            ],
            [
                'pon_port' => 'EPON0/2',
                'serial_number' => 'BDCOM'.strtoupper(substr(md5($olt->name.'bdcom2'), 0, 8)),
                'vendor_id' => 'BDCM',
                'discovered_at' => now()->toIso8601String(),
                'simulated' => true,
                'transport' => 'mock',
            ],
        ];
    }

    public function provisionOnu(Olt $olt, Onu $onu): array
    {
        $success = false;
        $onuIndex = 1;
        $status = 'blocked_live_access';

        if (Config::get('network.dry_run', true)) {
            Log::info(sprintf('[BDCOM GPON] Provisioning ONU %s on OLT %s PON %s VLAN %d',
                $onu->serial_number, $olt->name, $onu->pon_port, $onu->vlan_id
            ));

            $onuIndex = (int) ($onu->onu_index ?: 1);
            $success = true;
            $status = 'provisioned';
        } else {
            Log::warning('[BDCOM GPON] Dry-run disabled: refusing to provision live BDCOM OLT '.$olt->ip_address);
        }

        return [
            'success' => $success,
            'onu_index' => $onuIndex,
            'pon_port' => (string) $onu->pon_port,
            'serial_number' => $onu->serial_number,
            'vlan_id' => $onu->vlan_id,
            'status' => $status,
            'simulated' => true,
            'transport' => 'mock',
        ];
    }

    public function deprovisionOnu(Olt $olt, Onu $onu): array
    {
        if (! Config::get('network.dry_run', true)) {
            Log::warning('[BDCOM GPON] Dry-run disabled: refusing to deprovision live BDCOM OLT '.$olt->ip_address);

            return [
                'success' => false,
                'serial_number' => $onu->serial_number,
                'status' => 'blocked_live_access',
                'simulated' => true,
                'transport' => 'mock',
            ];
        }

        Log::info(sprintf('[BDCOM GPON] De-provisioning ONU %s on OLT %s', $onu->serial_number, $olt->name));

        return [
            'success' => true,
            'serial_number' => $onu->serial_number,
            'status' => 'terminated',
            'simulated' => true,
            'transport' => 'mock',
        ];
    }

    public function readOpticalDiagnostics(Olt $olt, Onu $onu): array
    {
        $isDryRun = Config::get('network.dry_run', true);

        return [
            'rx_power_dbm' => (float) ($isDryRun ? -20.10 : -20.0),
            'tx_power_dbm' => (float) ($isDryRun ? 2.05 : 2.05),
            'distance_m' => (int) ($isDryRun ? 820 : 0),
            'status' => $isDryRun ? 'normal' : 'normal',
            'simulated' => true,
            'transport' => 'mock',
        ];
    }
}
