<?php

declare(strict_types=1);

namespace Tests\Unit\Network\Drivers;

use App\Contracts\Network\RouterDriverInterface;
use App\Services\Network\Drivers\MikrotikRouterDriver;
use Tests\Unit\Network\DryRunDriverTestCase;

/**
 * P1-04: MikroTik BNG driver unit tests in dry-run / mock mode.
 *
 * Asserts simulated results and ZERO live Http/SSH calls.
 */
class MikrotikRouterDriverTest extends DryRunDriverTestCase
{
    public function test_push_profile_returns_simulated_result_without_live_call(): void
    {
        $driver = app(MikrotikRouterDriver::class)->withNas($this->nas());

        $result = $driver->pushProfile($this->subscriber(), $this->package());

        $this->assertTrue($result['success']);
        $this->assertSame('mikrotik', $result['data']['vendor'] ?? null);
        $this->assertTrue($result['data']['dry_run'] ?? false);
        $this->assertStringContainsString('[DRY_RUN]', $result['message']);
    }

    public function test_disconnect_session_returns_simulated_result_without_live_call(): void
    {
        $driver = app(MikrotikRouterDriver::class)->withNas($this->nas());

        $result = $driver->disconnectSession('sess_123', ['username' => 'test_subscriber', 'nas_ip' => '127.0.0.1']);

        $this->assertTrue($result['success']);
        $this->assertSame('sess_123', $result['session_id']);
        $this->assertStringContainsString('[DRY_RUN]', $result['message']);
    }

    public function test_update_bandwidth_returns_simulated_result_without_live_call(): void
    {
        $driver = app(MikrotikRouterDriver::class)->withNas($this->nas());

        $result = $driver->updateBandwidth($this->subscriber(), $this->bandwidthProfile());

        $this->assertTrue($result['success']);
        // rx_rate = upload, tx_rate = download per MikroTik rate-limit convention.
        $this->assertSame('10000k', $result['rx_rate']);
        $this->assertSame('20000k', $result['tx_rate']);
        $this->assertStringContainsString('[DRY_RUN]', $result['message']);
    }

    public function test_test_connection_returns_simulated_result_without_live_call(): void
    {
        $driver = app(MikrotikRouterDriver::class)->withNas($this->nas());

        $result = $driver->testConnection();

        $this->assertTrue($result['success']);
        $this->assertSame(0.1, $result['latency_ms']);
        $this->assertStringContainsString('[DRY_RUN]', $result['message']);
        $this->assertSame('RouterOS 7.x', $result['version']);
    }

    public function test_driver_implements_router_driver_interface(): void
    {
        $this->assertInstanceOf(RouterDriverInterface::class, app(MikrotikRouterDriver::class));
    }

    public function test_dry_run_path_is_gated_behind_config_in_test_env(): void
    {
        // In test/CI the named env must gate the live path; dry_run must be true.
        $this->assertTrue((bool) config('network.dry_run'), 'network.dry_run must be true in test env');
        $this->assertTrue((bool) config('mikrotik.mock'), 'mikrotik.mock must be true in test env');
    }
}
