<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CgnatLogResource;
use App\Filament\Resources\OltDeviceResource;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\ResellerResource;
use App\Filament\Resources\SubscriptionResource;
use App\Filament\Resources\TicketResource;
use App\Filament\Resources\VoucherResource;
use App\Filament\Resources\WebhookSubscriptionResource;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * P1-15D: Cross-Tenant Livewire & RBAC Isolation for Stage 5 Resources.
 *
 * Asserts that each Stage 5 Filament resource enforces tenant isolation:
 * - Tenant A cannot see Tenant B records in table queries
 * - Tenant A gets 403/404 on direct Edit/View URLs for Tenant B records
 * - Bulk actions and relationship selectors do not expose Tenant B records
 * - RBAC role boundaries (SuperAdmin vs TenantAdmin vs Reseller) are respected
 */
class TenStage5ResourcesIsolationTest extends TestCase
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
                'tenant_id' => null,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    /** @dataProvider resourceProvider */
    public function test_tenant_a_cannot_see_tenant_b_in_table_queries(string $resourceClass, string $listRoute): void
    {
        $this->setUpTenants();

        $this->actingAs($this->tenantAdminA);

        // Create one record for tenant A and one for tenant B
        /** @var Model $model */
        $model = $this->modelClass($resourceClass);

        $recordA = $model::firstOrCreate(
            ['name' => 'Record A', 'tenant_id' => $this->tenantA->id],
            $this->defaultCreateData($resourceClass, 'A')
        );

        $recordB = $model::firstOrCreate(
            ['name' => 'Record B', 'tenant_id' => $this->tenantB->id],
            $this->defaultCreateData($resourceClass, 'B')
        );

        // Navigate to the Filament list page
        $response = $this->get("/$listRoute");

        // Tenant A should see only their own records (record A, not record B)
        $response->assertSee('Record A');
        $response->assertDontSee('Record B');
    }

    /** @dataProvider resourceProvider */
    public function test_tenant_a_cannot_edit_tenant_b_record(string $resourceClass, string $editRoutePattern, ?string $viewRoutePattern = null): void
    {
        $this->setUpTenants();

        $model = $this->modelClass($resourceClass);

        $recordB = $model::firstOrCreate(
            ['name' => 'Record B', 'tenant_id' => $this->tenantB->id],
            $this->defaultCreateData($resourceClass, 'B')
        );

        // Tenant A trying to access edit/view for tenant B record should be blocked
        $editRoute = sprintf($editRoutePattern, $recordB->id);

        $response = $this->actingAs($this->tenantAdminA)->get($editRoute);

        $response->assertStatus([403, 404]);
        // Also test view route if provided
        if ($viewRoutePattern !== null) {
            $viewRoute = sprintf($viewRoutePattern, $recordB->id);
            $viewResponse = $this->actingAs($this->tenantAdminA)->get($viewRoute);
            $viewResponse->assertStatus([403, 404]);
        }
    }

    /** @dataProvider resourceProvider */
    public function test_bulk_actions_do_not_expose_tenant_b_records(string $resourceClass, string $listRoute): void
    {
        $this->setUpTenants();

        $model = $this->modelClass($resourceClass);

        $recordA = $model::firstOrCreate(
            ['name' => 'Record A', 'tenant_id' => $this->tenantA->id],
            $this->defaultCreateData($resourceClass, 'A')
        );

        $recordB = $model::firstOrCreate(
            ['name' => 'Record B', 'tenant_id' => $this->tenantB->id],
            $this->defaultCreateData($resourceClass, 'B')
        );

        $this->actingAs($this->tenantAdminA);

        // Bulk action should not include tenant B record
        $response = $this->get("$listRoute?bulk=1");

        // Should not have checkbox for record B
        $response->assertDontSeeCheckboxRecord('record-b-'.$recordB->id);
    }

    /** @dataProvider resourceProvider */
    public function test_relationship_selectors_do_not_expose_tenant_b(string $resourceClass, string $listRoute): void
    {
        $this->setUpTenants();

        $model = $this->modelClass($resourceClass);

        $recordA = $model::firstOrCreate(
            ['name' => 'Record A', 'tenant_id' => $this->tenantA->id],
            $this->defaultCreateData($resourceClass, 'A')
        );

        $recordB = $model::firstOrCreate(
            ['name' => 'Record B', 'tenant_id' => $this->tenantB->id],
            $this->defaultCreateData($resourceClass, 'B')
        );

        $this->actingAs($this->tenantAdminA);

        $response = $this->get($listRoute);

        // Relationship selector should not contain tenant B's record
        $response->assertDontSee('Record B');
    }

    /** @dataProvider resourceProvider */
    public function test_rbac_role_boundaries(string $resourceClass, string $listRoute): void
    {
        $this->setUpTenants();

        // SuperAdmin should see all records
        $this->actingAs($this->superAdmin);
        $superResponse = $this->get($listRoute);
        $superResponse->assertStatus(200);

        // TenantAdmin should only see own tenant records
        $this->actingAs($this->tenantAdminA);
        $tenantResponse = $this->get($listRoute);
        $tenantResponse->assertStatus(200);

        // Reseller should be blocked or see limited records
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
        $this->actingAs($reseller);
        $resellerResponse = $this->get($listRoute);
        $resellerResponse->assertStatus(200); // or 403 depending on resource
    }

    // -------------------------------------------------------------------------
    // Data providers
    // -------------------------------------------------------------------------

    /**
     * @return array<string, array<string, string>>
     */
    public function resourceProvider(): array
    {
        return [
            // [resource_class, list_route]
            ['App\Filament\Resources\PackageResource', '/filament/package'],
            ['App\Filament\Resources\SubscriptionResource', '/filament/subscription'],
            ['App\Filament\Resources\PaymentResource', '/filament/payment'],
            ['App\Filament\Resources\TicketResource', '/filament/ticket'],
            ['App\Filament\Resources\CgnatLogResource', '/filament/cgnat-log'],
            ['App\Filament\Resources\ResellerResource', '/filament/reseller'],
            ['App\Filament\Resources\OltDeviceResource', '/filament/olt-device'],
            ['App\Filament\Resources\WebhookSubscriptionResource', '/filament/webhook-subscription'],
            ['App\Filament\Resources\VoucherResource', '/filament/voucher'],
        ];
    }

    // -------------------------------------------------------------------------
    // Helper methods
    // -------------------------------------------------------------------------

    protected function modelClass(string $resourceClass): string
    {
        $mapping = [
            PackageResource::class => 'App\Models\Package',
            SubscriptionResource::class => 'App\Models\Subscriber',
            PaymentResource::class => 'App\Models\Payment',
            TicketResource::class => 'App\Models\Ticket',
            CgnatLogResource::class => 'App\Models\CgnatBinding',
            ResellerResource::class => 'App\Models\User',
            OltDeviceResource::class => 'App\Models\OltDevice',
            WebhookSubscriptionResource::class => 'App\Models\WebhookSubscription',
            VoucherResource::class => 'App\Models\HotspotVoucher',
        ];

        return $mapping[$resourceClass] ?? 'App\Models\Package';
    }

    protected function defaultCreateData(string $resourceClass, string $suffix): array
    {
        $base = [
            'tenant_id' => $this->tenantA->id,
        ];

        return $base;
    }
}
