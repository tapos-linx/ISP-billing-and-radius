<?php

declare(strict_types=1);

namespace Tests\Feature\Network;

use App\Models\Nas;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Network\MikrotikImportPreviewService;
use App\Services\Network\MikrotikRadiusDiffService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class MikrotikRadiusDiffTest extends TestCase
{
    /** @var list<int> */
    private array $createdNasIds = [];

    /** @var list<string> */
    private array $createdSubscriberIds = [];

    /** @var list<string> */
    private array $createdRadUsernames = [];

    /** @var list<int> */
    private array $createdUserIds = [];

    /** @var list<int> */
    private array $createdTenantIds = [];

    /** @var array<int, string> */
    private array $plainTokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('mikrotik.mock', true);
    }

    protected function tearDown(): void
    {
        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(true);
        $tenantContext->setTenantId(null);
        PostgresTenantGuc::setSuperAdmin(true);

        if ($this->createdRadUsernames !== []) {
            DB::table('radusergroup')->whereIn('username', $this->createdRadUsernames)->delete();
            $this->createdRadUsernames = [];
        }

        if ($this->createdSubscriberIds !== []) {
            DB::table('radcheck')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            DB::table('radreply')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            DB::table('subscribers')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            $this->createdSubscriberIds = [];
        }

        if ($this->createdNasIds !== []) {
            DB::table('nas')->whereIn('id', $this->createdNasIds)->delete();
            $this->createdNasIds = [];
        }

        if ($this->createdUserIds !== []) {
            DB::table('users')->whereIn('id', $this->createdUserIds)->delete();
            $this->createdUserIds = [];
        }

        if ($this->createdTenantIds !== []) {
            DB::table('tenants')->whereIn('id', $this->createdTenantIds)->delete();
            $this->createdTenantIds = [];
        }

        parent::tearDown();
    }

    public function test_diff_classifies_all_buckets_redacts_secrets_and_performs_zero_db_mutations(): void
    {
        $tenantA = $this->createTenant('diff-alpha');
        $tenantB = $this->createTenant('diff-beta');

        $nasA = $this->createNas($tenantA->id, '192.0.2.51', 'nas-rad-secret-a', 'nas-api-pass-a');

        // 1. Unchanged user: matching SSHA password, rate-limit, pool, and radusergroup.
        $unchangedSub = $this->createSubscriber($tenantA->id, 'user_unchanged');
        $unchangedPlainPw = 'UnchangedPlainSecret#1';
        $unchangedSsha = $this->makeSsha($unchangedPlainPw);
        $this->seedRadcheck($tenantA->id, $unchangedSub->subscriber_id, 'user_unchanged', 'SSHA-Password', $unchangedSsha);
        $this->seedRadreply($tenantA->id, $unchangedSub->subscriber_id, 'user_unchanged', 'Mikrotik-Rate-Limit', '20M/20M');
        $this->seedRadreply($tenantA->id, $unchangedSub->subscriber_id, 'user_unchanged', 'Framed-Pool', 'pool_main');
        $this->seedRadusergroup('user_unchanged', '20M-Home');

        // 2. To-update user (attribute + password mismatch + disabled drift).
        $updateSub = $this->createSubscriber($tenantA->id, 'user_drift');
        $driftRadiusPw = 'OldRadiusSecret#2';
        $driftRadiusSsha = $this->makeSsha($driftRadiusPw);
        $driftMikrotikPw = 'NewMikrotikSecret#2';
        $this->seedRadcheck($tenantA->id, $updateSub->subscriber_id, 'user_drift', 'SSHA-Password', $driftRadiusSsha);
        $this->seedRadreply($tenantA->id, $updateSub->subscriber_id, 'user_drift', 'Mikrotik-Rate-Limit', '10M/10M');
        $this->seedRadreply($tenantA->id, $updateSub->subscriber_id, 'user_drift', 'Framed-Pool', 'pool_old');
        $this->seedRadreply($tenantA->id, $updateSub->subscriber_id, 'user_drift', 'Framed-IP-Address', '100.64.9.99');

        // 3. To-update user (legacy Cleartext-Password matching MikroTik secret -> flagged for migration, never leaked).
        $legacySub = $this->createSubscriber($tenantA->id, 'user_legacy_pw');
        $legacyPlainPw = 'LegacyClearSecret#3';
        $this->seedRadcheck($tenantA->id, $legacySub->subscriber_id, 'user_legacy_pw', 'Cleartext-Password', $legacyPlainPw);
        $this->seedRadreply($tenantA->id, $legacySub->subscriber_id, 'user_legacy_pw', 'Mikrotik-Rate-Limit', '20M/20M');
        $this->seedRadreply($tenantA->id, $legacySub->subscriber_id, 'user_legacy_pw', 'Framed-Pool', 'pool_main');

        // 4. Orphaned user in Tenant A FreeRADIUS (absent from MikroTik snapshot).
        $orphanSub = $this->createSubscriber($tenantA->id, 'user_orphaned');
        $orphanPw = 'OrphanSecret#4';
        $orphanSsha = $this->makeSsha($orphanPw);
        $this->seedRadcheck($tenantA->id, $orphanSub->subscriber_id, 'user_orphaned', 'SSHA-Password', $orphanSsha);
        $this->seedRadreply($tenantA->id, $orphanSub->subscriber_id, 'user_orphaned', 'Mikrotik-Rate-Limit', '5M/5M');
        $this->seedRadreply($tenantA->id, $orphanSub->subscriber_id, 'user_orphaned', 'Framed-Pool', 'pool_legacy');

        // 5. Tenant B user in FreeRADIUS — MUST NOT appear in Tenant A's diff or orphaned_in_radius.
        $tenantBSub = $this->createSubscriber($tenantB->id, 'tenant_b_only_user');
        $tenantBPw = 'TenantBSecret#5';
        $this->seedRadcheck($tenantB->id, $tenantBSub->subscriber_id, 'tenant_b_only_user', 'SSHA-Password', $this->makeSsha($tenantBPw));
        $this->seedRadreply($tenantB->id, $tenantBSub->subscriber_id, 'tenant_b_only_user', 'Mikrotik-Rate-Limit', '100M/100M');

        $beforeCountsA = $this->tableCountsForTenant($tenantA->id);
        $beforeCountsB = $this->tableCountsForTenant($tenantB->id);

        $capturedLogs = [];
        Log::shouldReceive('info')->andReturnUsing(function (string $message, array $context = []) use (&$capturedLogs): void {
            $capturedLogs[] = ['message' => $message, 'context' => $context];
        });

        $createPlainPw = 'CreateOnlySecret#6';
        $snapshot = [
            'pppoe_secrets' => [
                [
                    '.id' => '*1',
                    'name' => 'user_unchanged',
                    'password' => $unchangedPlainPw,
                    'service' => 'pppoe',
                    'profile' => '20M-Home',
                    'disabled' => 'false',
                ],
                [
                    '.id' => '*2',
                    'name' => 'user_drift',
                    'password' => $driftMikrotikPw,
                    'service' => 'pppoe',
                    'profile' => '50M-Pro',
                    'remote-address' => '100.64.10.50',
                    'caller-id' => 'AA:BB:CC:DD:EE:FF',
                    'disabled' => 'true',
                ],
                [
                    '.id' => '*3',
                    'name' => 'user_legacy_pw',
                    'password' => $legacyPlainPw,
                    'service' => 'pppoe',
                    'profile' => '20M-Home',
                    'disabled' => 'false',
                ],
                [
                    '.id' => '*4',
                    'name' => 'user_to_create',
                    'password' => $createPlainPw,
                    'service' => 'pppoe',
                    'profile' => '50M-Pro',
                    'disabled' => 'false',
                ],
            ],
            'ppp_profiles' => [
                [
                    '.id' => '*P1',
                    'name' => '20M-Home',
                    'rate-limit' => '20M/20M',
                    'remote-address' => 'pool_main',
                ],
                [
                    '.id' => '*P2',
                    'name' => '50M-Pro',
                    'rate-limit' => '50M/50M',
                    'remote-address' => 'pool_pro',
                ],
            ],
            'ip_pools' => [
                ['.id' => '*IP1', 'name' => 'pool_main', 'ranges' => '100.64.1.2-100.64.1.254'],
                ['.id' => '*IP2', 'name' => 'pool_pro', 'ranges' => '100.64.2.2-100.64.2.254'],
            ],
        ];

        $report = app(MikrotikRadiusDiffService::class)->diffForNas($nasA, $snapshot);

        $this->assertSame('dry_run_diff', $report['mode']);
        $this->assertTrue($report['dry_run']);
        $this->assertFalse($report['writes_performed']);
        $this->assertSame($tenantA->id, $report['tenant_id']);
        $this->assertSame($nasA->id, $report['nas_id']);
        $this->assertSame('snapshot', $report['source']);

        // Summary counts.
        $this->assertSame([
            'mikrotik_users' => 4,
            'radius_users' => 4,
            'to_create' => 1,
            'to_update' => 2,
            'unchanged' => 1,
            'orphaned_in_radius' => 1,
        ], $report['summary']);

        // to_create bucket.
        $this->assertSame(['user_to_create'], array_column($report['to_create'], 'username'));
        $this->assertSame('missing_in_radius', $report['to_create'][0]['password_status']);
        $this->assertSame('50M/50M', $report['to_create'][0]['desired']['rate_limit']);
        $this->assertSame('pool_pro', $report['to_create'][0]['desired']['framed_pool']);

        // unchanged bucket.
        $this->assertSame(['user_unchanged'], array_column($report['unchanged'], 'username'));
        $this->assertSame('matches', $report['unchanged'][0]['password_status']);

        // to_update bucket (sorted deterministically by username).
        $this->assertSame(['user_drift', 'user_legacy_pw'], array_column($report['to_update'], 'username'));

        $driftEntry = $report['to_update'][0];
        $this->assertSame('mismatch', $driftEntry['password_status']);
        $driftFields = array_column($driftEntry['changes'], 'field');
        $this->assertContains('password', $driftFields);
        $this->assertContains('auth_type', $driftFields);
        $this->assertContains('calling_station_id', $driftFields);
        $this->assertContains('rate_limit', $driftFields);
        $this->assertContains('framed_pool', $driftFields);
        $this->assertContains('framed_ip_address', $driftFields);

        $legacyEntry = $report['to_update'][1];
        $this->assertSame('legacy_cleartext_match', $legacyEntry['password_status']);
        $this->assertSame(['password'], array_column($legacyEntry['changes'], 'field'));
        $this->assertSame('Cleartext-Password (redacted)', $legacyEntry['changes'][0]['from']);

        // orphaned_in_radius bucket (Tenant A only — Tenant B MUST NOT leak).
        $this->assertSame(['user_orphaned'], array_column($report['orphaned_in_radius'], 'username'));
        $this->assertContains('SSHA-Password (redacted)', $report['orphaned_in_radius'][0]['radcheck_attributes']);
        $this->assertSame('5M/5M', $report['orphaned_in_radius'][0]['radreply_summary']['rate_limit']);
        $this->assertSame('pool_legacy', $report['orphaned_in_radius'][0]['radreply_summary']['framed_pool']);

        // Assert zero plaintext passwords, SSHA hashes, or NAS credentials in payload or logs.
        $encodedReport = json_encode($report, JSON_THROW_ON_ERROR);
        $encodedLogs = json_encode($capturedLogs, JSON_THROW_ON_ERROR);
        $forbiddenSecrets = [
            $unchangedPlainPw,
            $unchangedSsha,
            $driftRadiusPw,
            $driftRadiusSsha,
            $driftMikrotikPw,
            $legacyPlainPw,
            $orphanPw,
            $orphanSsha,
            $tenantBPw,
            'tenant_b_only_user',
            'nas-rad-secret-a',
            'nas-api-pass-a',
        ];
        foreach ($forbiddenSecrets as $secret) {
            $this->assertStringNotContainsString($secret, $encodedReport);
            $this->assertStringNotContainsString($secret, $encodedLogs);
        }

        // Assert zero DB mutations across both tenants.
        $this->assertSame($beforeCountsA, $this->tableCountsForTenant($tenantA->id));
        $this->assertSame($beforeCountsB, $this->tableCountsForTenant($tenantB->id));
    }

    public function test_routeros_rest_diff_is_strictly_read_only_get_and_mutates_nothing(): void
    {
        Config::set('mikrotik.mock', false);

        $tenant = $this->createTenant('diff-rest-ro');
        $nas = $this->createNas($tenant->id, '192.0.2.60', 'rad-sec-rest', 'api-pass-rest');
        $sub = $this->createSubscriber($tenant->id, 'rest_user_1');
        $plainPw = 'RestUserSecret#99';
        $ssha = $this->makeSsha($plainPw);
        $this->seedRadcheck($tenant->id, $sub->subscriber_id, 'rest_user_1', 'SSHA-Password', $ssha);
        $this->seedRadreply($tenant->id, $sub->subscriber_id, 'rest_user_1', 'Mikrotik-Rate-Limit', '10M/10M');
        $this->seedRadreply($tenant->id, $sub->subscriber_id, 'rest_user_1', 'Framed-Pool', 'pool_rest');

        $beforeCounts = $this->tableCountsForTenant($tenant->id);

        Http::fake([
            'https://192.0.2.60:8728/rest/ppp/secret' => Http::response([
                [
                    '.id' => '*1',
                    'name' => 'rest_user_1',
                    'password' => $plainPw,
                    'service' => 'pppoe',
                    'profile' => '10M-Basic',
                ],
                [
                    '.id' => '*2',
                    'name' => 'rest_user_new',
                    'password' => 'NewRestSecret#100',
                    'service' => 'pppoe',
                    'profile' => '10M-Basic',
                ],
            ], 200),
            'https://192.0.2.60:8728/rest/ppp/profile' => Http::response([
                [
                    '.id' => '*P1',
                    'name' => '10M-Basic',
                    'rate-limit' => '10M/10M',
                    'remote-address' => 'pool_rest',
                ],
            ], 200),
            'https://192.0.2.60:8728/rest/ip/pool' => Http::response([
                [
                    '.id' => '*IP1',
                    'name' => 'pool_rest',
                    'ranges' => '100.64.5.2-100.64.5.254',
                ],
            ], 200),
        ]);

        $report = app(MikrotikRadiusDiffService::class)->diffForNas($nas);

        $this->assertSame('routeros_rest', $report['source']);
        $this->assertFalse($report['writes_performed']);
        $this->assertSame(1, $report['summary']['unchanged']);
        $this->assertSame(1, $report['summary']['to_create']);

        $encoded = json_encode($report, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($plainPw, $encoded);
        $this->assertStringNotContainsString($ssha, $encoded);
        $this->assertStringNotContainsString('NewRestSecret#100', $encoded);

        Http::assertSentCount(3);
        Http::assertSent(function (HttpClientRequest $request): bool {
            $this->assertSame('GET', $request->method());
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $routerPath = substr($path, strlen('/rest'));
            $this->assertContains($routerPath, MikrotikImportPreviewService::READ_ONLY_PATHS);

            return true;
        });

        $this->assertSame($beforeCounts, $this->tableCountsForTenant($tenant->id));
    }

    public function test_endpoint_blocks_cross_tenant_and_unauthorized_access_and_redacts_response(): void
    {
        $tenantA = $this->createTenant('diff-http-a');
        $tenantB = $this->createTenant('diff-http-b');

        $nasA = $this->createNas($tenantA->id, '192.0.2.71', 'rad-http-a', 'api-http-a');
        $nasB = $this->createNas($tenantB->id, '192.0.2.72', 'rad-http-b', 'api-http-b');

        $subA = $this->createSubscriber($tenantA->id, 'http_orphan_a');
        $orphanPwA = 'HttpOrphanSecretA!';
        $this->seedRadcheck($tenantA->id, $subA->subscriber_id, 'http_orphan_a', 'Cleartext-Password', $orphanPwA);
        $this->seedRadreply($tenantA->id, $subA->subscriber_id, 'http_orphan_a', 'Mikrotik-Rate-Limit', '15M/15M');

        $subB = $this->createSubscriber($tenantB->id, 'http_secret_b');
        $orphanPwB = 'HttpOrphanSecretB!';
        $this->seedRadcheck($tenantB->id, $subB->subscriber_id, 'http_secret_b', 'Cleartext-Password', $orphanPwB);

        $nocA = $this->createUser($tenantA->id, RbacService::ROLE_NOC_ENGINEER);
        $clerkA = $this->createUser($tenantA->id, RbacService::ROLE_BILLING_CLERK);
        $superAdmin = $this->createUser($tenantA->id, RbacService::ROLE_SUPER_ADMIN);

        // Unauthenticated -> 401
        $this->getJson("/api/v1/network/mikrotik/{$nasA->id}/radius-diff")
            ->assertStatus(401);

        // Unauthorized role (BillingClerk lacks nas.view) -> 403
        $this->actingAsToken($clerkA)
            ->getJson("/api/v1/network/mikrotik/{$nasA->id}/radius-diff")
            ->assertStatus(403);

        // Cross-tenant NAS lookup without tenant_id override -> 404
        $this->actingAsToken($nocA)
            ->getJson("/api/v1/network/mikrotik/{$nasB->id}/radius-diff")
            ->assertStatus(404);

        // Cross-tenant tenant_id query override -> 403
        $this->actingAsToken($nocA)
            ->getJson("/api/v1/network/mikrotik/{$nasB->id}/radius-diff?tenant_id={$tenantB->id}")
            ->assertStatus(403);

        // Authorized same-tenant NOC engineer -> 200 with redacted dry-run diff
        $response = $this->actingAsToken($nocA)
            ->getJson("/api/v1/network/mikrotik/{$nasA->id}/radius-diff")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.mode', 'dry_run_diff')
            ->assertJsonPath('data.dry_run', true)
            ->assertJsonPath('data.writes_performed', false)
            ->assertJsonPath('data.tenant_id', $tenantA->id)
            ->assertJsonPath('data.nas_id', $nasA->id)
            ->assertJsonPath('data.summary.orphaned_in_radius', 1)
            ->assertJsonPath('data.orphaned_in_radius.0.username', 'http_orphan_a');

        $content = (string) $response->getContent();
        foreach ([$orphanPwA, $orphanPwB, 'http_secret_b', 'mock-secret-never-exposed-1', 'rad-http-a', 'api-http-a'] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }

        // SuperAdmin with explicit tenant_id -> 200 scoped to Tenant B only
        $superResponse = $this->actingAsToken($superAdmin)
            ->getJson("/api/v1/network/mikrotik/{$nasB->id}/radius-diff?tenant_id={$tenantB->id}")
            ->assertOk()
            ->assertJsonPath('data.tenant_id', $tenantB->id)
            ->assertJsonPath('data.nas_id', $nasB->id)
            ->assertJsonPath('data.orphaned_in_radius.0.username', 'http_secret_b');

        $this->assertStringNotContainsString('http_orphan_a', (string) $superResponse->getContent());
        $this->assertStringNotContainsString($orphanPwB, (string) $superResponse->getContent());
    }

    /**
     * @return array<string, int>
     */
    private function tableCountsForTenant(int $tenantId): array
    {
        PostgresTenantGuc::setSuperAdmin(true);

        return [
            'subscribers' => (int) DB::table('subscribers')->where('tenant_id', $tenantId)->count(),
            'radcheck' => (int) DB::table('radcheck')->where('tenant_id', $tenantId)->count(),
            'radreply' => (int) DB::table('radreply')->where('tenant_id', $tenantId)->count(),
            'radusergroup' => (int) DB::table('radusergroup')->count(),
            'nas' => (int) DB::table('nas')->where('tenant_id', $tenantId)->count(),
        ];
    }

    private function makeSsha(string $password): string
    {
        $salt = random_bytes(8);

        return '{SSHA}'.base64_encode(sha1($password.$salt, true).$salt);
    }

    private function seedRadcheck(int $tenantId, string $subscriberId, string $username, string $attribute, string $value): void
    {
        PostgresTenantGuc::setSuperAdmin(true);

        DB::table('radcheck')->insert([
            'tenant_id' => $tenantId,
            'subscriber_id' => $subscriberId,
            'username' => $username,
            'attribute' => $attribute,
            'op' => ':=',
            'value' => $value,
        ]);
    }

    private function seedRadreply(int $tenantId, string $subscriberId, string $username, string $attribute, string $value): void
    {
        PostgresTenantGuc::setSuperAdmin(true);

        DB::table('radreply')->insert([
            'tenant_id' => $tenantId,
            'subscriber_id' => $subscriberId,
            'username' => $username,
            'attribute' => $attribute,
            'op' => ':=',
            'value' => $value,
        ]);
    }

    private function seedRadusergroup(string $username, string $groupname): void
    {
        PostgresTenantGuc::setSuperAdmin(true);

        DB::table('radusergroup')->insert([
            'username' => $username,
            'groupname' => $groupname,
            'priority' => 1,
        ]);

        $this->createdRadUsernames[] = $username;
    }

    private function createTenant(string $slugPrefix): Tenant
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $tenant = Tenant::create([
            'name' => 'ISP '.$slugPrefix,
            'slug' => $slugPrefix.'-'.Str::lower(Str::random(6)),
            'btrc_license_number' => 'BTRC-'.Str::upper(Str::random(6)),
            'status' => 'active',
        ]);

        $this->createdTenantIds[] = (int) $tenant->id;

        return $tenant;
    }

    private function createNas(int $tenantId, string $nasname, string $radiusSecret, string $apiPassword): Nas
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $nas = Nas::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'nasname' => $nasname,
            'shortname' => 'mikrotik-'.Str::lower(Str::random(4)),
            'type' => 'other',
            'ports' => 0,
            'secret' => $radiusSecret,
            'coa_port' => 3799,
            'description' => 'Test MikroTik Router',
            'vendor' => 'mikrotik',
            'vendor_type' => 'mikrotik',
            'api_host' => $nasname,
            'api_port' => 8728,
            'api_username' => 'readonly_api',
            'api_password_encrypted' => Crypt::encryptString($apiPassword),
            'api_use_tls' => true,
        ]);

        $this->createdNasIds[] = (int) $nas->id;

        return $nas;
    }

    private function createSubscriber(int $tenantId, string $username): Subscriber
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $subscriber = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'username' => $username,
            'phone_number' => '01700000000',
            'status' => 'active',
            'created_at' => now(),
        ]);

        $this->createdSubscriberIds[] = (string) $subscriber->subscriber_id;

        return $subscriber;
    }

    private function createUser(?int $tenantId, string $role): User
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $user = User::create([
            'tenant_id' => $tenantId,
            'name' => 'Test '.$role,
            'email' => strtolower($role).'-'.Str::lower(Str::random(6)).'@example.test',
            'password' => bcrypt('password-not-used'),
            'role' => $role,
            'status' => 'active',
        ]);
        $plainToken = Str::random(64);
        $user->api_token = $plainToken;
        $user->save();

        $this->createdUserIds[] = (int) $user->id;
        $this->plainTokens[(int) $user->id] = $plainToken;

        return $user;
    }

    private function actingAsToken(User $user): self
    {
        $tenantContext = app(TenantContext::class);
        $isSuperAdmin = app(RbacService::class)->normalizeRole((string) $user->role) === RbacService::ROLE_SUPER_ADMIN;
        $tenantContext->setSuperAdmin($isSuperAdmin);
        $tenantContext->setTenantId($user->tenant_id !== null ? (int) $user->tenant_id : null);

        return $this->withHeaders([
            'Authorization' => 'Bearer '.($this->plainTokens[(int) $user->id] ?? ''),
        ]);
    }
}
