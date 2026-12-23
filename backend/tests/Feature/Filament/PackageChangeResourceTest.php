<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\PackageChangeResource;
use App\Models\PackageChange;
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
 * P0-08: Package Change History Resource Tests
 *
 * Asserts that:
 * - SuperAdmin can view/create/edit/delete package changes
 * - TenantAdmin cannot access the resource
 * - Package change records are tenant-scoped
 * - Pro-rata calculation works via PlanChangeService
 * - Change types (immediate, scheduled, cancel, approve) are supported
 */
class PackageChangeResourceTest extends TestCase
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
            ['email' => 'superadmin.p0.08@example.isp'],
            [
                'name' => 'Super Admin P0-08',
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
            ['email' => 'tenantadmin.p0.08@example.isp'],
            [
                'name' => 'Tenant Admin P0-08',
                'password' => bcrypt('password'),
                'tenant_id' => $tenantId ?? 2,
                'role' => RbacService::ROLE_TENANT_ADMIN,
                'status' => 'active',
            ]
        );

        if ($tenantId !== null && (int) $user->tenant_id !== $tenantId) {
            $user->forceFill(['tenant_id' => $tenantId])->save();
            $user->refresh();
        }

        return $user;
    }

    public function test_policies_are_registered(): void
    {
        $this->acting($this->superAdmin());
        $record = new PackageChange;

        $this->assertTrue(PackageChangeResource::canViewAny(), 'SuperAdmin can viewAny');
        $this->assertTrue(PackageChangeResource::canCreate(), 'SuperAdmin can create');
        $this->assertTrue(PackageChangeResource::canEdit($record), 'SuperAdmin can edit');
        $this->assertTrue(PackageChangeResource::canDelete($record), 'SuperAdmin can delete');
        $this->assertTrue(PackageChangeResource::canDeleteAny(), 'SuperAdmin can deleteAny');
    }

    public function test_tenant_admin_cannot_access_resource(): void
    {
        $this->acting($this->tenantAdmin());
        $record = new PackageChange;

        $this->assertFalse(PackageChangeResource::canViewAny(), 'TenantAdmin cannot viewAny');
        $this->assertFalse(PackageChangeResource::canCreate(), 'TenantAdmin cannot create');
        $this->assertFalse(PackageChangeResource::canEdit($record), 'TenantAdmin cannot edit');
        $this->assertFalse(PackageChangeResource::canDelete($record), 'TenantAdmin cannot delete');
        $this->assertFalse(PackageChangeResource::canDeleteAny(), 'TenantAdmin cannot deleteAny');
    }

    public function test_package_change_record_is_tenant_scoped(): void
    {
        $superAdmin = $this->superAdmin();

        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'sbnetworks-p008'],
            ['name' => 'SB Networks P0-08', 'type' => 'residential', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'demoisp-p008'],
            ['name' => 'Demo ISP P0-08', 'type' => 'residential', 'status' => 'active']
        );
        $tenantAdmin = $this->tenantAdmin((int) $tenant2->id);

        $this->acting($superAdmin);
        $this->tenantContext->setTenantId($tenant1->id);

        $change1 = PackageChange::create([
            'tenant_id' => $tenant1->id,
            'package_id' => 1,
            'subscriber_id' => 'sub-p008-tenant1',
            'change_type' => 'immediate',
            'status' => 'completed',
            'net_adjustment_bdt' => 100.00,
        ]);

        $this->tenantContext->setTenantId($tenant2->id);

        $change2 = PackageChange::create([
            'tenant_id' => $tenant2->id,
            'package_id' => 2,
            'subscriber_id' => 'sub-p008-tenant2',
            'change_type' => 'scheduled',
            'status' => 'pending',
            'net_adjustment_bdt' => 50.00,
        ]);

        // TenantAdmin for tenant2 should only see tenant2's package changes
        $this->acting($tenantAdmin);
        $tenant2Changes = PackageChange::all();
        $this->assertCount(1, $tenant2Changes, 'TenantAdmin should only see their tenant package changes');
        $this->assertEquals($tenant2->id, $tenant2Changes->first()->tenant_id);
    }

    public function test_pro_rata_calculation_works(): void
    {
        $this->acting($this->superAdmin());

        $oldTariff = Tariff::firstOrCreate(
            ['tenant_id' => 1, 'name' => 'Plan 10M Basic P0-08'],
            ['rate_limit' => '10M/10M', 'price_bdt' => 500.00, 'validity_days' => 30]
        );

        $newTariff = Tariff::firstOrCreate(
            ['tenant_id' => 1, 'name' => 'Plan 20M Ultra P0-08'],
            ['rate_limit' => '20M/20M', 'price_bdt' => 1000.00, 'validity_days' => 30]
        );

        $tenant = Tenant::firstOrCreate(
            ['slug' => 'test-tenant-p008-sub'],
            ['name' => 'Test Tenant Sub P0-08', 'type' => 'residential', 'status' => 'active']
        );

        $subscriber = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'tariff_id' => $oldTariff->tariff_id,
            'username' => 'sub_prorata_p008',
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

    public function test_change_types_are_supported(): void
    {
        $this->acting($this->superAdmin());

        $changeTypes = ['immediate', 'scheduled', 'cancel', 'approve'];

        foreach ($changeTypes as $type) {
            $change = PackageChange::create([
                'tenant_id' => 1,
                'package_id' => 1,
                'subscriber_id' => 'sub-p008-'.Str::random(6),
                'change_type' => $type,
                'status' => 'pending',
                'net_adjustment_bdt' => 0.00,
            ]);

            $this->assertSame($type, $change->change_type);
            $this->assertSame('pending', $change->status);
        }
    }
}
