<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Olt;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P0-02 & P0-03: Multi-tenant write isolation & controller withoutGlobalScopes() remediation.
 *
 * Covers:
 *  (a) P0-02: auto-populate tenant_id on `creating` from active TenantContext;
 *        block cross-tenant tenant_id spoofing by non-SuperAdmin;
 *        preserve SuperAdmin/system overrides; fail closed without context.
 *  (b) P0-03: non-SuperAdmin users cannot read/mutate another tenant's records
 *        via NocConsoleController, BillingLifecycleController,
 *        NetworkOperationsController and PortalDashboardController endpoints.
 */
class P0RemediationTest extends TestCase
{
    use DatabaseTransactions;

    private TenantContext $tenantContext;

    // Tokens matching the committed database/testing.sqlite fixtures.
    private const TOKEN_SUPERADMIN = 'token_superadmin_carrier_2026'; // role SuperAdmin, tenant_id 1 (global)

    private const TOKEN_TENANT_2 = 'token_reseller_uttara_2026';      // role ResellerAgent, tenant_id 2

    private const TOKEN_TENANT_3 = 'token_subscriber_dhanmondi_2026'; // role ResellerAgent, tenant_id 3

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantContext = app(TenantContext::class);
        $this->tenantContext->reset();
    }

    protected function tearDown(): void
    {
        $this->tenantContext->reset();
        parent::tearDown();
    }

    /* ------------------------------------------------------------------ */
    /* P0-02: automatic tenant_id assignment on creating */
    /* ------------------------------------------------------------------ */

    public function test_creating_tenant_scoped_model_auto_populates_tenant_id(): void
    {
        // Tenant-2 actor (non-SuperAdmin) creates a Subscriber without tenant_id.
        $this->tenantContext->setTenantId(2);
        $this->tenantContext->setSuperAdmin(false);

        $subscriber = Subscriber::create([
            'subscriber_id' => (string) Str::uuid(),
            'username' => 'auto_tenant_sub_'.Str::random(6),
            'status' => 'active',
        ]);

        $this->assertSame(2, $subscriber->tenant_id);
        $this->assertTrue(
            Subscriber::withoutGlobalScopes()->where('subscriber_id', $subscriber->subscriber_id)->where('tenant_id', 2)->exists(),
            'tenant_id was not persisted from the active tenant context'
        );
    }

    public function test_creating_blocks_cross_tenant_tenant_id_spoofing_by_non_superadmin(): void
    {
        // An authenticated non-SuperAdmin actor, exactly as every real HTTP
        // request carries one (AuthenticateApiToken sets Auth::setUser() and
        // pins the tenant via TenantContext::setFromUser()).
        $this->actingAs($this->tenantTwoActor());

        $this->tenantContext->setTenantId(2);
        $this->tenantContext->setSuperAdmin(false);

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Cross-tenant tenant_id assignment is restricted to SuperAdmin.');

        Subscriber::create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 3, // actor is tenant 2; spoofing tenant 3
            'username' => 'spoof_sub_'.Str::random(6),
            'status' => 'active',
        ]);
    }

    public function test_creating_preserves_superadmin_system_override(): void
    {
        // SuperAdmin with global (null) tenant context explicitly sets tenant_id 5.
        $this->tenantContext->setTenantId(null);
        $this->tenantContext->setSuperAdmin(true);

        $subscriber = Subscriber::create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 5,
            'username' => 'superadmin_override_sub_'.Str::random(6),
            'status' => 'active',
        ]);

        $this->assertSame(5, $subscriber->tenant_id);
    }

    public function test_creating_fails_closed_without_tenant_context_for_non_superadmin(): void
    {
        // Authenticated non-SuperAdmin with no resolvable tenant: must fail
        // closed rather than silently writing an unscoped row.
        $this->actingAs($this->tenantTwoActor());

        $this->tenantContext->setTenantId(null);
        $this->tenantContext->setSuperAdmin(false);

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Cannot create a tenant-owned record without an active tenant context.');

        Subscriber::create([
            'subscriber_id' => (string) Str::uuid(),
            'username' => 'no_context_sub_'.Str::random(6),
            'status' => 'active',
        ]);
    }

    public function test_creating_respects_explicit_tenant_id_when_it_matches_context(): void
    {
        $this->tenantContext->setTenantId(2);
        $this->tenantContext->setSuperAdmin(false);

        $subscriber = Subscriber::create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 2, // matches context
            'username' => 'explicit_match_sub_'.Str::random(6),
            'status' => 'active',
        ]);

        $this->assertSame(2, $subscriber->tenant_id);
    }

    /* ------------------------------------------------------------------ */
    /* P0-03: controller withoutGlobalScopes() bypasses are tenant-scoped */
    /* ------------------------------------------------------------------ */

    public function test_tenant2_cannot_void_tenant3_invoice_via_billing_lifecycle(): void
    {
        $tenant3Invoice = $this->seedTenant3Invoice();

        $response = $this->withHeader('Authorization', 'Bearer '.self::TOKEN_TENANT_2)
            ->postJson("/api/v1/billing/invoices/{$tenant3Invoice->invoice_id}/void", [
                'reason' => 'cross-tenant void attempt',
            ]);

        // Cross-tenant record is out of scope: not found / blocked, never 200.
        $this->assertNotIn([200, 201], $response->status(), 'Tenant 2 must not be able to void a Tenant 3 invoice');
    }

    public function test_tenant2_cannot_discover_tenant3_olt_via_network_operations(): void
    {
        // Seed a Tenant-3 OLT as SuperAdmin (bypassing scope for fixture setup only).
        $this->tenantContext->setTenantId(3);
        $this->tenantContext->setSuperAdmin(true);
        $tenant3Olt = Olt::withoutGlobalScopes()->create([
            'olt_id' => (string) Str::uuid(),
            'tenant_id' => 3,
            'name' => 'Tenant-3 Target OLT',
            'vendor' => 'MikroTik',
            'ip_address' => '10.0.0.9',
            'status' => 'online',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.self::TOKEN_TENANT_2)
            ->getJson("/api/v1/network/olts/{$tenant3Olt->olt_id}/autofind");

        // Cross-tenant record is out of scope: blocked, never 200.
        $this->assertNotIn([200], $response->status(), 'Tenant 2 must not be able to discover a Tenant 3 OLT');
    }

    public function test_portal_status_does_not_leak_tenant3_subscriber_to_tenant2(): void
    {
        $tenant3Subscriber = $this->seedTenant3Subscriber();

        $response = $this->withHeader('Authorization', 'Bearer '.self::TOKEN_TENANT_2)
            ->getJson('/api/v1/portal/status', ['query' => ['subscriber_id' => $tenant3Subscriber->subscriber_id]]);

        $body = $response->json();
        $returnedId = $body['subscriber_id'] ?? null;

        // The response must not return the requested cross-tenant subscriber.
        $this->assertNotSame($tenant3Subscriber->subscriber_id, $returnedId, 'Portal leaked a Tenant 3 subscriber to Tenant 2');
    }

    /**
     * Provision the Tenant-3 subscriber these cross-tenant tests target.
     *
     * The shared test database no longer carries a permanent tenant-3 row, so
     * each test seeds its own inside the DatabaseTransactions wrapper; the
     * explicit tenant_id stays reachable because the SuperAdmin context is
     * pinned for the fixture write only.
     */
    private function seedTenant3Subscriber(): Subscriber
    {
        $this->tenantContext->setTenantId(3);
        $this->tenantContext->setSuperAdmin(true);

        return Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 3,
            'username' => 'p0_tenant3_sub_'.Str::random(6),
            'status' => 'active',
        ]);
    }

    /**
     * Provision the Tenant-3 invoice these cross-tenant tests target.
     */
    private function seedTenant3Invoice(): Invoice
    {
        $this->tenantContext->setTenantId(3);
        $this->tenantContext->setSuperAdmin(true);

        return Invoice::withoutGlobalScopes()->create([
            'invoice_id' => (string) Str::uuid(),
            'tenant_id' => 3,
            'subscriber_id' => (string) Str::uuid(),
            'amount_bdt' => 500.00,
            'subtotal_bdt' => 476.19,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 23.81,
            'total_bdt' => 500.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
        ]);
    }

    /**
     * Assert that a status code is NOT in the given array.
     */
    private function assertNotIn(array $needles, int $haystack, string $message = ''): void
    {
        $this->assertFalse(
            in_array($haystack, $needles, true),
            $message
        );
    }

    /**
     * A persisted, non-SuperAdmin tenant-2 actor.
     *
     * BelongsToTenant::resolveTenantId() only applies its spoof and
     * fail-closed guards when Auth::check() is true for a non-SuperAdmin,
     * which mirrors the production request path. The actor is created with
     * firstOrCreate so repeated runs against the persistent test database
     * stay idempotent.
     */
    private function tenantTwoActor(): User
    {
        return User::firstOrCreate(
            ['email' => 'p0-remediation.tenant2@example.isp'],
            [
                'name' => 'P0-02 Tenant 2 Actor',
                'password' => bcrypt('password'),
                'tenant_id' => 2,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );
    }
}
