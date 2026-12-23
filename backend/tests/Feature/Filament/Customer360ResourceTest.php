<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\Customer360Resource;
use App\Filament\Resources\Customer360Resource\Pages\ListCustomer360;
use App\Models\Subscriber;
use App\Models\Tariff;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\PlanChangeService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P0-13: Customer 360 Dashboard Resource Tests
 *
 * Asserts that:
 * - SuperAdmin can view/create the Customer360 resource
 * - TenantAdmin cannot view/create the resource
 * - Resource policies are properly registered
 * - ListCustomer360 exposes all 9 quick actions backed by domain services
 * - Pro-rata calculation works via PlanChangeService
 */
class Customer360ResourceTest extends TestCase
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

    private function superAdmin(): User
    {
        return User::firstOrCreate(
            ['email' => 'superadmin.p0.13@example.isp'],
            [
                'name' => 'Super Admin P0-13',
                'password' => bcrypt('SuperAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function tenantAdmin(?int $tenantId = 2): User
    {
        $user = User::firstOrCreate(
            ['email' => 'tenantadmin.p0.13@example.isp'],
            [
                'name' => 'Tenant Admin P0-13',
                'password' => bcrypt('password'),
                'tenant_id' => 2,
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'status' => 'active',
            ]
        );

        if ((int) $user->tenant_id !== $tenantId) {
            $user->forceFill(['tenant_id' => $tenantId])->save();
            $user->refresh();
        }

        return $user;
    }

    public function test_policies_are_registered(): void
    {
        $this->acting($this->superAdmin());
        $subscriber = new Subscriber;

        $this->assertTrue(Customer360Resource::canViewAny(), 'SuperAdmin can viewAny');
        $this->assertTrue(Customer360Resource::canCreate(), 'SuperAdmin can create');
        $this->assertFalse(Customer360Resource::canEdit($subscriber), 'SuperAdmin cannot edit (read-only dashboard)');
        $this->assertFalse(Customer360Resource::canDelete($subscriber), 'SuperAdmin cannot delete (read-only dashboard)');
        $this->assertFalse(Customer360Resource::canDeleteAny(), 'SuperAdmin cannot deleteAny (read-only dashboard)');
    }

    public function test_tenant_admin_cannot_access_resource(): void
    {
        $this->acting($this->tenantAdmin());

        $this->assertFalse(Customer360Resource::canViewAny(), 'TenantAdmin cannot viewAny');
        $this->assertFalse(Customer360Resource::canCreate(), 'TenantAdmin cannot create');
    }

    public function test_list_customer_360_exposes_nine_quick_actions(): void
    {
        $page = new ListCustomer360;
        $method = new \ReflectionMethod($page, 'getTableActions');
        $method->setAccessible(true);
        $actions = $method->invoke($page);

        $this->assertCount(9, $actions, 'Customer 360 must expose exactly 9 quick actions');

        $actionNames = array_map(fn ($action) => $action->getName(), $actions);

        $this->assertContains('sync_radius', $actionNames);
        $this->assertContains('coa_bandwidth_change', $actionNames);
        $this->assertContains('pod_disconnect', $actionNames);
        $this->assertContains('view_package_details', $actionNames);
        $this->assertContains('change_plan', $actionNames);
        $this->assertContains('issue_credit_note', $actionNames);
        $this->assertContains('process_refund', $actionNames);
        $this->assertContains('set_vacation_mode', $actionNames);
        $this->assertContains('view_billing_history', $actionNames);
    }

    public function test_super_admin_can_access_resource(): void
    {
        $this->acting($this->superAdmin());

        $tenant = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-p013'],
            ['name' => 'Test Tenant P0-13', 'type' => 'residential', 'status' => 'active']
        );

        $this->assertTrue(Customer360Resource::canViewAny());
        $this->assertTrue(Customer360Resource::canCreate());
    }

    public function test_pro_rata_calculation_works(): void
    {
        $this->acting($this->superAdmin());

        $oldTariff = Tariff::firstOrCreate(
            ['tenant_id' => 1, 'name' => 'Plan 10M Basic P0-13'],
            ['rate_limit' => '10M/10M', 'price_bdt' => 500.00, 'validity_days' => 30]
        );

        $newTariff = Tariff::firstOrCreate(
            ['tenant_id' => 1, 'name' => 'Plan 20M Ultra P0-13'],
            ['rate_limit' => '20M/20M', 'price_bdt' => 1000.00, 'validity_days' => 30]
        );

        $tenant = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-p013-sub'],
            ['name' => 'Test Tenant Sub P0-13', 'type' => 'residential', 'status' => 'active']
        );

        $subscriber = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'tariff_id' => $oldTariff->tariff_id,
            'username' => 'sub_360_p013',
            'bandwidth_profile' => '10M/10M',
            'status' => 'active',
            'expires_at' => now()->addDays(15),
            'created_at' => now(),
        ]);

        $planChangeService = app(PlanChangeService::class);
        $calc = $planChangeService->calculateProRata($subscriber, $newTariff);

        $this->assertArrayHasKey('subscriber_id', $calc);
        $this->assertArrayHasKey('current_tariff', $calc);
        $this->assertArrayHasKey('new_tariff', $calc);
        $this->assertArrayHasKey('net_adjustment_bdt', $calc);
        $this->assertArrayHasKey('is_upgrade', $calc);

        $this->assertTrue($calc['is_upgrade'], 'Upgrade from 10M to 20M should be an upgrade');
        $this->assertGreaterThan(0, $calc['net_adjustment_bdt'], 'Pro-rata charge should be positive for upgrade');
        $this->assertGreaterThan(0, $calc['unused_credit_bdt'], 'Unused credit should be positive');
        $this->assertGreaterThan(0, $calc['new_charge_bdt'], 'New charge should be positive');
    }
}
