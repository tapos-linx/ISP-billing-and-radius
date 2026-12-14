<?php

declare(strict_types=1);

namespace Tests\Feature\Network;

use App\Contracts\Network\RouterDriverInterface;
use App\Models\Nas;
use App\Services\Network\NasCircuitBreaker;
use App\Services\Network\RouterDriverFactory;
use App\Services\Radius\RadiusCoaService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class CoaFallbackAndCircuitBreakerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_nas_table_has_multivendor_columns_and_defaults(): void
    {
        $this->assertTrue(Schema::hasColumns('nas', [
            'vendor',
            'transport_protocol',
            'ssh_port',
            'netconf_port',
            'coa_port',
            'capabilities',
        ]));

        $nas = new Nas([
            'nasname' => '10.255.10.21',
            'shortname' => 'cisco-bng-01',
            'type' => 'other',
            'secret' => 'testing_secret',
            'vendor' => 'cisco',
            'transport_protocol' => 'netconf',
            'ssh_port' => 2222,
            'netconf_port' => 830,
            'coa_port' => 3799,
            'capabilities' => ['coa' => true, 'ipv6_pd' => true],
        ]);

        $this->assertSame('cisco', $nas->vendor);
        $this->assertSame('netconf', $nas->transport_protocol);
        $this->assertSame(2222, $nas->ssh_port);
        $this->assertSame(830, $nas->netconf_port);
        $this->assertSame(['coa' => true, 'ipv6_pd' => true], $nas->capabilities);
    }

    public function test_circuit_breaker_trips_after_consecutive_timeouts_and_resets_on_success(): void
    {
        $breaker = new NasCircuitBreaker(failureThreshold: 3, cooldownSeconds: 120);
        $nasIp = '10.255.10.99';

        $this->assertFalse($breaker->isOpen($nasIp));
        $this->assertFalse($breaker->recordFailure($nasIp));
        $this->assertFalse($breaker->recordFailure($nasIp));
        $this->assertTrue($breaker->recordFailure($nasIp));
        $this->assertTrue($breaker->isOpen($nasIp));

        $breaker->recordSuccess($nasIp);
        $this->assertFalse($breaker->isOpen($nasIp));
        $this->assertSame(0, $breaker->getFailureCount($nasIp));
    }

    public function test_coa_disconnect_falls_back_to_vendor_driver_and_trips_circuit_breaker(): void
    {
        Process::fake([
            '*' => Process::result(output: '', errorOutput: 'radclient: no response from server', exitCode: 1),
        ]);

        // The CoA transport returns early when MIKROTIK_MOCK is on, so the UDP
        // PoD step never fails and the vendor fallback is never reached. Restore
        // the real transport path for this scenario; the config container is reset
        // in tearDown().
        config(['mikrotik.mock' => false]);

        $nasIp = '10.255.10.55';
        Nas::query()->where('nasname', $nasIp)->delete();
        $nas = Nas::query()->create([
            'nasname' => $nasIp,
            'shortname' => 'huawei-ne40-01',
            'type' => 'other',
            'secret' => 'secret123',
            'vendor' => 'huawei',
            'transport_protocol' => 'netconf',
            'ssh_port' => 22,
            'netconf_port' => 830,
            'coa_port' => 3799,
        ]);

        $mockDriver = Mockery::mock(RouterDriverInterface::class);
        $mockDriver->shouldReceive('disconnectSession')
            ->once()
            ->withArgs(function (string $sessionId, array $context) use ($nasIp): bool {
                return $sessionId === 'sess-9001'
                    && ($context['nas_ip'] ?? null) === $nasIp
                    && ($context['username'] ?? null) === 'pppoe_huawei_user';
            })
            ->andReturn(['success' => true, 'message' => 'Disconnected via Huawei NETCONF fallback']);

        $mockFactory = Mockery::mock(RouterDriverFactory::class);
        $mockFactory->shouldReceive('makeForNas')
            ->once()
            ->withArgs(fn (Nas $targetNas): bool => $targetNas->nasname === $nasIp)
            ->andReturn($mockDriver);

        $this->app->instance(RouterDriverFactory::class, $mockFactory);

        $coaService = app(RadiusCoaService::class);
        $result = $coaService->disconnectSession(
            username: 'pppoe_huawei_user',
            nasIp: $nasIp,
            secret: 'secret123',
            acctSessionId: 'sess-9001',
            coaPort: 3799
        );

        $this->assertTrue($result);
        $this->assertSame(1, app(NasCircuitBreaker::class)->getFailureCount($nasIp));

        Nas::query()->where('nasname', $nasIp)->delete();

        // Close the container mock inside the test that created it so PHPUnit's
        // handler/expectation leak detection does not flag this scenario.
        $this->app->forgetInstance(RouterDriverFactory::class);
        Mockery::close();
    }
}
