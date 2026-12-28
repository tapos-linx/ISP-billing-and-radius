<?php

declare(strict_types=1);

namespace Tests\Feature\Network;

use App\Models\IpPool;
use App\Models\Nas;
use App\Models\Package;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Network\MikrotikImportPreviewService;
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
use InvalidArgumentException;
use Tests\TestCase;

class MikrotikImportPreviewTest extends TestCase
{
    /** @var list<int> */
    private array $createdNasIds = [];

    /** @var list<string> */
    private array $createdSubscriberIds = [];

    /** @var list<int> */
    private array $createdPackageIds = [];

    /** @var list<int> */
    private array $createdPoolIds = [];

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

        if ($this->createdSubscriberIds !== []) {
            DB::table('subscribers')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            $this->createdSubscriberIds = [];
        }

        if ($this->createdPackageIds !== []) {
            DB::table('packages')->whereIn('package_id', $this->createdPackageIds)->delete();
            $this->createdPackageIds = [];
        }

        if ($this->createdPoolIds !== []) {
            DB::table('ip_pools')->whereIn('id', $this->createdPoolIds)->delete();
            $this->createdPoolIds = [];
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

    public function test_normalized_preview_masks_passwords_and_detects_conflicts_and_warnings(): void
    {
        $tenant = $this->createTenant('preview-alpha');
        $nas = $this->createNas($tenant->id, '192.0.2.10', 'top-secret-radius', 'super-secret-api-pw');

        $this->createSubscriber($tenant->id, 'existing_user');
        $this->createPackage($tenant->id, '20M-Home');
        $this->createIpPool($tenant->id, 'pppoe_pool_main');

        // Also seed another tenant with the same username to prove conflict lookup is tenant-scoped.
        $otherTenant = $this->createTenant('preview-beta');
        $this->createSubscriber($otherTenant->id, 'other_tenant_only_user');

        $capturedLogs = [];
        Log::shouldReceive('info')->andReturnUsing(function (string $message, array $context = []) use (&$capturedLogs): void {
            $capturedLogs[] = ['message' => $message, 'context' => $context];
        });

        $snapshot = [
            'pppoe_secrets' => [
                [
                    '.id' => '*1',
                    'name' => 'existing_user',
                    'password' => 'PlainTextSecret123!',
                    'service' => 'pppoe',
                    'profile' => '20M-Home',
                    'remote-address' => '100.64.1.10',
                    'caller-id' => '00:11:22:33:44:55',
                    'disabled' => 'false',
                ],
                [
                    '.id' => '*2',
                    'name' => 'existing_user',
                    'password' => 'AnotherPlainSecret456!',
                    'service' => 'pppoe',
                    'profile' => 'missing-profile',
                    'disabled' => 'true',
                ],
                [
                    '.id' => '*3',
                    'name' => 'other_tenant_only_user',
                    'password' => '',
                    'service' => 'pppoe',
                    'profile' => '20M-Home',
                ],
            ],
            'ppp_profiles' => [
                [
                    '.id' => '*P1',
                    'name' => '20M-Home',
                    'rate-limit' => '20M/20M',
                    'local-address' => '100.64.1.1',
                    'remote-address' => 'pppoe_pool_main',
                    'only-one' => 'yes',
                ],
                [
                    '.id' => '*P2',
                    'name' => 'NoLimitProfile',
                    'remote-address' => 'nonexistent_pool',
                ],
            ],
            'ip_pools' => [
                [
                    '.id' => '*IP1',
                    'name' => 'pppoe_pool_main',
                    'ranges' => '100.64.1.2-100.64.1.254',
                ],
                [
                    '.id' => '*IP2',
                    'name' => 'empty_pool',
                    'ranges' => '',
                ],
            ],
        ];

        $service = app(MikrotikImportPreviewService::class);
        $preview = $service->previewForNas($nas, $snapshot);

        $this->assertSame('read_only_preview', $preview['mode']);
        $this->assertTrue($preview['dry_run']);
        $this->assertFalse($preview['writes_performed']);
        $this->assertSame($tenant->id, $preview['tenant_id']);
        $this->assertSame($nas->id, $preview['nas_id']);
        $this->assertSame('snapshot', $preview['source']);
        $this->assertSame(3, $preview['counts']['pppoe_secrets']);
        $this->assertSame(2, $preview['counts']['ppp_profiles']);
        $this->assertSame(2, $preview['counts']['ip_pools']);

        // Assert zero plaintext PPPoE passwords or NAS credentials appear in payload or logs.
        $encodedPayload = json_encode($preview, JSON_THROW_ON_ERROR);
        $encodedLogs = json_encode($capturedLogs, JSON_THROW_ON_ERROR);

        foreach (['PlainTextSecret123!', 'AnotherPlainSecret456!', 'top-secret-radius', 'super-secret-api-pw'] as $secret) {
            $this->assertStringNotContainsString($secret, $encodedPayload);
            $this->assertStringNotContainsString($secret, $encodedLogs);
        }

        // First secret: masked password, already exists in tenant.
        $this->assertArrayNotHasKey('password', $preview['pppoe_secrets'][0]);
        $this->assertTrue($preview['pppoe_secrets'][0]['password_present']);
        $this->assertSame('********', $preview['pppoe_secrets'][0]['password_masked']);
        $this->assertContains('already_exists', $preview['pppoe_secrets'][0]['conflicts']);

        // Second secret: duplicate in payload + unknown profile.
        $this->assertContains('duplicate_in_payload', $preview['pppoe_secrets'][1]['conflicts']);
        $this->assertContains('unknown_profile', $preview['pppoe_secrets'][1]['warnings']);
        $this->assertTrue($preview['pppoe_secrets'][1]['disabled']);

        // Third secret: NOT a conflict because 'other_tenant_only_user' belongs to another tenant; empty password warned.
        $this->assertSame([], $preview['pppoe_secrets'][2]['conflicts']);
        $this->assertFalse($preview['pppoe_secrets'][2]['password_present']);
        $this->assertNull($preview['pppoe_secrets'][2]['password_masked']);
        $this->assertContains('missing_password', $preview['pppoe_secrets'][2]['warnings']);

        // Profile & pool conflict/warning assertions.
        $this->assertContains('already_exists', $preview['ppp_profiles'][0]['conflicts']);
        $this->assertContains('missing_rate_limit', $preview['ppp_profiles'][1]['warnings']);
        $this->assertContains('unknown_remote_pool', $preview['ppp_profiles'][1]['warnings']);
        $this->assertContains('already_exists', $preview['ip_pools'][0]['conflicts']);
        $this->assertContains('missing_pool_ranges', $preview['ip_pools'][1]['warnings']);
    }

    public function test_read_only_enforcement_blocks_mutating_paths_and_performs_zero_db_writes(): void
    {
        $service = app(MikrotikImportPreviewService::class);

        $forbiddenPaths = [
            '/ppp/secret/add',
            '/ppp/secret/set',
            '/ppp/secret/remove',
            '/ppp/profile/add',
            '/ip/pool/add',
            '/ip/pool/delete',
            '/system/script/run',
            '/export',
            '/ip/firewall/address-list',
            '/ppp/active',
        ];

        foreach ($forbiddenPaths as $path) {
            try {
                $service->assertReadOnlyPath($path);
                $this->fail("Expected InvalidArgumentException for forbidden path: {$path}");
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }

        // Verify simulated RouterOS REST mode only issues HTTP GET requests to allowlisted paths
        // and performs zero mutations to database tables.
        Config::set('mikrotik.mock', false);

        $tenant = $this->createTenant('preview-ro');
        $nas = $this->createNas($tenant->id, '192.0.2.20', 'rad-secret-ro', 'api-pass-ro');
        $originalLastSynced = DB::table('nas')->where('id', $nas->id)->value('last_synced_at');
        $originalSyncStatus = DB::table('nas')->where('id', $nas->id)->value('sync_status');

        $beforeCounts = $this->tableCountsForTenant($tenant->id);

        Http::fake([
            'https://192.0.2.20:8728/rest/ppp/secret' => Http::response([
                [
                    '.id' => '*1',
                    'name' => 'ro_user_1',
                    'password' => 'NeverLeakThisPw!',
                    'service' => 'pppoe',
                    'profile' => '10M-Basic',
                ],
            ], 200),
            'https://192.0.2.20:8728/rest/ppp/profile' => Http::response([
                [
                    '.id' => '*P1',
                    'name' => '10M-Basic',
                    'rate-limit' => '10M/10M',
                    'remote-address' => 'pool_ro',
                ],
            ], 200),
            'https://192.0.2.20:8728/rest/ip/pool' => Http::response([
                [
                    '.id' => '*IP1',
                    'name' => 'pool_ro',
                    'ranges' => '100.64.2.2-100.64.2.254',
                ],
            ], 200),
        ]);

        $preview = $service->previewForNas($nas);

        $this->assertSame('routeros_rest', $preview['source']);
        $this->assertFalse($preview['writes_performed']);
        $this->assertSame(1, $preview['counts']['pppoe_secrets']);
        $this->assertSame('********', $preview['pppoe_secrets'][0]['password_masked']);
        $this->assertStringNotContainsString('NeverLeakThisPw!', json_encode($preview, JSON_THROW_ON_ERROR));

        // Assert every outbound HTTP call was strictly GET and to an allowlisted path.
        $recordedPaths = [];
        Http::assertSentCount(3);
        Http::assertSent(function (HttpClientRequest $request) use (&$recordedPaths): bool {
            $this->assertSame('GET', $request->method());
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $this->assertStringStartsWith('/rest/', $path);
            $routerPath = substr($path, strlen('/rest'));
            $this->assertContains($routerPath, MikrotikImportPreviewService::READ_ONLY_PATHS);
            $recordedPaths[] = $routerPath;

            return true;
        });

        sort($recordedPaths);
        $expectedPaths = MikrotikImportPreviewService::READ_ONLY_PATHS;
        sort($expectedPaths);
        $this->assertSame($expectedPaths, $recordedPaths);

        // Assert zero DB writes across NAS, subscribers, packages, pools, and RADIUS tables.
        $this->assertSame($beforeCounts, $this->tableCountsForTenant($tenant->id));
        $this->assertSame($originalLastSynced, DB::table('nas')->where('id', $nas->id)->value('last_synced_at'));
        $this->assertSame($originalSyncStatus, DB::table('nas')->where('id', $nas->id)->value('sync_status'));
    }

    public function test_endpoint_blocks_cross_tenant_and_unauthorized_access(): void
    {
        $tenantA = $this->createTenant('preview-tenant-a');
        $tenantB = $this->createTenant('preview-tenant-b');

        $nasA = $this->createNas($tenantA->id, '192.0.2.31', 'rad-a', 'api-a');
        $nasB = $this->createNas($tenantB->id, '192.0.2.32', 'rad-b', 'api-b');

        $nocA = $this->createUser($tenantA->id, RbacService::ROLE_NOC_ENGINEER);
        $clerkA = $this->createUser($tenantA->id, RbacService::ROLE_BILLING_CLERK);
        $superAdmin = $this->createUser($tenantA->id, RbacService::ROLE_SUPER_ADMIN);

        // Unauthenticated request -> 401
        $this->getJson("/api/v1/network/mikrotik/{$nasA->id}/import-preview")
            ->assertStatus(401);

        // Unauthorized role (BillingClerk lacks nas.view) -> 403
        $this->actingAsToken($clerkA)
            ->getJson("/api/v1/network/mikrotik/{$nasA->id}/import-preview")
            ->assertStatus(403);

        // Cross-tenant NAS lookup without tenant_id override -> 404 (not leaked)
        $this->actingAsToken($nocA)
            ->getJson("/api/v1/network/mikrotik/{$nasB->id}/import-preview")
            ->assertStatus(404);

        // Cross-tenant tenant_id query override -> 403
        $this->actingAsToken($nocA)
            ->getJson("/api/v1/network/mikrotik/{$nasB->id}/import-preview?tenant_id={$tenantB->id}")
            ->assertStatus(403);

        // Authorized same-tenant NOC engineer -> 200 with masked mock preview
        $response = $this->actingAsToken($nocA)
            ->getJson("/api/v1/network/mikrotik/{$nasA->id}/import-preview")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.mode', 'read_only_preview')
            ->assertJsonPath('data.dry_run', true)
            ->assertJsonPath('data.writes_performed', false)
            ->assertJsonPath('data.tenant_id', $tenantA->id)
            ->assertJsonPath('data.nas_id', $nasA->id)
            ->assertJsonPath('data.source', 'mock');

        $this->assertStringNotContainsString('mock-secret-never-exposed-1', (string) $response->getContent());
        $this->assertStringNotContainsString('rad-a', (string) $response->getContent());
        $this->assertStringNotContainsString('api-a', (string) $response->getContent());

        // SuperAdmin with explicit tenant_id -> 200
        $this->actingAsToken($superAdmin)
            ->getJson("/api/v1/network/mikrotik/{$nasB->id}/import-preview?tenant_id={$tenantB->id}")
            ->assertOk()
            ->assertJsonPath('data.tenant_id', $tenantB->id)
            ->assertJsonPath('data.nas_id', $nasB->id);
    }

    /**
     * @return array<string, int>
     */
    private function tableCountsForTenant(int $tenantId): array
    {
        PostgresTenantGuc::setSuperAdmin(true);

        return [
            'subscribers' => (int) DB::table('subscribers')->where('tenant_id', $tenantId)->count(),
            'packages' => (int) DB::table('packages')->where('tenant_id', $tenantId)->count(),
            'ip_pools' => (int) DB::table('ip_pools')->where('tenant_id', $tenantId)->count(),
            'radcheck' => (int) DB::table('radcheck')->where('tenant_id', $tenantId)->count(),
            'radreply' => (int) DB::table('radreply')->where('tenant_id', $tenantId)->count(),
            'radusergroup' => (int) DB::table('radusergroup')->count(),
        ];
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

    private function createPackage(int $tenantId, string $name): Package
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $package = Package::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'name' => $name,
            'rate_limit' => '20M/20M',
            'price_bdt' => '1000.00',
            'validity_days' => 30,
            'data_limit_gb' => 0,
            'created_at' => now(),
        ]);

        $this->createdPackageIds[] = (int) $package->package_id;

        return $package;
    }

    private function createIpPool(int $tenantId, string $poolName): IpPool
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $pool = IpPool::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'pool_name' => $poolName,
            'subnet_cidr' => '100.64.1.0/24',
            'gateway_ip' => '100.64.1.1',
            'range_start' => '100.64.1.2',
            'range_end' => '100.64.1.254',
            'total_ips' => 253,
            'allocated_ips' => 0,
            'status' => 'active',
        ]);

        $this->createdPoolIds[] = (int) $pool->id;

        return $pool;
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
