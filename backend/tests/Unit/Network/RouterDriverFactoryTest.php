<?php

declare(strict_types=1);

namespace Tests\Unit\Network;

use App\Contracts\Network\RouterDriverInterface;
use App\Services\Network\RouterDriverFactory;
use App\Services\Network\Drivers\AccelPppRouterDriver;
use App\Services\Network\Drivers\CiscoRouterDriver;
use App\Services\Network\Drivers\HuaweiRouterDriver;
use App\Services\Network\Drivers\JuniperRouterDriver;
use App\Services\Network\Drivers\MikrotikRouterDriver;
use App\Services\Network\Drivers\OltTr069Driver;
use InvalidArgumentException;
use Tests\TestCase;

class RouterDriverFactoryTest extends TestCase
{
    public function test_factory_resolves_all_supported_bng_drivers(): void
    {
        $factory = new RouterDriverFactory();

        $this->assertInstanceOf(MikrotikRouterDriver::class, $factory->make('mikrotik'));
        $this->assertInstanceOf(MikrotikRouterDriver::class, $factory->make('routeros'));
        $this->assertInstanceOf(CiscoRouterDriver::class, $factory->make('cisco'));
        $this->assertInstanceOf(CiscoRouterDriver::class, $factory->make('cisco_ios'));
        $this->assertInstanceOf(HuaweiRouterDriver::class, $factory->make('huawei'));
        $this->assertInstanceOf(JuniperRouterDriver::class, $factory->make('juniper'));
        $this->assertInstanceOf(JuniperRouterDriver::class, $factory->make('junos'));
        $this->assertInstanceOf(AccelPppRouterDriver::class, $factory->make('accel_ppp'));
        $this->assertInstanceOf(AccelPppRouterDriver::class, $factory->make('accel'));
        $this->assertInstanceOf(OltTr069Driver::class, $factory->make('olt_tr069'));
        $this->assertInstanceOf(OltTr069Driver::class, $factory->make('olt'));
        $this->assertInstanceOf(OltTr069Driver::class, $factory->make('tr069'));
        $this->assertInstanceOf(OltTr069Driver::class, $factory->make('gpon'));
    }

    public function test_factory_returns_router_driver_interface_instances(): void
    {
        $factory = new RouterDriverFactory();

        foreach (['mikrotik', 'cisco', 'huawei', 'juniper', 'accel_ppp', 'olt_tr069'] as $vendor) {
            $this->assertInstanceOf(RouterDriverInterface::class, $factory->make($vendor));
        }
    }

    public function test_factory_throws_for_unknown_vendor_including_bdcom_absence(): void
    {
        $factory = new RouterDriverFactory();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported router vendor type');
        $factory->make('bdcom'); // BDCOM is intentionally out of scope (see P2-02)
    }

    public function test_factory_throws_for_unknown_vendor_generically(): void
    {
        $factory = new RouterDriverFactory();

        $this->expectException(InvalidArgumentException::class);
        $factory->make('unknown_vendor_xyz');
    }

    public function test_make_for_nas_injects_nas_context(): void
    {
        $factory = new RouterDriverFactory();

        $nas = (new \App\Models\Nas([
            'nasname' => '127.0.0.1',
            'vendor' => 'mikrotik',
            'tenant_id' => 1,
        ]));

        $driver = $factory->makeForNas($nas);

        $this->assertInstanceOf(MikrotikRouterDriver::class, $driver);
    }
}
