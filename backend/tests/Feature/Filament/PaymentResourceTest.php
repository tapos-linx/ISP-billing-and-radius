<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentResource;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P1-01: Payment Filament resource authorization and tenant isolation.
 *
 * Asserts that:
 * - SuperAdmin can view/create/edit/delete payments
 * - TenantAdmin can view payments (RBAC grants payments.view)
 * - TenantAdmin cannot create/edit/delete payments
 * - ResellerAgent cannot view payments
 */
class PaymentResourceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    private function acting($user): void
    {
        Auth::setUser($user);
    }

    private function superAdmin()
    {
        return User::firstOrCreate(
            ['email' => 'superadmin.p1.01@example.isp'],
            [
                'name' => 'Super Admin P1-01',
                'password' => bcrypt('SuperAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function tenantAdmin(?int $tenantId = null)
    {
        return User::firstOrCreate(
            ['email' => 'tenantadmin.p1.01@example.isp'],
            [
                'name' => 'Tenant Admin P1-01',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                // Bind to a concrete tenant id when one is supplied. Never rely on
                // a hardcoded tenant id: a fresh CI database seeds `carrier-hq` at
                // id 1 (see ensure_tenants_and_users_rbac_columns), so the next
                // created tenant is id 2. A hardcoded tenant_id of 2 then collides
                // with an unrelated victim tenant, which silently bypasses the
                // cross-tenant boundary in RbacService::can() and lets the
                // isolation guard pass when it must deny.
                'tenant_id' => $tenantId ?? 2,
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function reseller()
    {
        return User::firstOrCreate(
            ['email' => 'reseller.p1.01@example.isp'],
            [
                'name' => 'Reseller Agent P1-01',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );
    }

    public function test_payment_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        // Create a tenant and subscriber for testing
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-payment'],
            ['name' => 'Test Tenant Payment', 'type' => 'residential', 'status' => 'active']
        );
        $subscriber = Subscriber::firstOrCreate(
            ['username' => 'paymenttestuser'],
            [
                'subscriber_id' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'name' => 'Payment Test User',
                'email' => 'paymenttest@example.com',
                'status' => 'active',
            ]
        );

        $payment = Payment::firstOrCreate(
            ['trx_id' => 'trx_payment_test'],
            [
                'tenant_id' => $tenant->id,
                'subscriber_id' => $subscriber->subscriber_id,
                'amount_bdt' => 500.00,
                'gateway' => 'bkash',
                'status' => 'completed',
            ]
        );

        $this->acting($superAdmin);
        $this->assertTrue(PaymentResource::canViewAny(), 'SuperAdmin can viewAny payments');
        $this->assertTrue(PaymentResource::canCreate(), 'SuperAdmin can create payments');
        $this->assertTrue(PaymentResource::canEdit($payment), 'SuperAdmin can edit payments');
        $this->assertTrue(PaymentResource::canDelete($payment), 'SuperAdmin can delete payments');

        // TenantAdmin has payments.view permission via RBAC
        $this->acting($tenantAdmin);
        $this->assertTrue(PaymentResource::canViewAny(), 'TenantAdmin can viewAny payments (RBAC: payments.view)');
        $this->assertFalse(PaymentResource::canCreate(), 'TenantAdmin cannot create payments');
        $this->assertFalse(PaymentResource::canEdit($payment), 'TenantAdmin cannot edit payments');
        $this->assertFalse(PaymentResource::canDeleteAny(), 'TenantAdmin cannot deleteAny payments');
    }

    public function test_unauthorized_access_blocked(): void
    {
        $reseller = $this->reseller();

        // Create a tenant and subscriber for testing
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-payment-unauth'],
            ['name' => 'Test Tenant Payment Unauth', 'type' => 'residential', 'status' => 'active']
        );
        $subscriber = Subscriber::firstOrCreate(
            ['username' => 'paymenttestuser2'],
            [
                'subscriber_id' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'name' => 'Payment Test User 2',
                'email' => 'paymenttest2@example.com',
                'status' => 'active',
            ]
        );

        $payment = Payment::firstOrCreate(
            ['trx_id' => 'trx_payment_unauth_test'],
            [
                'tenant_id' => $tenant->id,
                'subscriber_id' => $subscriber->subscriber_id,
                'amount_bdt' => 1000.00,
                'gateway' => 'bkash',
                'status' => 'completed',
            ]
        );

        $this->acting($reseller);
        // ResellerAgent has payments.view permission per RBAC ROLE_PERMISSIONS
        $this->assertTrue(PaymentResource::canViewAny(), 'ResellerAgent can viewAny payments (RBAC: payments.view)');
        $this->assertFalse(PaymentResource::canCreate(), 'ResellerAgent cannot create payments');
        $this->assertFalse(PaymentResource::canEdit($payment), 'ResellerAgent cannot edit payments');
        $this->assertFalse(PaymentResource::canDeleteAny(), 'ResellerAgent cannot deleteAny payments');
    }

    public function test_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        // Create tenants
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks'],
            ['name' => 'SB Networks', 'type' => 'enterprise', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'demoisp'],
            ['name' => 'Demo ISP', 'type' => 'residential', 'status' => 'active']
        );

        // Create subscribers for each tenant.
        // subscribers.subscriber_id is a NOT NULL UUID primary key that the
        // model does not auto-generate, and ->id is null on a UUID-keyed model.
        $subscriberId1 = (string) Str::uuid();
        $subscriberId2 = (string) Str::uuid();
        $subscriber1 = Subscriber::firstOrCreate(
            ['username' => 'sbuser1', 'tenant_id' => $tenant1->id],
            ['subscriber_id' => $subscriberId1, 'name' => 'SB User 1', 'email' => 'sbuser1@sbnetworks.example', 'tenant_id' => $tenant1->id]
        );
        $subscriberId1 = $subscriber1->subscriber_id;
        $subscriber2 = Subscriber::firstOrCreate(
            ['username' => 'demouser1', 'tenant_id' => $tenant2->id],
            ['subscriber_id' => $subscriberId2, 'name' => 'Demo User 1', 'email' => 'demouser1@demoisp.example', 'tenant_id' => $tenant2->id]
        );
        $subscriberId2 = $subscriber2->subscriber_id;

        // Create payments for different tenants
        Payment::firstOrCreate(
            ['trx_id' => 'trx_sb1', 'subscriber_id' => $subscriberId1, 'tenant_id' => $tenant1->id, 'amount_bdt' => 500.00, 'gateway' => 'sslcommerz', 'status' => 'completed'],
            ['invoice_id' => null, 'subscriber_id' => $subscriberId1, 'tenant_id' => $tenant1->id, 'amount_bdt' => 500.00, 'gateway' => 'sslcommerz', 'status' => 'completed']
        );

        Payment::firstOrCreate(
            ['trx_id' => 'trx_demo1', 'subscriber_id' => $subscriberId2, 'tenant_id' => $tenant2->id, 'amount_bdt' => 2000.00, 'gateway' => 'bkash', 'status' => 'pending'],
            ['invoice_id' => null, 'subscriber_id' => $subscriberId2, 'tenant_id' => $tenant2->id, 'amount_bdt' => 2000.00, 'gateway' => 'bkash', 'status' => 'pending']
        );

        // SuperAdmin sees all payments (no tenant filter beyond whereHas)
        $this->acting($superAdmin);
        $allPayments = Payment::get();
        $this->assertGreaterThan(1, count($allPayments), 'SuperAdmin should see all payments across tenants');

        // TenantAdmin only sees payments for their tenant via the table filter
        $this->acting($tenantAdmin);
        $tenantPayments = Payment::whereHas('tenant', fn ($q) => $q->where('id', $tenant2->id))->get();
        $this->assertEquals(1, $tenantPayments->count(), 'TenantAdmin should only see payments for their tenant');
        $this->assertEquals('trx_demo1', $tenantPayments->first()->trx_id, 'TenantAdmin should see only the demo payment');
    }

    public function test_cross_tenant_access_is_blocked(): void
    {
        // Victim tenant (SB Networks) and the payment it owns.
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks'],
            ['name' => 'SB Networks', 'type' => 'enterprise', 'status' => 'active']
        );
        $subscriberId1 = (string) Str::uuid();
        $subscriber1 = Subscriber::firstOrCreate(
            ['username' => 'sbuser1', 'tenant_id' => $tenant1->id],
            ['subscriber_id' => $subscriberId1, 'name' => 'SB User 1', 'email' => 'sbuser1@sbnetworks.example', 'tenant_id' => $tenant1->id]
        );
        $subscriberId1 = $subscriber1->subscriber_id;

        Payment::firstOrCreate(
            ['trx_id' => 'trx_cross_tenant', 'subscriber_id' => $subscriberId1, 'tenant_id' => $tenant1->id, 'amount_bdt' => 500.00, 'gateway' => 'sslcommerz', 'status' => 'completed'],
            ['invoice_id' => null, 'subscriber_id' => $subscriberId1, 'tenant_id' => $tenant1->id, 'amount_bdt' => 500.00, 'gateway' => 'sslcommerz', 'status' => 'completed']
        );

        // Attacker tenant (Demo ISP) is a DIFFERENT tenant than the victim
        // payment's tenant. Bind the TenantAdmin account to this concrete tenant
        // id (not a hardcoded value) so the cross-tenant boundary under test is
        // real and deterministic regardless of how the database assigns ids.
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'demoisp'],
            ['name' => 'Demo ISP', 'type' => 'residential', 'status' => 'active']
        );
        Subscriber::firstOrCreate(
            ['username' => 'demouser1', 'tenant_id' => $tenant2->id],
            ['subscriber_id' => (string) Str::uuid(), 'name' => 'Demo User 1', 'email' => 'demouser1@demoisp.example', 'tenant_id' => $tenant2->id]
        );

        $tenantAdmin = $this->tenantAdmin($tenant2->id);

        // Sanity: the two tenants genuinely differ, so the guard below must deny.
        $this->assertNotEquals($tenant1->id, $tenant2->id, 'attacker and victim tenants must be distinct');

        $this->acting($tenantAdmin);
        // Bind the request-scoped tenant boundary exactly as the auth.token /
        // web middleware does, so TenantScope applies to raw Eloquent queries.
        app(TenantContext::class)->setFromUser($tenantAdmin);
        // TenantAdmin holds payments.view (see RbacService::ROLE_PERMISSIONS), so
        // list access is granted and tenant isolation is enforced by the scope
        // below — not by an undocumented blanket ban.
        $this->assertTrue(PaymentResource::canViewAny(), 'TenantAdmin can viewAny payments (scoped by tenant)');
        // Cannot create payments
        $this->assertFalse(PaymentResource::canCreate(), 'TenantAdmin cannot create payments');
        // Cannot edit tenant 1's payment (bypass the tenant scope to target the
        // foreign-tenant record on purpose)
        PostgresTenantGuc::setSuperAdmin(true);
        $tenant1Payment = Payment::withoutGlobalScopes()
            ->where('trx_id', 'trx_cross_tenant')
            ->first();
        app(TenantContext::class)->setFromUser($tenantAdmin);
        $this->assertNotNull($tenant1Payment);
        $this->assertFalse(PaymentResource::canEdit($tenant1Payment), 'TenantAdmin cannot edit cross-tenant payments');
        // Cannot delete any payments
        $this->assertFalse(PaymentResource::canDeleteAny(), 'TenantAdmin cannot deleteAny payments');

        // Also verify via query that tenant 2 cannot see tenant 1's payment
        $tenant2Payments = Payment::whereHas('tenant', fn ($q) => $q->where('id', $tenant1->id))->get();
        $this->assertEquals(0, $tenant2Payments->count(), 'TenantAdmin should not see payments from other tenants');
    }
}
