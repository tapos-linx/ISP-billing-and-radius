<?php

declare(strict_types=1);

namespace Tests\Feature\Radius;

use App\Models\Tenant;
use App\Services\Radius\RadiusAuthCacheKey;
use App\Services\Radius\RadiusSyncService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class RadiusFastPathCacheLifecycleTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA;

    private int $tenantB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = (int) Tenant::query()->create([
            'name' => 'WP08B S3 Tenant A',
            'slug' => 'wp08b-s3-a-'.Str::random(6),
            'domain' => 'wp08b-s3-a-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;

        $this->tenantB = (int) Tenant::query()->create([
            'name' => 'WP08B S3 Tenant B',
            'slug' => 'wp08b-s3-b-'.Str::random(6),
            'domain' => 'wp08b-s3-b-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;
    }

    public function test_sync_warms_and_refreshes_ttl_and_suspend_invalidates_cache(): void
    {
        $sync = app(RadiusSyncService::class);
        $subId = (string) Str::uuid();
        $username = 'cache_life_'.Str::random(6);
        $key = RadiusAuthCacheKey::make($this->tenantA, $username);

        $sync->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => $username,
            'password' => 'secret-one',
            'rate_limit' => '20M/20M',
            'status' => 'active',
            'tenant_id' => $this->tenantA,
        ]);

        $raw = Redis::get($key);
        $this->assertNotNull($raw);
        $decoded = json_decode((string) $raw, true);
        $this->assertSame('pppoe_active_pool', $decoded['Framed-Pool']);
        $this->assertSame('secret-one', $decoded['password']);
        $ttl = (int) Redis::ttl($key);
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(300, $ttl);

        // Password change replaces cached credential cleanly.
        $sync->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => $username,
            'password' => 'secret-two',
            'rate_limit' => '30M/30M',
            'status' => 'active',
            'tenant_id' => $this->tenantA,
        ]);

        $updated = json_decode((string) Redis::get($key), true);
        $this->assertSame('secret-two', $updated['password']);

        // Suspend invalidates Redis cache (fail-closed -> SQL fallback for walled_garden_pool).
        $sync->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => $username,
            'password' => 'secret-two',
            'rate_limit' => '1M/1M',
            'status' => 'suspended',
            'tenant_id' => $this->tenantA,
        ]);

        $this->assertNull(Redis::get($key));

        PostgresTenantGuc::set($this->tenantA);
        $pool = DB::table('radreply')
            ->where('tenant_id', $this->tenantA)
            ->where('subscriber_id', $subId)
            ->where('username', $username)
            ->where('attribute', 'Framed-Pool')
            ->value('value');
        $this->assertSame('walled_garden_pool', $pool);

        // Restore re-warms Redis cache.
        $sync->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => $username,
            'password' => 'secret-two',
            'rate_limit' => '30M/30M',
            'status' => 'active',
            'tenant_id' => $this->tenantA,
        ]);

        $restored = json_decode((string) Redis::get($key), true);
        $this->assertSame('pppoe_active_pool', $restored['Framed-Pool']);

        Redis::del($key);
    }

    public function test_rename_and_delete_without_username_evict_stale_cache_keys(): void
    {
        $sync = app(RadiusSyncService::class);
        $subId = (string) Str::uuid();
        $oldUser = 'rename_old_'.Str::random(6);
        $newUser = 'rename_new_'.Str::random(6);
        $oldKey = RadiusAuthCacheKey::make($this->tenantA, $oldUser);
        $newKey = RadiusAuthCacheKey::make($this->tenantA, $newUser);

        $sync->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => $oldUser,
            'password' => 'pw-old',
            'rate_limit' => '10M/10M',
            'status' => 'active',
            'tenant_id' => $this->tenantA,
        ]);
        $this->assertNotNull(Redis::get($oldKey));

        // Rename evicts old key and warms new key.
        $sync->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => $newUser,
            'password' => 'pw-new',
            'rate_limit' => '10M/10M',
            'status' => 'active',
            'tenant_id' => $this->tenantA,
        ]);
        $this->assertNull(Redis::get($oldKey));
        $this->assertNotNull(Redis::get($newKey));

        // Delete without passing username still looks up directory row and evicts Redis key.
        $sync->removeSubscriberDirectory($this->tenantA, $subId);
        $this->assertNull(Redis::get($newKey));
    }

    public function test_same_username_cache_keys_are_isolated_across_tenants(): void
    {
        $sync = app(RadiusSyncService::class);
        $sharedUsername = 'shared_cache_'.Str::random(6);
        $subA = (string) Str::uuid();
        $subB = (string) Str::uuid();
        $keyA = RadiusAuthCacheKey::make($this->tenantA, $sharedUsername);
        $keyB = RadiusAuthCacheKey::make($this->tenantB, $sharedUsername);

        $this->assertNotSame($keyA, $keyB);

        $sync->syncSubscriber([
            'subscriber_id' => $subA,
            'username' => $sharedUsername,
            'password' => 'pw-tenant-a',
            'rate_limit' => '10M/10M',
            'status' => 'active',
            'tenant_id' => $this->tenantA,
        ]);
        $sync->syncSubscriber([
            'subscriber_id' => $subB,
            'username' => $sharedUsername,
            'password' => 'pw-tenant-b',
            'rate_limit' => '50M/50M',
            'status' => 'active',
            'tenant_id' => $this->tenantB,
        ]);

        // Evicting/suspending tenant A must not disturb tenant B.
        $sync->syncSubscriber([
            'subscriber_id' => $subA,
            'username' => $sharedUsername,
            'password' => 'pw-tenant-a',
            'rate_limit' => '10M/10M',
            'status' => 'suspended',
            'tenant_id' => $this->tenantA,
        ]);

        $this->assertNull(Redis::get($keyA));
        $tenantBPayload = json_decode((string) Redis::get($keyB), true);
        $this->assertSame('pw-tenant-b', $tenantBPayload['password']);
        $this->assertSame('pppoe_active_pool', $tenantBPayload['Framed-Pool']);

        Redis::del($keyB);
    }

    public function test_sync_fails_gracefully_when_redis_is_unavailable_leaving_sql_authoritative(): void
    {
        Redis::shouldReceive('del')->andThrow(new RuntimeException('Redis connection refused'));
        Redis::shouldReceive('setex')->andThrow(new RuntimeException('Redis connection refused'));

        $sync = app(RadiusSyncService::class);
        $subId = (string) Str::uuid();
        $username = 'redis_down_'.Str::random(6);

        $sync->syncSubscriber([
            'subscriber_id' => $subId,
            'username' => $username,
            'password' => 'fallback-secret',
            'rate_limit' => '20M/20M',
            'status' => 'active',
            'tenant_id' => $this->tenantA,
        ]);

        PostgresTenantGuc::set($this->tenantA);
        $dirRow = DB::table('aaa_user_directory')
            ->where('tenant_id', $this->tenantA)
            ->where('username', $username)
            ->first();
        $this->assertNotNull($dirRow);
        $this->assertSame($subId, (string) $dirRow->subscriber_id);

        $radcheckExists = DB::table('radcheck')
            ->where('tenant_id', $this->tenantA)
            ->where('subscriber_id', $subId)
            ->where('username', $username)
            ->where('attribute', 'SSHA-Password')
            ->exists();
        $this->assertTrue($radcheckExists);
    }
}
