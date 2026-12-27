<?php

declare(strict_types=1);

namespace Tests\Unit\Olt;

use App\Services\Olt\Drivers\BdcomGponDriver;
use App\Services\Olt\OltDriverInterface;
use App\Services\Olt\OltManagerService;

/**
 * P2-02: BDCOM GPON OLT driver unit tests in mock / simulated mode.
 *
 * Asserts simulated return shapes and that zero live Http:: / Process::run
 * / SSH calls are executed (Process::run spied with never(); Http faked and
 * assertNothingSent() asserted on teardown).
 */
class BdcomGponDriverTest extends OltDriverTestCase
{
    public function test_discover_unconfigured_onus_returns_simulated_list_without_live_call(): void
    {
        $driver = new BdcomGponDriver;

        $onus = $driver->discoverUnconfiguredOnus($this->olt('bdcom'));

        $this->assertCount(2, $onus);
        $this->assertSame('BDCM', $onus[0]['vendor_id']);
        $this->assertStringContainsString('EPON0/', $onus[0]['pon_port']);
        $this->assertArrayHasKey('discovered_at', $onus[0]);
        $this->assertTrue($onus[0]['simulated']);
        $this->assertSame('mock', $onus[0]['transport']);
        $this->assertTrue($onus[1]['simulated']);
        $this->assertSame('mock', $onus[1]['transport']);
    }

    public function test_provision_onu_returns_simulated_result(): void
    {
        $driver = new BdcomGponDriver;

        $result = $driver->provisionOnu($this->olt('bdcom'), $this->onu([
            'pon_port' => 'EPON0/1',
            'serial_number' => 'BDCOM12345678',
            'vendor_id' => 'BDCM',
        ]));

        $this->assertTrue($result['success']);
        $this->assertSame('provisioned', $result['status']);
        $this->assertSame('EPON0/1', $result['pon_port']);
        $this->assertSame(100, $result['vlan_id']);
        $this->assertArrayHasKey('onu_index', $result);
        $this->assertTrue($result['simulated']);
        $this->assertSame('mock', $result['transport']);
    }

    public function test_deprovision_onu_returns_simulated_result(): void
    {
        $driver = new BdcomGponDriver;

        $result = $driver->deprovisionOnu($this->olt('bdcom'), $this->onu());

        $this->assertTrue($result['success']);
        $this->assertSame('terminated', $result['status']);
        $this->assertTrue($result['simulated']);
        $this->assertSame('mock', $result['transport']);
    }

    public function test_read_optical_diagnostics_returns_simulated_values(): void
    {
        $driver = new BdcomGponDriver;

        $diag = $driver->readOpticalDiagnostics($this->olt('bdcom'), $this->onu());

        $this->assertArrayHasKey('rx_power_dbm', $diag);
        $this->assertArrayHasKey('tx_power_dbm', $diag);
        $this->assertArrayHasKey('distance_m', $diag);
        $this->assertSame('normal', $diag['status']);
        $this->assertTrue($diag['simulated']);
        $this->assertSame('mock', $diag['transport']);
    }

    public function test_driver_implements_olt_driver_interface(): void
    {
        $this->assertInstanceOf(OltDriverInterface::class, new BdcomGponDriver);
    }

    public function test_manager_resolves_bdcom_driver(): void
    {
        $service = new OltManagerService;

        $this->assertInstanceOf(BdcomGponDriver::class, $service->getDriver('bdcom'));
    }
}
