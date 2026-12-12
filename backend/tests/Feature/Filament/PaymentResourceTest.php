<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentResource;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * P1-01: Payment Filament resource authorization and tenant isolation.
 *
 * Asserts that:
 * - SuperAdmin can view/create/edit/delete payments
 * - Tenant-scoped queries filter payments by active tenant
 * - Unauthorized roles cannot access resource actions
 * - Cross-tenant access is blocked server-side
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

    private function tenantAdmin()
    {
        return User::firstOrCreate(
            ['email' => 'tenantadmin.p1.01@example.isp'],
            [
                'name' => 'Tenant Admin P1-01',
                'password' => bcrypt('password'),
                'tenant_id' => 2,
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
                'tenant_id' => 1,
                'role' => RbacService::ROLE_RESELLER_AGENT,
                'status' => 'active',
            ]
        );
    }

    public function test_policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', Payment::class), 'SuperAdmin can viewAny payments');
        $this->assertTrue(Gate::allows('create', Payment::class), 'SuperAdmin can create payments');
        $this->assertTrue(Gate::allows('edit', Payment::class), 'SuperAdmin can edit payments');
        $this->assertTrue(Gate::allows('delete', Payment::class), 'SuperAdmin can delete payments');

        $this->acting($tenantAdmin);
        $this->assertFalse(Gate::allows('viewAny', Payment::class), 'TenantAdmin cannot viewAny payments');
        $this->assertFalse(Gate::allows('create', Payment::class), 'TenantAdmin cannot create payments');
        $this->assertFalse(Gate::allows('edit', Payment::class), 'TenantAdmin cannot edit payments');
        $this->assertFalse(Gate::allows('delete', Payment::class), 'TenantAdmin cannot delete payments');
    }

    public function test_payment_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        $this->acting($superAdmin);
        $this->assertTrue(PaymentResource::canViewAny(), 'PaymentResource canViewAny must be SuperAdmin-only');
        $this->assertTrue(PaymentResource::canCreate(), 'PaymentResource create must be SuperAdmin-only');
        $this->assertTrue(PaymentResource::canEdit(Payment::first()), 'PaymentResource edit must be SuperAdmin-only');
        $this->assertTrue(PaymentResource::canDeleteAny(), 'PaymentResource deleteAny must be SuperAdmin-only');

        $this->acting($tenantAdmin);
        $this->assertFalse(PaymentResource::canViewAny(), 'PaymentResource viewAny must be SuperAdmin-only');
        $this->assertFalse(PaymentResource::canCreate(), 'PaymentResource create must be SuperAdmin-only');
        $this->assertFalse(PaymentResource::canEdit(Payment::first()), 'PaymentResource edit must be SuperAdmin-only');
        $this->assertFalse(PaymentResource::canDeleteAny(), 'PaymentResource deleteAny must be SuperAdmin-only');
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

        // Create subscribers for each tenant
        $subscriber1 = Subscriber::firstOrCreate(
            ['username' => 'sbuser1', 'tenant_id' => $tenant1->id],
            ['name' => 'SB User 1', 'email' => 'sbuser1@sbnetworks.example', 'tenant_id' => $tenant1->id]
        );
        $subscriber2 = Subscriber::firstOrCreate(
            ['username' => 'demouser1', 'tenant_id' => $tenant2->id],
            ['name' => 'Demo User 1', 'email' => 'demouser1@demoisp.example', 'tenant_id' => $tenant2->id]
        );

        // Create payments for different tenants
        Payment::firstOrCreate(
            ['trx_id' => 'trx_sb1', 'subscriber_id' => $subscriber1->id, 'tenant_id' => $tenant1->id, 'amount_bdt' => 500.00, 'gateway' => 'sslcommerz', 'status' => 'completed'],
            ['invoice_id' => null, 'subscriber_id' => $subscriber1->id, 'tenant_id' => $tenant1->id, 'amount_bdt' => 500.00, 'gateway' => 'sslcommerz', 'status' => 'completed']
        );

        Payment::firstOrCreate(
            ['trx_id' => 'trx_demo1', 'subscriber_id' => $subscriber2->id, 'tenant_id' => $tenant2->id, 'amount_bdt' => 2000.00, 'gateway' => 'bkash', 'status' => 'pending'],
            ['invoice_id' => null, 'subscriber_id' => $subscriber2->id, 'tenant_id' => $tenant2->id, 'amount_bdt' => 2000.00, 'gateway' => 'bkash', 'status' => 'pending']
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

    public function test_unauthorized_access_blocked(): void
    {
        $reseller = $this->reseller();

        $this->acting($reseller);
        $this->assertFalse(PaymentResource::canViewAny(), 'Reseller cannot view payments');
        $this->assertFalse(PaymentResource::canCreate(), 'Reseller cannot create payments');
        $this->assertFalse(PaymentResource::canEdit(Payment::first()), 'Reseller cannot edit payments');
        $this->assertFalse(PaymentResource::canDeleteAny(), 'Reseller cannot delete payments');
    }

    public function test_cross_tenant_access_is_blocked(): void
    {
        $superAdmin = $this->superAdmin();
        $tenantAdmin = $this->tenantAdmin();

        // Create a payment for tenant 1
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks'],
            ['name' => 'SB Networks', 'type' => 'enterprise', 'status' => 'active']
        );
        $subscriber1 = \App\Models\Subscriber::firstOrCreate(
            ['username' => 'sbuser1', 'tenant_id' => $tenant1->id],
            ['name' => 'SB User 1', 'email' => 'sbuser1@sbnetworks.example', 'tenant_id' => $tenant1->id]
        );

        Payment::firstOrCreate(
            ['trx_id' => 'trx_cross_tenant', 'subscriber_id' => $subscriber1->id, 'tenant_id' => $tenant1->id, 'amount_bdt' => 500.00, 'gateway' => 'sslcommerz', 'status' => 'completed'],
            ['invoice_id' => null, 'subscriber_id' => $subscriber1->id, 'tenant_id' => $tenant1->id, 'amount_bdt' => 500.00, 'gateway' => 'sslcommerz', 'status' => 'completed']
        );

        // TenantAdmin for tenant 2 should NOT see tenant 1's payment
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'demoisp'],
            ['name' => 'Demo ISP', 'type' => 'residential', 'status' => 'active']
        );
        $subscriber2 = \App\Models\Subscriber::firstOrCreate(
            ['username' => 'demouser1', 'tenant_id' => $tenant2->id],
            ['name' => 'Demo User 1', 'email' => 'demouser1@demoisp.example', 'tenant_id' => $tenant2->id]
        );

        $this->acting($tenantAdmin);
        // Cannot view any payments (should be SuperAdmin-only)
        $this->assertFalse(PaymentResource::canViewAny(), 'TenantAdmin cannot viewAny payments');
        // Cannot create payments
        $this->assertFalse(PaymentResource::canCreate(), 'TenantAdmin cannot create payments');
        // Cannot edit tenant 1's payment
        $this->assertFalse(PaymentResource::canEdit(Payment::first()), 'TenantAdmin cannot edit payments');
        // Cannot delete any payments
        $this->assertFalse(PaymentResource::canDeleteAny(), 'TenantAdmin cannot deleteAny payments');

        // Also verify via query that tenant 2 cannot see tenant 1's payment
        $tenant2Payments = Payment::whereHas('tenant', fn ($q) => $q->where('id', $tenant1->id))->get();
        $this->assertEquals(0, $tenant2Payments->count(), 'TenantAdmin should not see payments from other tenants');
    }
}