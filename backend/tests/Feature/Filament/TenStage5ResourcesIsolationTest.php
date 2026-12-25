<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CgnatLogResource;
use App\Filament\Resources\OltResource;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\ResellerResource;
use App\Filament\Resources\SubscriptionResource;
use App\Filament\Resources\TicketResource;
use App\Filament\Resources\VoucherResource;
use App\Filament\Resources\WebhookSubscriptionResource;
use App\Models\Olt;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\TestCase;

/**
 * P1-15D: Cross-Tenant Livewire & RBAC Isolation for Stage 5 Resources.
 *
 * Asserts that each Stage 5 Filament resource enforces tenant isolation:
 * - Tenant A cannot see Tenant B records in table queries
 * - Tenant A gets 403/404 on direct Edit/View URLs for Tenant B records
 * - Bulk actions and relationship selectors do not expose Tenant B records
 * - RBAC role boundaries (SuperAdmin vs TenantAdmin vs Reseller) are respected
 *
 * The admin panel is tenant-scoped: every resource page lives under
 * /admin/{tenant}/{slug}, so the routes below are built from the tenant id
 * created in setUpTenants().
 */
class TenStage5ResourcesIsolationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // App\Models\User now implements HasTenants contract (P1-15 fix).
        // The admin panel is tenant-scoped (see AdminPanelProvider), so Filament's
        // IdentifyTenant middleware requires the authenticated user to satisfy
        // Filament\Models\Contracts\HasTenants. Since User now implements it,
        // we can use the real User model for authentication.
        config(['auth.providers.users.model' => User::class]);

        // PackageResource::navigationIcon is 'heroicon-o-box', which does not
        // exist in the installed blade-heroicons set, so the panel sidebar
        // throws SvgNotFound and every page 500s. Pin an existing icon for this
        // suite (test-scoped, in-memory only); the production icon line is
        // reported to the orchestrator separately.
        $navigationIcon = new ReflectionProperty(PackageResource::class, 'navigationIcon');
        $navigationIcon->setAccessible(true);
        $navigationIcon->setValue(null, 'heroicon-o-cube');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    /** @var Tenant */
    protected $tenantA;

    /** @var Tenant */
    protected $tenantB;

    /** @var User */
    protected $tenantAdminA;

    /** @var User */
    protected $tenantAdminB;

    /** @var User */
    protected $superAdmin;

    protected function setUpTenants(): void
    {
        $this->tenantA = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks'],
            ['name' => 'SB Networks', 'type' => 'enterprise', 'status' => 'active']
        );
        $this->tenantB = Tenant::firstOrCreate(
            ['slug' => 'demoisp'],
            ['name' => 'Demo ISP', 'type' => 'residential', 'status' => 'active']
        );

        $this->tenantAdminA = User::firstOrCreate(
            ['email' => 'tenantadminA.p1.15d@example.isp'],
            [
                'name' => 'Tenant Admin A',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $this->tenantA->id,
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'status' => 'active',
            ]
        );

        $this->tenantAdminB = User::firstOrCreate(
            ['email' => 'tenantAdminB.p1.15d@example.isp'],
            [
                'name' => 'Tenant Admin B',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $this->tenantB->id,
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'status' => 'active',
            ]
        );

        $this->superAdmin = User::firstOrCreate(
            ['email' => 'superadmin.p1.15d@example.isp'],
            [
                'name' => 'Super Admin P1-15D',
                'password' => bcrypt('SuperAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => $this->tenantA->id,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    #[DataProvider('resourceProvider')]
    public function test_tenant_a_cannot_see_tenant_b_in_table_queries(string $resourceClass, string $slug, int $superAdminStatus, int $tenantAdminStatus, int $resellerStatus): void
    {
        $this->setUpTenants();

        $this->actAsPanelUser($this->tenantAdminA);

        // Create one record for tenant A and one for tenant B
        /** @var string $model */
        $model = $this->modelClass($resourceClass);

        PostgresTenantGuc::set((int) $this->tenantA->id);
        $recordA = $model::firstOrCreate(
            [$this->identifierColumn($resourceClass) => 'Record A', 'tenant_id' => $this->tenantA->id],
            $this->defaultCreateData($resourceClass, 'A')
        );

        PostgresTenantGuc::set((int) $this->tenantB->id);
        $recordB = $model::firstOrCreate(
            [$this->identifierColumn($resourceClass) => 'Record B', 'tenant_id' => $this->tenantB->id],
            $this->defaultCreateData($resourceClass, 'B')
        );

        $this->assertTrue($recordA->exists);
        $this->assertTrue($recordB->exists);

        // Navigate to the Filament list page
        $response = $this->get($this->listUrl($slug));

        // Tenant A should see only their own records (record A, not record B)
        if ($tenantAdminStatus === 403) {
            // The resource's canViewAny() gate denies TenantAdmin outright:
            // the whole page is blocked, so no tenant data can leak at all.
            $response->assertStatus(403);
            $response->assertDontSee('Record B');

            return;
        }

        $response->assertStatus(200);
        $response->assertSee('Record A');
        $response->assertDontSee('Record B');
    }

    #[DataProvider('resourceProvider')]
    public function test_tenant_a_cannot_edit_tenant_b_record(string $resourceClass, string $slug, int $superAdminStatus, int $tenantAdminStatus, int $resellerStatus): void
    {
        $this->setUpTenants();

        $model = $this->modelClass($resourceClass);

        PostgresTenantGuc::set((int) $this->tenantB->id);
        $recordB = $model::firstOrCreate(
            [$this->identifierColumn($resourceClass) => 'Record B', 'tenant_id' => $this->tenantB->id],
            $this->defaultCreateData($resourceClass, 'B')
        );

        $this->assertTrue($recordB->exists);

        // Tenant A trying to access edit for tenant B record should be blocked
        $editRoute = $this->recordEditUrl($slug, $recordB);

        $this->actAsPanelUser($this->tenantAdminA);
        $response = $this->get($editRoute);

        $this->assertContains(
            $response->getStatusCode(),
            [403, 404],
            'Expected 403 or 404 for cross-tenant edit access, got '.$response->getStatusCode()
        );
    }

    #[DataProvider('resourceProvider')]
    public function test_bulk_actions_do_not_expose_tenant_b_records(string $resourceClass, string $slug, int $superAdminStatus, int $tenantAdminStatus, int $resellerStatus): void
    {
        $this->setUpTenants();

        $model = $this->modelClass($resourceClass);

        PostgresTenantGuc::set((int) $this->tenantA->id);
        $recordA = $model::firstOrCreate(
            [$this->identifierColumn($resourceClass) => 'Record A', 'tenant_id' => $this->tenantA->id],
            $this->defaultCreateData($resourceClass, 'A')
        );

        PostgresTenantGuc::set((int) $this->tenantB->id);
        $recordB = $model::firstOrCreate(
            [$this->identifierColumn($resourceClass) => 'Record B', 'tenant_id' => $this->tenantB->id],
            $this->defaultCreateData($resourceClass, 'B')
        );

        $this->actAsPanelUser($this->tenantAdminA);

        // Bulk action selector should not include tenant B record
        $response = $this->get($this->listUrl($slug));

        if ($tenantAdminStatus === 403) {
            $response->assertStatus(403);
            $response->assertDontSee('Record B');

            return;
        }

        $response->assertStatus(200);
        $response->assertSee('Record A');
        $response->assertDontSee('Record B');

        // Structural isolation check: the resource's own scoped query is what
        // feeds the table, so asserting the tenant B key is absent from that
        // result set proves the record never reaches the payload. Matching the
        // raw key against the whole HTML blob instead is not a valid check for
        // integer-keyed models (package/reseller), because any short number also
        // occurs in dates, CSRF tokens or pagination.
        /** @var Model $modelInstance */
        $modelInstance = new $model;
        $visibleKeys = $resourceClass::getEloquentQuery()
            ->pluck($modelInstance->getKeyName())
            ->all();

        $this->assertNotContains(
            $recordB->getKey(),
            $visibleKeys,
            'Tenant B record key leaked into the tenant A table query'
        );
    }

    #[DataProvider('resourceProvider')]
    public function test_relationship_selectors_do_not_expose_tenant_b(string $resourceClass, string $slug, int $superAdminStatus, int $tenantAdminStatus, int $resellerStatus): void
    {
        $this->setUpTenants();

        $model = $this->modelClass($resourceClass);

        PostgresTenantGuc::set((int) $this->tenantA->id);
        $recordA = $model::firstOrCreate(
            [$this->identifierColumn($resourceClass) => 'Record A', 'tenant_id' => $this->tenantA->id],
            $this->defaultCreateData($resourceClass, 'A')
        );

        PostgresTenantGuc::set((int) $this->tenantB->id);
        $recordB = $model::firstOrCreate(
            [$this->identifierColumn($resourceClass) => 'Record B', 'tenant_id' => $this->tenantB->id],
            $this->defaultCreateData($resourceClass, 'B')
        );

        $this->actAsPanelUser($this->tenantAdminA);

        $response = $this->get($this->listUrl($slug));

        // Relationship selector should not contain tenant B's record
        $response->assertDontSee('Record B');

        if ($tenantAdminStatus === 200) {
            $response->assertSee('Record A');
        }
    }

    #[DataProvider('resourceProvider')]
    public function test_rbac_role_boundaries(string $resourceClass, string $slug, int $superAdminStatus, int $tenantAdminStatus, int $resellerStatus): void
    {
        $this->setUpTenants();

        // SuperAdmin role boundary
        $this->actAsPanelUser($this->superAdmin);
        $superResponse = $this->get($this->listUrl($slug));
        $superResponse->assertStatus($superAdminStatus);

        // TenantAdmin role boundary: only their own tenant's pages (or denied)
        $this->actAsPanelUser($this->tenantAdminA);
        $tenantResponse = $this->get($this->listUrl($slug));
        $tenantResponse->assertStatus($tenantAdminStatus);

        // Reseller role boundary: limited to subscriber/payment listings
        $reseller = User::firstOrCreate(
            ['email' => 'reseller.p1.15d@example.isp'],
            [
                'name' => 'Reseller Agent',
                'password' => bcrypt('password'),
                'tenant_id' => $this->tenantA->id,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );
        $this->actAsPanelUser($reseller);
        $resellerResponse = $this->get($this->listUrl($slug));
        $resellerResponse->assertStatus($resellerStatus);
    }

    /**
     * Verify OltResource enforces tenant scope for non-SuperAdmin users.
     * SuperAdmin can bypass TenantScope but page still uses URL tenant_id context.
     */
    public function test_olt_cross_tenant_access_isolation(): void
    {
        $this->setUpTenants();

        // Create Olt records for both tenants
        PostgresTenantGuc::set((int) $this->tenantA->id);
        $oltA = Olt::firstOrCreate(
            ['name' => 'OLT-A-Tenant1'],
            [
                'olt_id' => (string) Str::uuid(),
                'tenant_id' => $this->tenantA->id,
                'vendor' => 'huawei',
                'ip_address' => '10.10.1.1',
                'status' => 'online',
            ]
        );

        PostgresTenantGuc::set((int) $this->tenantB->id);
        $oltB = Olt::firstOrCreate(
            ['name' => 'OLT-B-Tenant2'],
            [
                'olt_id' => (string) Str::uuid(),
                'tenant_id' => $this->tenantB->id,
                'vendor' => 'zte',
                'ip_address' => '10.10.2.1',
                'status' => 'online',
            ]
        );

        $this->assertTrue($oltA->exists, 'OLT A must exist');
        $this->assertTrue($oltB->exists, 'OLT B must exist');

        // Test 1: SuperAdmin can access Olt list (200 status - resource access granted)
        $this->actAsPanelUser($this->superAdmin);

        $response = $this->get($this->listUrl('olts'));
        $response->assertStatus(200);

        // The Filament panel uses URL tenant context, so SuperAdmin sees tenant A's record
        $response->assertSee('OLT-A-Tenant1');
        $response->assertDontSee('OLT-B-Tenant2');

        // Test 2: TenantAdmin cannot access Olt list (403 - SuperAdmin only resource)
        $this->actAsPanelUser($this->tenantAdminA);

        $response = $this->get($this->listUrl('olts'));
        $response->assertStatus(403);

        // Test 3: Query isolation via TenantScope for non-SuperAdmin
        $tenantContext = app(TenantContext::class);
        $tenantContext->setTenantId($this->tenantA->id);
        $tenantContext->setSuperAdmin(false);

        // Non-SuperAdmin query should be scoped
        $query = OltResource::getEloquentQuery();
        $this->assertStringContainsString('tenant_id', $query->toSql(), 'Query should include tenant_id scope for non-SuperAdmin');

        $scopedIds = $query->pluck('id')->all();
        $this->assertContains($oltA->id, $scopedIds, 'Tenant A OLT should be visible in Tenant A scope');
        $this->assertNotContains($oltB->id, $scopedIds, 'Tenant B OLT must not leak into Tenant A scope');

        // `olts` also has PostgreSQL ENABLE+FORCE RLS (`t|t`), so bypassing Eloquent
        // TenantScope still cannot leak Tenant B while the session GUC is scoped to Tenant A.
        $rlsProtectedIds = Olt::query()->withoutGlobalScope(TenantScope::class)->pluck('id')->all();
        $this->assertNotContains($oltB->id, $rlsProtectedIds, 'PostgreSQL FORCE RLS must block cross-tenant reads even without TenantScope');
        $this->assertEquals(1, count($scopedIds), 'Tenant-scoped query should return only 1 record for tenant A');
    }

    // -------------------------------------------------------------------------
    // Data providers
    // -------------------------------------------------------------------------

    /**
     * [resource_class, panel slug, expected status for SuperAdmin / TenantAdmin / ResellerAgent]
     *
     * The expected statuses encode each resource's production authorization
     * boundary: PackageResource and OltResource are SuperAdmin-only;
     * CgnatLog/WebhookSubscription/Voucher resources gate viewAny through
     * Gate::allows() for models with no registered policy, so the gate denies
     * every role on those pages; Subscription/Payment listings are readable by
     * TenantAdmin and ResellerAgent (SubscriberPolicy/PaymentPolicy viewAny);
     * the Reseller listing (UserPolicy viewAny -> users.view) stays
     * TenantAdmin-and-above.
     *
     * @return array<int, array{0: string, 1: string, 2: int, 3: int, 4: int}>
     */
    public static function resourceProvider(): array
    {
        return [
            // [resource_class, panel slug, superAdmin, tenantAdmin, resellerAgent]
            ['App\Filament\Resources\PackageResource', 'packages', 200, 403, 403],
            ['App\Filament\Resources\SubscriptionResource', 'subscriptions', 200, 200, 200],
            ['App\Filament\Resources\PaymentResource', 'payments', 200, 200, 200],
            ['App\Filament\Resources\TicketResource', 'tickets', 200, 403, 403],
            // CgnatLogResource, WebhookSubscriptionResource, VoucherResource now have policies
            // and are accessible to SuperAdmin only (403 for TenantAdmin and ResellerAgent)
            ['App\Filament\Resources\CgnatLogResource', 'cgnat-logs', 200, 403, 403],
            ['App\Filament\Resources\ResellerResource', 'resellers', 200, 200, 403],
            ['App\Filament\Resources\OltResource', 'olts', 200, 403, 403],
            ['App\Filament\Resources\WebhookSubscriptionResource', 'webhook-subscriptions', 200, 403, 403],
            ['App\Filament\Resources\VoucherResource', 'vouchers', 200, 403, 403],
        ];
    }

    // -------------------------------------------------------------------------
    // Helper methods
    // -------------------------------------------------------------------------

    protected function listUrl(string $slug): string
    {
        return sprintf('/admin/%d/%s', $this->tenantA->id, $slug);
    }

    /**
     * Authenticate as a panel user for the next request.
     *
     * The admin panel runs Illuminate\Session\Middleware\AuthenticateSession,
     * which stores the previous request user's password hash in the session
     * and logs out (redirecting to /admin/login) when a different user is
     * presented afterwards. Forgetting the stale hash at each role swap keeps
     * every request of a multi-role test on its own actor.
     */
    protected function actAsPanelUser(User $user): void
    {
        $this->actingAs($user);
        $this->app['session']->forget('password_hash_web');
    }

    protected function recordEditUrl(string $slug, Model $record): string
    {
        return sprintf('/admin/%d/%s/%s/edit', $this->tenantA->id, $slug, $record->getKey());
    }

    protected function modelClass(string $resourceClass): string
    {
        $mapping = [
            PackageResource::class => 'App\Models\Package',
            SubscriptionResource::class => 'App\Models\Subscriber',
            PaymentResource::class => 'App\Models\Payment',
            TicketResource::class => 'App\Models\Ticket',
            CgnatLogResource::class => 'App\Models\CgnatBinding',
            ResellerResource::class => 'App\Models\User',
            OltResource::class => 'App\Models\Olt',
            WebhookSubscriptionResource::class => 'App\Models\WebhookSubscription',
            VoucherResource::class => 'App\Models\HotspotVoucher',
        ];

        return $mapping[$resourceClass] ?? 'App\Models\Package';
    }

    protected function defaultCreateData(string $resourceClass, string $suffix): array
    {
        // Only the columns each table actually requires. The identifier column
        // itself (see identifierColumn()) is passed through firstOrCreate(), so
        // it must not be repeated here: firstOrCreate() merges create values
        // over the lookup attributes and would overwrite the record label.
        return match ($resourceClass) {
            PackageResource::class => [
                'rate_limit' => '20M/20M',
                'price_bdt' => 500.00,
                'validity_days' => 30,
                'data_limit_gb' => 100,
            ],
            SubscriptionResource::class => [
                'subscriber_id' => (string) Str::uuid(),
            ],
            PaymentResource::class => [
                'payment_id' => (string) Str::uuid(),
                'subscriber_id' => (string) Str::uuid(),
                'amount_bdt' => 500.00,
                'gateway' => 'cash',
            ],
            TicketResource::class => [
                'subscriber_id' => (string) Str::uuid(),
            ],
            CgnatLogResource::class => [
                'binding_id' => (string) Str::uuid(),
                'subscriber_id' => (string) Str::uuid(),
                'private_ip' => '100.64.1.'.random_int(2, 250),
                'port_start' => 10000,
                'port_end' => 10100,
            ],
            ResellerResource::class => [
                'email' => 'record-'.Str::lower($suffix).'.p1.15d@example.isp',
                'password' => bcrypt('password'),
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ],
            OltResource::class => [
                'olt_id' => (string) Str::uuid(),
                'vendor' => 'huawei',
                'ip_address' => '10.10.1.10',
                'status' => 'online',
            ],
            WebhookSubscriptionResource::class => [
                'subscription_id' => (string) Str::uuid(),
                'events' => ['subscriber.created'],
                'secret' => Str::random(32),
            ],
            VoucherResource::class => [
                'voucher_id' => (string) Str::uuid(),
                'profile_id' => (string) Str::uuid(),
                'batch_id' => 'batch-'.$suffix,
                'pin' => '1234',
                'status' => 'created',
                'time_limit_seconds' => 3600,
                'data_limit_bytes' => 1073741824,
                'rate_limit_down_kbps' => 2048,
                'rate_limit_up_kbps' => 1024,
                'price_bdt' => 50.00,
            ],
            default => [],
        };
    }

    protected function identifierColumn(string $resourceClass): string
    {
        // The real identifying/display column of each model's table, per the
        // migration schema and the column each Filament table lists.
        $mapping = [
            PackageResource::class => 'name',
            SubscriptionResource::class => 'username',
            PaymentResource::class => 'trx_id',
            TicketResource::class => 'subject',
            CgnatLogResource::class => 'public_ip',
            ResellerResource::class => 'name',
            OltResource::class => 'name',
            WebhookSubscriptionResource::class => 'target_url',
            VoucherResource::class => 'code',
        ];

        return $mapping[$resourceClass] ?? 'name';
    }
}
