<?php

declare(strict_types=1);

namespace Tests\Unit\Olt;

use App\Services\Olt\Drivers\ZteGponDriver;
use App\Services\Olt\OltDriverInterface;

class ZteGponDriverTest extends OltDriverTestCase
{
    public function test_discover_unconfigured_onus_returns_simulated_list_without_live_call(): void
    {
        $driver = new ZteGponDriver;

        $onus = $driver->discoverUnconfiguredOnus($this->olt('zte'));

        $this->assertCount(1, $onus);
        $this->assertSame('ZTEG', $onus[0]['vendor_id']);
        $this->assertStringContainsString('1/1/', $onus[0]['pon_port']);
        $this->assertArrayHasKey('discovered_at', $onus[0]);
        $this->assertTrue($onus[0]['simulated']);
        $this->assertSame('mock', $onus[0]['transport']);
    }

    public function test_provision_onu_returns_simulated_result(): void
    {
        $driver = new ZteGponDriver;

        $result = $driver->provisionOnu($this->olt('zte'), $this->onu(['pon_port' => '1/1/1']));

        $this->assertTrue($result['success']);
        $this->assertSame('provisioned', $result['status']);
        $this->assertSame('1/1/1', $result['pon_port']);
        $this->assertTrue($result['simulated']);
        $this->assertSame('mock', $result['transport']);
    }

    public function test_deprovision_onu_returns_simulated_result(): void
    {
        $driver = new ZteGponDriver;

        $result = $driver->deprovisionOnu($this->olt('zte'), $this->onu());

        $this->assertTrue($result['success']);
        $this->assertSame('terminated', $result['status']);
        $this->assertTrue($result['simulated']);
        $this->assertSame('mock', $result['transport']);
    }

    public function test_read_optical_diagnostics_returns_simulated_values(): void
    {
        $driver = new ZteGponDriver;

        $diag = $driver->readOpticalDiagnostics($this->olt('zte'), $this->onu());

        $this->assertArrayHasKey('rx_power_dbm', $diag);
        $this->assertArrayHasKey('tx_power_dbm', $diag);
        $this->assertSame('normal', $diag['status']);
        $this->assertTrue($diag['simulated']);
        $this->assertSame('mock', $diag['transport']);
    }

    public function test_driver_implements_olt_driver_interface(): void
    {
        $this->assertInstanceOf(OltDriverInterface::class, new ZteGponDriver);
    }
}
