<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\NasResource;
use App\Filament\Resources\SubscriberResource;
use App\Filament\Resources\TenantResource;
use App\Models\Invoice;
use App\Models\Nas;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P1-01: Filament resource & destructive-action authorization.
 *
 * Asserts the Laravel policies (wired to RbacService) are consulted
 * server-side by Filament resources and custom destructive actions,
 * not merely hidden by UI confirmation dialogs.
 *
 * Every actor and every cross-tenant record is provisioned by the test itself,
 * so the suite does not depend on the row ids of whatever seed happens to be
 * committed in the shared database.
 */
class FilamentResourceAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    private TenantContext $tenantContext;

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

    private function acting(User $user): void
    {
        $this->actingAs($user);
        if ($user->role === RbacService::ROLE_SUPER_ADMIN) {
            $this->tenantContext->setTenantId(null);
            $this->tenantContext->setSuperAdmin(true);
        } else {
            $this->tenantContext->setTenantId((int) $user->tenant_id);
            $this->tenantContext->setSuperAdmin(false);
        }
    }

    private function actor(string $role, int $tenantId, string $suffix): User
    {
        $user = User::firstOrCreate(
            ['email' => "{$suffix}.p1.01@example.isp"],
            [
                'name' => "{$suffix} P1-01",
                'password' => bcrypt('password'),
                'tenant_id' => $tenantId,
                'role' => $role,
                'status' => 'active',
            ]
        );

        // A previously persisted actor may still carry a different tenant.
        if ((int) $user->tenant_id !== $tenantId) {
            $user->forceFill(['tenant_id' => $tenantId])->save();
            $user->refresh();
        }

        return $user;
    }

    private function makeSubscriber(int $tenantId, string $label): Subscriber
    {
        return Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'username' => "p101_{$label}_".Str::lower(Str::random(6)),
            'status' => 'active',
        ]);
    }

    private function makeInvoice(int $tenantId, string $label): Invoice
    {
        return Invoice::withoutGlobalScopes()->create([
            'invoice_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'subscriber_id' => (string) Str::uuid(),
            'amount_bdt' => 1050.00,
            'subtotal_bdt' => 1000.00,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 50.00,
            'total_bdt' => 1050.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
            'mushak_6_3_number' => "MUSHAK-P101-{$label}",
        ]);
    }

    public function test_policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->actor(RbacService::ROLE_SUPER_ADMIN, 1, 'superadmin');
        $reseller = $this->actor(RbacService::ROLE_RESELLER_AGENT, 2, 'reseller');

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', Tenant::class), 'SuperAdmin can view tenants');
        $this->assertTrue(Gate::allows('create', Tenant::class), 'SuperAdmin can create tenants');

        $this->acting($reseller);
        $this->assertFalse(Gate::allows('create', Tenant::class), 'Reseller cannot create tenants');
        $this->assertFalse(Gate::allows('deleteAny', Tenant::class), 'Reseller cannot bulk-delete tenants');
    }

    public function test_tenant_resource_restricted_to_superadmin(): void
    {
        $superAdmin = $this->actor(RbacService::ROLE_SUPER_ADMIN, 1, 'superadmin');
        $reseller = $this->actor(RbacService::ROLE_RESELLER_AGENT, 2, 'reseller');
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'p101-tenant'],
            ['name' => 'P1-01 Tenant', 'type' => 'enterprise', 'status' => 'active']
        );

        $this->acting($superAdmin);
        $this->assertTrue(TenantResource::canViewAny());
        $this->assertTrue(TenantResource::canCreate());
        $this->assertTrue(TenantResource::canEdit($tenant));
        $this->assertTrue(TenantResource::canDelete($tenant));
        $this->assertTrue(TenantResource::canDeleteAny());

        $this->acting($reseller);
        $this->assertFalse(TenantResource::canViewAny(), 'TenantResource viewAny must be SuperAdmin-only');
        $this->assertFalse(TenantResource::canCreate(), 'TenantResource create must be SuperAdmin-only');
        $this->assertFalse(TenantResource::canDelete($tenant), 'TenantResource delete must be SuperAdmin-only');
        $this->assertFalse(TenantResource::canDeleteAny(), 'TenantResource deleteAny must be SuperAdmin-only');
    }

    public function test_subscriber_cross_tenant_edit_is_blocked(): void
    {
        $reseller = $this->actor(RbacService::ROLE_RESELLER_AGENT, 2, 'reseller');
        $ownSubscriber = $this->makeSubscriber(2, 'own');
        $foreignSubscriber = $this->makeSubscriber(3, 'foreign');

        $this->acting($reseller);

        // Cross-tenant edit must be denied server-side by the policy.
        $this->assertFalse(SubscriberResource::canEdit($foreignSubscriber), 'Tenant 2 must not edit a Tenant 3 subscriber');
        $this->assertFalse(SubscriberResource::canDelete($foreignSubscriber), 'Tenant 2 must not delete a Tenant 3 subscriber');

        // Gate policy must also deny cross-tenant access.
        $this->assertFalse(Gate::allows('update', $foreignSubscriber));
        $this->assertFalse(Gate::allows('delete', $foreignSubscriber));

        // Same-tenant remains allowed, proving the denial is tenant-scoped.
        $this->assertTrue(SubscriberResource::canEdit($ownSubscriber));
        $this->assertTrue(Gate::allows('update', $ownSubscriber));
    }

    public function test_subscriber_same_tenant_edit_allowed_for_authorized_roles(): void
    {
        $reseller = $this->actor(RbacService::ROLE_RESELLER_AGENT, 2, 'reseller');
        $clerk = $this->actor(RbacService::ROLE_BILLING_CLERK, 2, 'clerk');
        $sub2 = $this->makeSubscriber(2, 'same');

        $this->acting($reseller);
        $this->assertTrue(SubscriberResource::canEdit($sub2), 'Tenant 2 reseller can edit own-tenant subscriber');
        $this->assertTrue(Gate::allows('update', $sub2));

        $this->acting($clerk);
        $this->assertFalse(SubscriberResource::canEdit($sub2), 'BillingClerk cannot edit subscribers');
    }

    public function test_subscriber_create_is_role_gated(): void
    {
        $reseller = $this->actor(RbacService::ROLE_RESELLER_AGENT, 2, 'reseller');
        $clerk = $this->actor(RbacService::ROLE_BILLING_CLERK, 2, 'clerk');

        $this->acting($reseller);
        $this->assertTrue(SubscriberResource::canCreate());

        $this->acting($clerk);
        $this->assertFalse(SubscriberResource::canCreate());
    }

    public function test_nas_destructive_actions_role_gated(): void
    {
        $superAdmin = $this->actor(RbacService::ROLE_SUPER_ADMIN, 1, 'superadmin');
        $reseller = $this->actor(RbacService::ROLE_RESELLER_AGENT, 2, 'reseller');
        $noc = $this->actor(RbacService::ROLE_NOC_ENGINEER, 1, 'noc');

        $this->acting($noc);
        $this->assertTrue(NasResource::canCreate(), 'NOC can create NAS (nas.manage)');
        $this->assertTrue(NasResource::canViewAny(), 'NOC can view NAS');

        $this->acting($reseller);
        $this->assertFalse(NasResource::canCreate(), 'Reseller cannot create NAS');
        $this->assertFalse(NasResource::canDeleteAny(), 'Reseller cannot bulk-delete NAS');

        $this->acting($superAdmin);
        $this->assertTrue(NasResource::canDeleteAny());
    }

    public function test_nas_record_policy_blocks_cross_tenant_delete(): void
    {
        $reseller = $this->actor(RbacService::ROLE_RESELLER_AGENT, 2, 'reseller');
        $nas = Nas::withoutGlobalScopes()->create([
            'nasname' => '10.201.30.'.random_int(2, 250),
            'shortname' => 'P1-01 NAS',
            'type' => 'mikrotik',
            'ports' => 1812,
            'secret' => 'NasSecret#2026',
            'server' => 'default',
            'coa_port' => 3799,
            'tenant_id' => 3,
        ]);

        $this->acting($reseller);
        $this->assertFalse(Gate::allows('delete', $nas), 'Tenant 2 must not delete a Tenant 3 NAS');
    }

    public function test_invoice_edit_restricted_to_superadmin_per_rbac(): void
    {
        $superAdmin = $this->actor(RbacService::ROLE_SUPER_ADMIN, 1, 'superadmin');
        $tenantAdmin = $this->actor(RbacService::ROLE_TENANT_ADMIN, 2, 'tenantadmin');
        $invoice = $this->makeInvoice(1, 'superadmin');

        $this->acting($superAdmin);
        $this->assertTrue(InvoiceResource::canEdit($invoice));

        $this->acting($tenantAdmin);
        $this->assertFalse(InvoiceResource::canEdit($invoice), 'TenantAdmin cannot edit invoices (no invoices.update permission)');
    }

    public function test_cross_tenant_invoice_access_blocked(): void
    {
        $reseller = $this->actor(RbacService::ROLE_RESELLER_AGENT, 2, 'reseller');
        $inv3 = $this->makeInvoice(3, 'foreign');

        $this->acting($reseller);
        $this->assertFalse(Gate::allows('view', $inv3), 'Cross-tenant invoice view must be blocked');
        $this->assertFalse(Gate::allows('update', $inv3));
    }
}
