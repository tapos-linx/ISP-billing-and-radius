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
use Illuminate\Support\Facades\Gate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * P1-01: Filament resource & destructive-action authorization.
 *
 * Asserts the Laravel policies (wired to RbacService) are consulted
 * server-side by Filament resources and custom destructive actions,
 * not merely hidden by UI confirmation dialogs.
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
        Auth::setUser($user);
        if ($user->role === RbacService::ROLE_SUPER_ADMIN) {
            $this->tenantContext->setTenantId(null);
            $this->tenantContext->setSuperAdmin(true);
        } else {
            $this->tenantContext->setTenantId((int) $user->tenant_id);
            $this->tenantContext->setSuperAdmin(false);
        }
    }

    private function tenantAdmin(): User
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

    public function test_policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = User::find(1); // SuperAdmin, tenant_id 1
        $reseller = User::find(2);   // ResellerAgent, tenant_id 2

        $this->acting($superAdmin);
        $this->assertTrue(Gate::allows('viewAny', Tenant::class), 'SuperAdmin can view tenants');
        $this->assertTrue(Gate::allows('create', Tenant::class), 'SuperAdmin can create tenants');

        $this->acting($reseller);
        $this->assertFalse(Gate::allows('create', Tenant::class), 'Reseller cannot create tenants');
        $this->assertFalse(Gate::allows('deleteAny', Tenant::class), 'Reseller cannot bulk-delete tenants');
    }

    public function test_tenant_resource_restricted_to_superadmin(): void
    {
        $superAdmin = User::find(1);
        $reseller = User::find(2);
        $tenant = Tenant::first();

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
        $tenant2 = User::find(2); // ResellerAgent, tenant_id 2
        $tenant3Sub = Subscriber::withoutGlobalScopes()
            ->where('tenant_id', 3)
            ->firstOrFail();

        $this->acting($tenant2);

        // Cross-tenant edit must be denied server-side by the policy.
        $this->assertFalse(SubscriberResource::canEdit($tenant3Sub), 'Tenant 2 must not edit a Tenant 3 subscriber');
        $this->assertFalse(SubscriberResource::canDelete($tenant3Sub), 'Tenant 2 must not delete a Tenant 3 subscriber');

        // Gate policy must also deny cross-tenant access.
        $this->assertFalse(Gate::allows('update', $tenant3Sub));
        $this->assertFalse(Gate::allows('delete', $tenant3Sub));
    }

    public function test_subscriber_same_tenant_edit_allowed_for_authorized_roles(): void
    {
        $tenant2 = User::find(2); // ResellerAgent has subscribers.update
        $sub2 = Subscriber::withoutGlobalScopes()
            ->where('tenant_id', 2)
            ->firstOrFail();

        $this->acting($tenant2);
        $this->assertTrue(SubscriberResource::canEdit($sub2), 'Tenant 2 reseller can edit own-tenant subscriber');
        $this->assertTrue(Gate::allows('update', $sub2));

        $noperm = User::find(4); // BillingClerk: no subscribers.update
        $this->acting($noperm);
        $this->assertFalse(SubscriberResource::canEdit($sub2), 'BillingClerk cannot edit subscribers');
    }

    public function test_subscriber_create_is_role_gated(): void
    {
        $reseller = User::find(2); // subscribers.create granted
        $clerk = User::find(4);  // BillingClerk: no subscribers.create

        $this->acting($reseller);
        $this->assertTrue(SubscriberResource::canCreate());

        $this->acting($clerk);
        $this->assertFalse(SubscriberResource::canCreate());
    }

    public function test_nas_destructive_actions_role_gated(): void
    {
        $superAdmin = User::find(1);
        $reseller = User::find(2); // ResellerAgent: no nas.manage
        $noc = User::firstOrCreate(
            ['email' => 'noc.p1.01@example.isp'],
            ['name' => 'NOC P1-01', 'password' => bcrypt('password'), 'tenant_id' => 1, 'role' => RbacService::ROLE_NOC_ENGINEER, 'status' => 'active'],
        );

        $this->acting($noc);
        $this->assertTrue(NasResource::canCreate(), 'NOC can create NAS (nas.manage)');
        $this->assertTrue(NasResource::canViewAny(), 'NOC can view NAS');

        $this->acting($reseller);
        $this->assertFalse(NasResource::canCreate(), 'Reseller cannot create NAS');
        $this->assertFalse(NasResource::canDeleteAny(), 'Reseller cannot bulk-delete NAS');

        $this->acting($superAdmin);
        $this->assertTrue(NasResource::canDeleteAny());
    }

    public function test_invoice_edit_restricted_to_superadmin_per_rbac(): void
    {
        $superAdmin = User::find(1);
        $tenantAdmin = $this->tenantAdmin();
        $invoice = Invoice::first();

        if (! $invoice) {
            $this->markTestSkipped('No invoice fixture present');
        }

        $this->acting($superAdmin);
        $this->assertTrue(InvoiceResource::canEdit($invoice));

        $this->acting($tenantAdmin);
        $this->assertFalse(InvoiceResource::canEdit($invoice), 'TenantAdmin cannot edit invoices (no invoices.update permission)');
    }

    public function test_cross_tenant_invoice_access_blocked(): void
    {
        $tenant2 = User::find(2);
        $inv3 = Invoice::withoutGlobalScopes()
            ->where('tenant_id', 3)
            ->firstOrFail();

        $this->acting($tenant2);
        $this->assertFalse(Gate::allows('view', $inv3), 'Cross-tenant invoice view must be blocked');
        $this->assertFalse(Gate::allows('update', $inv3));
    }
}
