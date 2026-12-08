<?php

declare(strict_types=1);

namespace Tests\Unit\Olt;

use App\Models\Onu;
use App\Models\Olt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Base case for GPON OLT driver unit tests in mock / simulated mode.
 *
 * OLT drivers are log-only simulations: they open zero sockets, SSH, or
 * TR-069 connections. We assert that and that Http/Process are never invoked.
 */
abstract class OltDriverTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Process::shouldReceive('run')->never()->andReturnNull();
        Http::fake();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Http::assertNothingSent();
        parent::tearDown();
    }

    protected function olt(string $vendor = 'huawei'): Olt
    {
        return new Olt([
            'olt_id' => 'olt_' . Str::random(8),
            'tenant_id' => 1,
            'name' => 'Test OLT',
            'vendor' => $vendor,
            'ip_address' => '10.0.0.1',
            'status' => 'online',
        ]);
    }

    protected function onu(array $overrides = []): Onu
    {
        return new Onu(array_merge([
            'onu_id' => 'onu_' . Str::random(8),
            'olt_id' => 'olt_1',
            'subscriber_id' => 'sub_1',
            'pon_port' => '0/1/1',
            'onu_index' => 1,
            'serial_number' => 'HWTC12345678',
            'vendor_id' => 'HWTC',
            'vlan_id' => 100,
            'status' => 'active',
        ], $overrides));
    }
}
