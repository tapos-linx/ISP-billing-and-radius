<?php

declare(strict_types=1);

namespace Tests\Feature\Network;

use App\Models\FiberPath;
use App\Models\Olt;
use App\Models\Pop;
use App\Models\Splitter;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class NetworkMapEndpointTest extends TestCase
{
    /** @var list<string> */
    private array $createdSubscriberIds = [];

    /** @var list<int> */
    private array $createdFiberPathIds = [];

    /** @var list<int> */
    private array $createdSplitterIds = [];

    /** @var list<int> */
    private array $createdOltIds = [];

    /** @var list<int> */
    private array $createdPopIds = [];

    /** @var list<int> */
    private array $createdUserIds = [];

    /** @var list<int> */
    private array $createdTenantIds = [];

    /** @var array<int, string> */
    private array $plainTokens = [];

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

        if ($this->createdFiberPathIds !== []) {
            DB::table('fiber_paths')->whereIn('id', $this->createdFiberPathIds)->delete();
            $this->createdFiberPathIds = [];
        }

        if ($this->createdSplitterIds !== []) {
            DB::table('splitters')->whereIn('id', $this->createdSplitterIds)->delete();
            $this->createdSplitterIds = [];
        }

        if ($this->createdOltIds !== []) {
            DB::table('olts')->whereIn('id', $this->createdOltIds)->delete();
            $this->createdOltIds = [];
        }

        if ($this->createdPopIds !== []) {
            DB::table('pops')->whereIn('id', $this->createdPopIds)->delete();
            $this->createdPopIds = [];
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

    public function test_read_only_map_returns_tenant_scoped_topology_with_exact_decimal_string_coords_and_zero_mutations(): void
    {
        $tenantA = $this->createTenant('map-alpha');
        $tenantB = $this->createTenant('map-beta');

        $popA = $this->createPop($tenantA->id, 'POP-A1', '23.8103310', '90.4125181');
        $oltA = $this->createOlt($tenantA->id, $popA->id, 'OLT-A1', '23.8112345', '90.4134567', 'secret-snmp-comm-A', 'secret-olt-auth-A');
        $splitterA = $this->createSplitter($tenantA->id, $oltA->id, 'SPL-A1', '23.8123456', '90.4145678');
        $pathA = $this->createFiberPath($tenantA->id, 'FP-A1', 'pop', $popA->id, 'olt', $oltA->id, [
            ['90.4125181', '23.8103310'],
            ['90.4134567', '23.8112345'],
        ]);

        $subA1 = $this->createSubscriber($tenantA->id, 'alpha_sub_1', 'active', '01712345678', $oltA->id, $splitterA->id, '23.8130001', '90.4150002');
        $this->createSubscriber($tenantA->id, 'alpha_sub_2', 'suspended', '01898765432', $oltA->id, null, '23.8140003', '90.4160004');
        // Subscriber without coordinates should not appear in geo-points
        $this->createSubscriber($tenantA->id, 'alpha_no_geo', 'active', '01900000000', $oltA->id, $splitterA->id, null, null);

        // Tenant B data must never leak into Tenant A map
        $popB = $this->createPop($tenantB->id, 'POP-B1', '22.3568510', '91.7831819');
        $oltB = $this->createOlt($tenantB->id, $popB->id, 'OLT-B1', '22.3570000', '91.7840000', 'secret-snmp-comm-B', 'secret-olt-auth-B');
        $this->createSubscriber($tenantB->id, 'beta_sub_1', 'active', '01755556666', $oltB->id, null, '22.3580000', '91.7850000');

        $nocA = $this->createUser($tenantA->id, RbacService::ROLE_NOC_ENGINEER);

        $beforeCounts = $this->tableCountsForTenant($tenantA->id);

        $response = $this->actingAsToken($nocA)
            ->getJson('/api/v1/network/map?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.mode', 'read_only')
            ->assertJsonPath('data.tenant_id', $tenantA->id)
            ->assertJsonPath('data.counts.pops', 1)
            ->assertJsonPath('data.counts.olts', 1)
            ->assertJsonPath('data.counts.splitters', 1)
            ->assertJsonPath('data.counts.fiber_paths', 1)
            ->assertJsonPath('data.counts.subscribers_geo', 2)
            ->assertJsonPath('data.subscribers.pagination.per_page', 1)
            ->assertJsonPath('data.subscribers.pagination.total', 2)
            ->assertJsonPath('data.subscribers.pagination.last_page', 2);

        $data = $response->json('data');

        // Exact decimal string coordinates (no float drift)
        $this->assertSame('23.8103310', $data['pops'][0]['latitude']);
        $this->assertSame('90.4125181', $data['pops'][0]['longitude']);
        $this->assertSame('23.8112345', $data['olts'][0]['latitude']);
        $this->assertSame('90.4134567', $data['olts'][0]['longitude']);
        $this->assertSame('23.8123456', $data['splitters'][0]['latitude']);
        $this->assertSame('90.4145678', $data['splitters'][0]['longitude']);
        $this->assertSame('90.4125181', $data['fiber_paths'][0]['geometry']['coordinates'][0][0]);
        $this->assertSame('23.8103310', $data['fiber_paths'][0]['geometry']['coordinates'][0][1]);
        $this->assertCount(1, $data['subscribers']['data']);
        $this->assertIsString($data['subscribers']['data'][0]['latitude']);
        $this->assertIsString($data['subscribers']['data'][0]['longitude']);

        // Never leak secrets, full phone numbers, or cross-tenant data
        $rawContent = (string) $response->getContent();
        foreach ([
            'secret-snmp-comm-A',
            'secret-olt-auth-A',
            'secret-snmp-comm-B',
            'secret-olt-auth-B',
            'POP-B1',
            'OLT-B1',
            'beta_sub_1',
            '01712345678',
            '01898765432',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $rawContent);
        }

        // Verify exact zero DB mutations
        $this->assertSame($beforeCounts, $this->tableCountsForTenant($tenantA->id));

        // Verify filtering by pop_id works and references seeded IDs
        $this->actingAsToken($nocA)
            ->getJson("/api/v1/network/map?pop_id={$popA->id}&include_subscribers=0")
            ->assertOk()
            ->assertJsonPath('data.counts.pops', 1)
            ->assertJsonPath('data.counts.olts', 1)
            ->assertJsonPath('data.counts.splitters', 1)
            ->assertJsonPath('data.fiber_paths.0.id', $pathA->id)
            ->assertJsonPath('data.subscribers.data', []);

        $this->assertNotEmpty($subA1->subscriber_id);
    }

    public function test_outage_impact_lookup_by_pop_and_by_olt_returns_exact_counts_and_safe_metadata(): void
    {
        $tenantA = $this->createTenant('impact-alpha');

        $pop1 = $this->createPop($tenantA->id, 'POP-IMP-1', '23.8103310', '90.4125181');
        $olt1 = $this->createOlt($tenantA->id, $pop1->id, 'OLT-IMP-1', '23.8110000', '90.4130000', 'snmp-1', 'auth-1');
        $olt2 = $this->createOlt($tenantA->id, $pop1->id, 'OLT-IMP-2', '23.8120000', '90.4140000', 'snmp-2', 'auth-2');
        $spl1 = $this->createSplitter($tenantA->id, $olt1->id, 'SPL-IMP-1', '23.8115000', '90.4135000');
        $spl2 = $this->createSplitter($tenantA->id, $olt2->id, 'SPL-IMP-2', '23.8125000', '90.4145000');

        // Linked to OLT1 + SPL1 (must NOT be double-counted)
        $this->createSubscriber($tenantA->id, 'imp_sub_1', 'active', '01711112222', $olt1->id, $spl1->id, '23.8116000', '90.4136000');
        // Linked to SPL1 only (olt_record_id null)
        $this->createSubscriber($tenantA->id, 'imp_sub_2', 'suspended', '01733334444', null, $spl1->id, '23.8117000', '90.4137000');
        // Linked to OLT1 directly (splitter_id null)
        $this->createSubscriber($tenantA->id, 'imp_sub_3', 'active', '01755556666', $olt1->id, null, '23.8118000', '90.4138000');
        // Linked to OLT2 + SPL2 (belongs to POP1, not OLT1)
        $this->createSubscriber($tenantA->id, 'imp_sub_4', 'inactive', '01777778888', $olt2->id, $spl2->id, '23.8126000', '90.4146000');

        $adminA = $this->createUser($tenantA->id, RbacService::ROLE_TENANT_ADMIN);

        // POP outage impact: covers OLT1 + OLT2 + SPL1 + SPL2 + all 4 subscribers
        $popResponse = $this->actingAsToken($adminA)
            ->getJson("/api/v1/network/outage-impact?pop_id={$pop1->id}")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.target_type', 'pop')
            ->assertJsonPath('data.target.id', $pop1->id)
            ->assertJsonPath('data.affected_counts.olts', 2)
            ->assertJsonPath('data.affected_counts.splitters', 2)
            ->assertJsonPath('data.affected_counts.total', 4)
            ->assertJsonPath('data.affected_counts.active', 2)
            ->assertJsonPath('data.affected_counts.suspended', 1)
            ->assertJsonPath('data.affected_counts.other', 1);

        $popRaw = (string) $popResponse->getContent();
        $this->assertStringNotContainsString('snmp-1', $popRaw);
        $this->assertStringNotContainsString('auth-1', $popRaw);
        $this->assertStringNotContainsString('01711112222', $popRaw);
        $this->assertStringContainsString('017****2222', $popRaw);

        // OLT outage impact: covers only OLT1 + SPL1 + 3 subscribers (no double-count)
        $this->actingAsToken($adminA)
            ->getJson("/api/v1/network/outage-impact?olt_id={$olt1->id}")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.target_type', 'olt')
            ->assertJsonPath('data.target.id', $olt1->id)
            ->assertJsonPath('data.affected_counts.olts', 1)
            ->assertJsonPath('data.affected_counts.splitters', 1)
            ->assertJsonPath('data.affected_counts.total', 3)
            ->assertJsonPath('data.affected_counts.active', 2)
            ->assertJsonPath('data.affected_counts.suspended', 1)
            ->assertJsonPath('data.affected_counts.other', 0);

        // Validation: missing both pop_id and olt_id -> 422; providing both -> 422
        $this->actingAsToken($adminA)
            ->getJson('/api/v1/network/outage-impact')
            ->assertStatus(422);

        $this->actingAsToken($adminA)
            ->getJson("/api/v1/network/outage-impact?pop_id={$pop1->id}&olt_id={$olt1->id}")
            ->assertStatus(422);
    }

    public function test_endpoints_enforce_auth_roles_and_strict_tenant_isolation(): void
    {
        $tenantA = $this->createTenant('sec-alpha');
        $tenantB = $this->createTenant('sec-beta');

        $popB = $this->createPop($tenantB->id, 'POP-SEC-B', '22.3568510', '91.7831819');
        $oltB = $this->createOlt($tenantB->id, $popB->id, 'OLT-SEC-B', '22.3570000', '91.7840000', 'snmp-b', 'auth-b');

        $nocA = $this->createUser($tenantA->id, RbacService::ROLE_NOC_ENGINEER);
        $clerkA = $this->createUser($tenantA->id, RbacService::ROLE_BILLING_CLERK);
        $resellerA = $this->createUser($tenantA->id, RbacService::ROLE_RESELLER_AGENT);
        $superAdmin = $this->createUser($tenantA->id, RbacService::ROLE_SUPER_ADMIN);

        // Unauthenticated -> 401
        $this->getJson('/api/v1/network/map')->assertStatus(401);
        $this->getJson("/api/v1/network/outage-impact?pop_id={$popB->id}")->assertStatus(401);

        // Unauthorized roles (BillingClerk, ResellerAgent) -> 403
        $this->actingAsToken($clerkA)->getJson('/api/v1/network/map')->assertStatus(403);
        $this->actingAsToken($clerkA)->getJson("/api/v1/network/outage-impact?pop_id={$popB->id}")->assertStatus(403);
        $this->actingAsToken($resellerA)->getJson('/api/v1/network/map')->assertStatus(403);
        $this->actingAsToken($resellerA)->getJson("/api/v1/network/outage-impact?olt_id={$oltB->id}")->assertStatus(403);

        // Cross-tenant POP/OLT lookup without override -> 404
        $this->actingAsToken($nocA)
            ->getJson("/api/v1/network/outage-impact?pop_id={$popB->id}")
            ->assertStatus(404);
        $this->actingAsToken($nocA)
            ->getJson("/api/v1/network/outage-impact?olt_id={$oltB->id}")
            ->assertStatus(404);

        // Cross-tenant tenant_id override -> 403
        $this->actingAsToken($nocA)
            ->getJson("/api/v1/network/map?tenant_id={$tenantB->id}")
            ->assertStatus(403);
        $this->actingAsToken($nocA)
            ->getJson("/api/v1/network/outage-impact?pop_id={$popB->id}&tenant_id={$tenantB->id}")
            ->assertStatus(403);

        // SuperAdmin with explicit tenant_id -> 200
        $this->actingAsToken($superAdmin)
            ->getJson("/api/v1/network/map?tenant_id={$tenantB->id}")
            ->assertOk()
            ->assertJsonPath('data.tenant_id', $tenantB->id)
            ->assertJsonPath('data.counts.pops', 1);

        $this->actingAsToken($superAdmin)
            ->getJson("/api/v1/network/outage-impact?pop_id={$popB->id}&tenant_id={$tenantB->id}")
            ->assertOk()
            ->assertJsonPath('data.tenant_id', $tenantB->id)
            ->assertJsonPath('data.target.id', $popB->id);
    }

    /**
     * @return array<string, int>
     */
    private function tableCountsForTenant(int $tenantId): array
    {
        PostgresTenantGuc::setSuperAdmin(true);

        return [
            'pops' => (int) DB::table('pops')->where('tenant_id', $tenantId)->count(),
            'olts' => (int) DB::table('olts')->where('tenant_id', $tenantId)->count(),
            'splitters' => (int) DB::table('splitters')->where('tenant_id', $tenantId)->count(),
            'fiber_paths' => (int) DB::table('fiber_paths')->where('tenant_id', $tenantId)->count(),
            'subscribers' => (int) DB::table('subscribers')->where('tenant_id', $tenantId)->count(),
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

    private function createPop(int $tenantId, string $code, string $lat, string $lng): Pop
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $pop = Pop::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'code' => $code.'-'.Str::upper(Str::random(4)),
            'name' => 'POP '.$code,
            'address' => 'Dhaka, Bangladesh',
            'latitude' => $lat,
            'longitude' => $lng,
            'status' => 'active',
        ]);

        $this->createdPopIds[] = (int) $pop->id;

        return $pop;
    }

    private function createOlt(
        int $tenantId,
        int $popId,
        string $name,
        string $lat,
        string $lng,
        string $snmpCommunity,
        string $authSecret,
    ): Olt {
        PostgresTenantGuc::setSuperAdmin(true);

        $olt = Olt::withoutGlobalScopes()->create([
            'olt_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'pop_id' => $popId,
            'name' => $name,
            'vendor' => 'huawei',
            'ip_address' => '192.0.2.'.random_int(10, 240),
            'snmp_community' => $snmpCommunity,
            'management_port' => 161,
            'auth_user' => 'admin',
            'auth_secret' => $authSecret,
            'latitude' => $lat,
            'longitude' => $lng,
            'total_pon_ports' => 8,
            'status' => 'active',
        ]);

        $this->createdOltIds[] = (int) $olt->id;

        return $olt;
    }

    private function createSplitter(int $tenantId, int $oltRecordId, string $code, string $lat, string $lng): Splitter
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $splitter = Splitter::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'olt_record_id' => $oltRecordId,
            'pon_port' => '0/1/1',
            'code' => $code.'-'.Str::upper(Str::random(4)),
            'name' => 'Splitter '.$code,
            'split_ratio' => '1:8',
            'total_ports' => 8,
            'used_ports' => 2,
            'latitude' => $lat,
            'longitude' => $lng,
            'status' => 'active',
        ]);

        $this->createdSplitterIds[] = (int) $splitter->id;

        return $splitter;
    }

    /**
     * @param  list<list<string>>  $coordinates
     */
    private function createFiberPath(
        int $tenantId,
        string $code,
        string $sourceType,
        int $sourceId,
        string $targetType,
        int $targetId,
        array $coordinates,
    ): FiberPath {
        PostgresTenantGuc::setSuperAdmin(true);

        $path = FiberPath::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'code' => $code.'-'.Str::upper(Str::random(4)),
            'name' => 'Fiber '.$code,
            'path_type' => 'feeder',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'geometry' => [
                'type' => 'LineString',
                'coordinates' => $coordinates,
            ],
            'length_meters' => '250.50',
            'fiber_cores' => 12,
            'status' => 'active',
        ]);

        $this->createdFiberPathIds[] = (int) $path->id;

        return $path;
    }

    private function createSubscriber(
        int $tenantId,
        string $username,
        string $status,
        string $phone,
        ?int $oltRecordId,
        ?int $splitterId,
        ?string $lat,
        ?string $lng,
    ): Subscriber {
        PostgresTenantGuc::setSuperAdmin(true);

        $subscriber = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'username' => $username.'_'.Str::lower(Str::random(4)),
            'phone_number' => $phone,
            'status' => $status,
            'olt_record_id' => $oltRecordId,
            'splitter_id' => $splitterId,
            'latitude' => $lat,
            'longitude' => $lng,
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
