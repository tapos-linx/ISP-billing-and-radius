<?php

declare(strict_types=1);

namespace Tests\Unit\Olt;

use App\Models\Olt;
use App\Services\Olt\Drivers\BdcomGponDriver;
use App\Services\Olt\Drivers\CdataGponDriver;
use App\Services\Olt\Drivers\HuaweiGponDriver;
use App\Services\Olt\Drivers\VsolGponDriver;
use App\Services\Olt\Drivers\ZteGponDriver;
use App\Services\Olt\OltManagerService;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class OltManagerServiceTest extends TestCase
{
    private TenantContext $tenantContext;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantContext = app(TenantContext::class);
        $this->tenantContext->setTenantId(1);
        $this->tenantContext->setSuperAdmin(false);

        DB::table('olts')->delete();

        $this->olt = new Olt([
            'olt_id' => '00000000-0000-4000-8000-000000000001',
            'tenant_id' => 1,
            'name' => 'Mgr OLT',
            'vendor' => 'huawei',
            'ip_address' => '10.0.0.1',
            'status' => 'online',
        ]);
        $this->olt->save();
    }

    protected function tearDown(): void
    {
        $this->tenantContext->reset();
        parent::tearDown();
    }

    public function test_get_driver_returns_correct_driver_per_vendor(): void
    {
        $service = new OltManagerService;

        $this->assertInstanceOf(HuaweiGponDriver::class, $service->getDriver('huawei'));
        $this->assertInstanceOf(ZteGponDriver::class, $service->getDriver('zte'));
        $this->assertInstanceOf(VsolGponDriver::class, $service->getDriver('vsol'));
        $this->assertInstanceOf(CdataGponDriver::class, $service->getDriver('cdata'));
        $this->assertInstanceOf(BdcomGponDriver::class, $service->getDriver('bdcom'));
    }

    public function test_discover_onus_delegates_to_vendor_driver(): void
    {
        $service = new OltManagerService;

        $onus = $service->discoverOnus($this->olt);

        $this->assertCount(2, $onus);
        $this->assertSame('HWTC', $onus[0]['vendor_id']);
        $this->assertSame('0/1/1', $onus[0]['pon_port']);
    }

    public function test_get_driver_returns_bdcom_driver(): void
    {
        $service = new OltManagerService;

        $this->assertInstanceOf(BdcomGponDriver::class, $service->getDriver('bdcom'));
    }

    public function test_get_driver_throws_for_unsupported_vendor(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported OLT vendor');

        (new OltManagerService)->getDriver('unknown_vendor');
    }
}
