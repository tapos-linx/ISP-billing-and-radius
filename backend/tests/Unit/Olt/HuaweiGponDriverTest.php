<?php

declare(strict_types=1);

namespace Tests\Unit\Olt;

use App\Services\Olt\Drivers\HuaweiGponDriver;
use App\Services\Olt\OltDriverInterface;

class HuaweiGponDriverTest extends OltDriverTestCase
{
    public function test_discover_unconfigured_onus_returns_simulated_list_without_live_call(): void
    {
        $driver = new HuaweiGponDriver;

        $onus = $driver->discoverUnconfiguredOnus($this->olt('huawei'));

        $this->assertCount(2, $onus);
        $this->assertSame('HWTC', $onus[0]['vendor_id']);
        $this->assertStringContainsString('0/1/', $onus[0]['pon_port']);
        $this->assertArrayHasKey('discovered_at', $onus[0]);
        $this->assertTrue($onus[0]['simulated']);
        $this->assertSame('mock', $onus[0]['transport']);
        $this->assertTrue($onus[1]['simulated']);
        $this->assertSame('mock', $onus[1]['transport']);
    }

    public function test_provision_onu_returns_simulated_result(): void
    {
        $driver = new HuaweiGponDriver;

        $result = $driver->provisionOnu($this->olt('huawei'), $this->onu());

        $this->assertTrue($result['success']);
        $this->assertSame('provisioned', $result['status']);
        $this->assertSame('0/1/1', $result['pon_port']);
        $this->assertSame(100, $result['vlan_id']);
        $this->assertArrayHasKey('onu_index', $result);
        $this->assertTrue($result['simulated']);
        $this->assertSame('mock', $result['transport']);
    }

    public function test_deprovision_onu_returns_simulated_result(): void
    {
        $driver = new HuaweiGponDriver;

        $result = $driver->deprovisionOnu($this->olt('huawei'), $this->onu());

        $this->assertTrue($result['success']);
        $this->assertSame('terminated', $result['status']);
        $this->assertTrue($result['simulated']);
        $this->assertSame('mock', $result['transport']);
    }

    public function test_read_optical_diagnostics_returns_simulated_values(): void
    {
        $driver = new HuaweiGponDriver;

        $diag = $driver->readOpticalDiagnostics($this->olt('huawei'), $this->onu());

        $this->assertArrayHasKey('rx_power_dbm', $diag);
        $this->assertArrayHasKey('tx_power_dbm', $diag);
        $this->assertArrayHasKey('distance_m', $diag);
        $this->assertSame('normal', $diag['status']);
        $this->assertTrue($diag['simulated']);
        $this->assertSame('mock', $diag['transport']);
    }

    public function test_driver_implements_olt_driver_interface(): void
    {
        $this->assertInstanceOf(OltDriverInterface::class, new HuaweiGponDriver);
    }
}
