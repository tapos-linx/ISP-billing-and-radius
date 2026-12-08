<?php

declare(strict_types=1);

namespace Tests\Unit\Network;

use App\Models\BandwidthProfile;
use App\Models\Nas;
use App\Models\Package;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Base case for BNG / OLT driver unit tests in dry-run / mock mode.
 *
 * Forces `network.dry_run = true` and `mikrotik.mock = true`, then asserts
 * that every driver method returns its simulated shape and executes ZERO live
 * Http:: / Process::run / SSH calls (Process::run is spied with `never()`;
 * Http is faked and `assertNothingSent()` is asserted on teardown).
 */
abstract class DryRunDriverTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('network.dry_run', true);
        Config::set('mikrotik.mock', true);

        // Spy on Process::run — must never be invoked in dry-run mode.
        Process::shouldReceive('run')->never()->andReturnNull();
        // Fake Http so no real request can leave the process.
        Http::fake();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Http::assertNothingSent();
        parent::tearDown();
    }

    protected function subscriber(): Subscriber
    {
        return new Subscriber([
            'subscriber_id' => 'sub_' . Str::random(8),
            'username' => 'test_subscriber',
            'tenant_id' => 1,
            'status' => 'active',
        ]);
    }

    protected function package(): Package
    {
        return new Package([
            'package_id' => 'pkg_' . Str::random(8),
            'name' => '20M/20M',
            'rate_limit' => '20M/20M',
        ]);
    }

    protected function bandwidthProfile(): BandwidthProfile
    {
        return new BandwidthProfile([
            'profile_id' => 'prof_' . Str::random(8),
            'name' => '20M/20M',
            'download_kbps' => 20000,
            'upload_kbps' => 10000,
        ]);
    }

    protected function nas(array $overrides = []): Nas
    {
        return new Nas(array_merge([
            'nasname' => '127.0.0.1',
            'shortname' => 'test-nas',
            'type' => 'mikrotik',
            'secret' => 'strong_nas_secret_2026',
            'tenant_id' => 1,
            'coa_port' => 3799,
        ], $overrides));
    }
}
