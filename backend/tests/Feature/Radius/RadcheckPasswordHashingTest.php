<?php

declare(strict_types=1);

namespace Tests\Feature\Radius;

use App\Models\Nas;
use App\Services\Radius\RadiusSyncService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P2-03: radcheck password attribute handling.
 *
 * Verifies RadiusSyncService writes a hashed {SSHA} SSHA-Password value to
 * radcheck (never plaintext Cleartext-Password), and that Nas masks its
 * secret / api_password_encrypted when serialized.
 *
 * Runs entirely in MIKROTIK_MOCK_MODE with no live RADIUS calls.
 */
class RadcheckPasswordHashingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_sync_subscriber_writes_hashed_ssha_password_not_plaintext(): void
    {
        $subId = (string) Str::uuid();

        $service = new RadiusSyncService;
        $service->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => 'radhash_test_user',
            'password' => 'SuperSecret@2026',
            'rate_limit' => '20M/20M',
            'status' => 'active',
            'tenant_id' => 1,
        ]);

        $row = DB::table('radcheck')
            ->where('subscriber_id', $subId)
            ->where('username', 'radhash_test_user')
            ->where('attribute', 'SSHA-Password')
            ->first();

        $this->assertNotNull($row, 'SSHA-Password row must exist in radcheck.');
        $this->assertStringStartsWith('{SSHA}', $row->value);
        $this->assertNotSame('SuperSecret@2026', $row->value, 'Plaintext password must never be stored.');

        // No legacy Cleartext-Password row may remain.
        $cleartext = DB::table('radcheck')
            ->where('subscriber_id', $subId)
            ->where('username', 'radhash_test_user')
            ->where('attribute', 'Cleartext-Password')
            ->count();
        $this->assertSame(0, $cleartext, 'Cleartext-Password must be purged on sync.');
    }

    public function test_resync_replaces_hashed_password_and_does_not_duplicate(): void
    {
        $subId = (string) Str::uuid();
        $service = new RadiusSyncService;

        $service->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => 'radhash_resync',
            'password' => 'PasswordOne@2026',
            'rate_limit' => '20M/20M',
            'status' => 'active',
            'tenant_id' => 1,
        ]);
        $service->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => 'radhash_resync',
            'password' => 'PasswordTwo@2026',
            'rate_limit' => '20M/20M',
            'status' => 'active',
            'tenant_id' => 1,
        ]);

        $count = DB::table('radcheck')
            ->where('subscriber_id', $subId)
            ->where('username', 'radhash_resync')
            ->where('attribute', 'SSHA-Password')
            ->count();

        $this->assertSame(1, $count, 'Exactly one SSHA-Password row must exist after resync.');
    }

    public function test_nas_hides_secret_and_api_password_when_serialized(): void
    {
        // nas_nasname_unique: clear any row a previous non-transactional run of
        // this test left behind before inserting the fixture.
        DB::table('nas')->where('nasname', '10.250.99.99')->delete();

        DB::table('nas')->insert([
            'nasname' => '10.250.99.99',
            'shortname' => 'nas-secret-test',
            'type' => 'mikrotik',
            'secret' => 'super_secret_radius_secret',
            'api_password_encrypted' => 'encrypted_api_pass',
            'tenant_id' => 1,
            'coa_port' => 3799,
        ]);

        $nas = Nas::query()->where('shortname', 'nas-secret-test')->first();

        $this->assertNotNull($nas);
        $serialized = $nas->toArray();
        $this->assertArrayNotHasKey('secret', $serialized);
        $this->assertArrayNotHasKey('api_password_encrypted', $serialized);
    }
}
