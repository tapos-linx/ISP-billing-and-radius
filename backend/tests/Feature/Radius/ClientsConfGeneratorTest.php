<?php

declare(strict_types=1);

namespace Tests\Feature\Radius;

use App\Services\Radius\ClientsConfGenerator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * P0-04: NAS RADIUS secret fail-closed verification.
 *
 * Covers ClientsConfGenerator refusing to render clients.conf when a NAS
 * secret is empty or the insecure default, and rendering normally when a
 * unique secret is configured. Runs entirely in MIKROTIK_MOCK_MODE with no
 * live router/RADIUS calls.
 */
class ClientsConfGeneratorTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.testing' => true]);
        Redis::flushdb();
        DB::table('nas')->delete();
    }

    public function test_render_fails_closed_when_nas_secret_is_empty(): void
    {
        DB::table('nas')->insert([
            'nasname' => '10.250.'.mt_rand(1, 254).'.'.mt_rand(2, 254),
            'shortname' => 'nas-empty-'.Str::random(4),
            'type' => 'mikrotik',
            'secret' => '',
            'tenant_id' => 1,
            'coa_port' => 3799,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('P0-04 CRITICAL SECURITY VIOLATION');

        app(ClientsConfGenerator::class)->render();
    }

    public function test_render_fails_closed_when_nas_uses_insecure_default_secret(): void
    {
        DB::table('nas')->insert([
            'nasname' => '10.250.'.mt_rand(1, 254).'.'.mt_rand(2, 254),
            'shortname' => 'nas-default-'.Str::random(4),
            'type' => 'mikrotik',
            'secret' => 'insecure_default_secret',
            'tenant_id' => 1,
            'coa_port' => 3799,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('insecure default secret');

        app(ClientsConfGenerator::class)->render();
    }

    public function test_render_succeeds_when_nas_has_unique_secret(): void
    {
        $secret = 'strong_unique_radius_secret_2026';
        DB::table('nas')->insert([
            'nasname' => '10.250.'.mt_rand(1, 254).'.'.mt_rand(2, 254),
            'shortname' => 'nas-ok-'.Str::random(4),
            'type' => 'mikrotik',
            'secret' => $secret,
            'tenant_id' => 1,
            'coa_port' => 3799,
        ]);

        $rendered = app(ClientsConfGenerator::class)->render();

        $this->assertStringContainsString($secret, $rendered);
        $this->assertStringContainsString('require_message_authenticator = yes', $rendered);
        $this->assertStringNotContainsString('insecure_default_secret', $rendered);
    }
}
