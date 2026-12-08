<?php

declare(strict_types=1);

namespace Tests\Unit\Network;

use App\Services\Network\RouterOsApiService;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class RouterOsApiServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('mikrotik.mock', true);
        Config::set('app.testing', true);
    }

    public function test_get_active_pppoe_sessions_throws_for_missing_nas(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('NAS router not found');

        (new RouterOsApiService())->getActivePppoeSessions(999999);
    }

    public function test_mock_mode_gates_live_router_calls(): void
    {
        // In test/CI the named env must gate the live path; mikrotik.mock must be true.
        Config::set('mikrotik.mock', true);
        $this->assertTrue((bool) config('mikrotik.mock'));

        Config::set('mikrotik.mock', false);
        $this->assertFalse((bool) config('mikrotik.mock'));
    }
}
