<?php

declare(strict_types=1);

namespace Tests\Unit\Network\Drivers;

use App\Services\Network\Drivers\AccelPppRouterDriver;
use Tests\Unit\Network\DryRunDriverTestCase;

class AccelPppRouterDriverTest extends DryRunDriverTestCase
{
    public function test_push_profile_returns_simulated_result_without_live_call(): void
    {
        $driver = app(AccelPppRouterDriver::class)->withNas($this->nas());

        $result = $driver->pushProfile($this->subscriber(), $this->package());

        $this->assertTrue($result['success']);
        $this->assertSame('accel_ppp', $result['data']['vendor'] ?? null);
        $this->assertTrue($result['data']['dry_run'] ?? false);
        $this->assertStringContainsString('[DRY_RUN]', $result['message']);
    }

    public function test_disconnect_session_returns_simulated_result_without_live_call(): void
    {
        $driver = app(AccelPppRouterDriver::class)->withNas($this->nas());

        $result = $driver->disconnectSession('sess_123', ['username' => 'test_subscriber', 'nas_ip' => '127.0.0.1']);

        $this->assertTrue($result['success']);
        $this->assertSame('sess_123', $result['session_id']);
        $this->assertStringContainsString('[DRY_RUN]', $result['message']);
    }

    public function test_update_bandwidth_returns_simulated_result_without_live_call(): void
    {
        $driver = app(AccelPppRouterDriver::class)->withNas($this->nas());

        $result = $driver->updateBandwidth($this->subscriber(), $this->bandwidthProfile());

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('[DRY_RUN]', $result['message']);
    }

    public function test_test_connection_returns_simulated_result_without_live_call(): void
    {
        $driver = app(AccelPppRouterDriver::class)->withNas($this->nas());

        $result = $driver->testConnection();

        $this->assertTrue($result['success']);
        $this->assertSame(0.1, $result['latency_ms']);
        $this->assertStringContainsString('[DRY_RUN]', $result['message']);
        $this->assertSame('Accel-PPP 1.12', $result['version']);
    }
}
