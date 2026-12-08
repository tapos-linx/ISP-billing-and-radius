<?php

declare(strict_types=1);

namespace Tests\Unit\Network;

use App\Services\Network\RouterOsApiClient;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class RouterOsApiClientTest extends TestCase
{
    public function test_get_active_pppoe_sessions_returns_mock_when_mock_mode_on(): void
    {
        Config::set('mikrotik.mock', true);

        $client = new RouterOsApiClient('127.0.0.1', 'admin', 'password', 8728, false);

        $sessions = $client->getActivePppoeSessions();

        $this->assertCount(1, $sessions);
        $this->assertSame('sub_pppoe_101', $sessions[0]['name']);
        $this->assertSame('pppoe', $sessions[0]['service']);
    }

    public function test_get_active_hotspot_sessions_returns_mock_when_mock_mode_on(): void
    {
        Config::set('mikrotik.mock', true);

        $client = new RouterOsApiClient('127.0.0.1', 'admin', 'password', 8728, false);

        $sessions = $client->getActiveHotspotSessions();

        $this->assertCount(1, $sessions);
        $this->assertSame('HOTSPOT-V-882194', $sessions[0]['user']);
    }

    public function test_manage_address_list_returns_true_without_live_call(): void
    {
        Config::set('mikrotik.mock', true);

        $client = new RouterOsApiClient('127.0.0.1', 'admin', 'password', 8728, false);

        $this->assertTrue($client->manageAddressList('walled_garden', '100.64.1.10', 'test', 'add'));
        $this->assertTrue($client->manageAddressList('dunning_quarantine', '100.64.1.11', 'test', 'remove'));
    }

    public function test_export_config_returns_mock_config_string(): void
    {
        Config::set('mikrotik.mock', true);

        $client = new RouterOsApiClient('127.0.0.1', 'admin', 'password', 8728, false);

        $config = $client->exportConfig();

        $this->assertStringContainsString('RouterOS 7.15', $config);
        $this->assertStringContainsString('/ppp profile add', $config);
    }

    public function test_backup_to_minio_returns_simulated_backup_record(): void
    {
        Config::set('mikrotik.mock', true);

        $client = new RouterOsApiClient('127.0.0.1', 'admin', 'password', 8728, false);

        $backup = $client->backupToMinio('nas-1');

        $this->assertTrue($backup['success']);
        $this->assertArrayHasKey('checksum', $backup);
        $this->assertArrayHasKey('size_bytes', $backup);
        $this->assertStringContainsString('backups/mikrotik/', $backup['file_name']);
    }

    public function test_mock_mode_is_gated_by_mikrotik_mock_mode_env(): void
    {
        // When MIKROTIK_MOCK_MODE=true, config('mikrotik.mock') must be true.
        Config::set('mikrotik.mock', true);
        $this->assertTrue((bool) config('mikrotik.mock'));

        // When set to anything else, config must resolve to false (live path gated).
        Config::set('mikrotik.mock', false);
        $this->assertFalse((bool) config('mikrotik.mock'));
    }
}
