<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\BankReconciliation\BankReconciliationPage;
use App\Filament\BankReconciliation\Pages\ImportBankStatementPage;
use App\Filament\Resources\BeftnBatchResource;
use App\Models\BeftnBatch;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Verifies fail-closed access control and removal of hardcoded `?? 1` tenant
 * fallbacks in BankReconciliationPage / ImportBankStatementPage, plus RBAC and
 * tenant isolation for BeftnBatchResource / BeftnBatchPolicy.
 */
class BankReconciliationSecurityAndBeftnTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function makeUser(string $role, ?int $tenantId): User
    {
        $user = new User;
        $user->forceFill([
            'id' => random_int(100000, 999999),
            'name' => "{$role} User",
            'email' => Str::lower($role).'.'.Str::random(6).'@example.isp',
            'role' => $role,
            'tenant_id' => $tenantId,
            'status' => 'active',
        ]);

        return $user;
    }

    private function ensureTenant(int $preferredId, string $suffix): Tenant
    {
        $existing = Tenant::query()->find($preferredId);
        if ($existing instanceof Tenant) {
            return $existing;
        }

        /** @var Tenant $tenant */
        $tenant = Tenant::query()->create([
            'name' => "BEFTN Test Tenant {$suffix}",
            'slug' => "beftn-test-{$suffix}-".Str::lower(Str::random(5)),
        ]);

        return $tenant;
    }

    public function test_bank_reconciliation_pages_enforce_fail_closed_can_access(): void
    {
        auth()->logout();
        $this->assertFalse(BankReconciliationPage::canAccess());
        $this->assertFalse(ImportBankStatementPage::canAccess());

        $allowedWithTenant = [
            RbacService::ROLE_SUPER_ADMIN,
            RbacService::ROLE_TENANT_ADMIN,
            RbacService::ROLE_BILLING_AUDITOR,
            RbacService::ROLE_BILLING_CLERK,
        ];
        foreach ($allowedWithTenant as $role) {
            $this->actingAs($this->makeUser($role, 1));
            $this->assertTrue(BankReconciliationPage::canAccess(), "{$role} should access BankReconciliationPage");
            $this->assertTrue(ImportBankStatementPage::canAccess(), "{$role} should access ImportBankStatementPage");
        }

        $deniedRoles = [
            RbacService::ROLE_RESELLER_AGENT,
            RbacService::ROLE_HR_MANAGER,
            RbacService::ROLE_NOC_ENGINEER,
        ];
        foreach ($deniedRoles as $role) {
            $this->actingAs($this->makeUser($role, 1));
            $this->assertFalse(BankReconciliationPage::canAccess(), "{$role} must be denied BankReconciliationPage");
            $this->assertFalse(ImportBankStatementPage::canAccess(), "{$role} must be denied ImportBankStatementPage");
        }

        // Non-SuperAdmin with null tenant_id must fail closed
        $this->actingAs($this->makeUser(RbacService::ROLE_TENANT_ADMIN, null));
        $this->assertFalse(BankReconciliationPage::canAccess());
        $this->assertFalse(ImportBankStatementPage::canAccess());
    }

    public function test_bank_reconciliation_pages_have_no_hardcoded_tenant_fallback(): void
    {
        $reconSrc = (string) file_get_contents(app_path('Filament/BankReconciliation/BankReconciliationPage.php'));
        $importSrc = (string) file_get_contents(app_path('Filament/BankReconciliation/Pages/ImportBankStatementPage.php'));

        $this->assertStringNotContainsString('?? 1', $reconSrc);
        $this->assertStringNotContainsString('->default(1)', $reconSrc);
        $this->assertStringNotContainsString('?? 1', $importSrc);
        $this->assertStringNotContainsString('->default(1)', $importSrc);

        // Runtime fail-closed abort(403) when null-tenant user resolves tenant_id
        $this->actingAs($this->makeUser(RbacService::ROLE_BILLING_CLERK, null));
        try {
            BankReconciliationPage::resolveTenantId();
            $this->fail('Expected 403 HttpException for null-tenant BankReconciliationPage::resolveTenantId()');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        try {
            ImportBankStatementPage::resolveTenantId();
            $this->fail('Expected 403 HttpException for null-tenant ImportBankStatementPage::resolveTenantId()');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Explicit tenant user resolves strictly to own tenant_id
        $this->actingAs($this->makeUser(RbacService::ROLE_TENANT_ADMIN, 42));
        $this->assertSame(42, BankReconciliationPage::resolveTenantId());
        $this->assertSame(42, ImportBankStatementPage::resolveTenantId());
    }

    public function test_beftn_batch_resource_routes_policy_and_tenant_isolation(): void
    {
        $this->assertTrue(Route::has('filament.admin.resources.beftn-batches.index'));
        $this->assertTrue(Route::has('filament.admin.resources.beftn-batches.create'));
        $this->assertTrue(Route::has('filament.admin.resources.beftn-batches.edit'));

        $tenant1 = $this->ensureTenant(1, 't1');
        $tenant2 = $this->ensureTenant(2, 't2');

        $this->assertStringContainsString('/beftn-batches', BeftnBatchResource::getUrl('index', ['tenant' => $tenant1]));

        $batch1 = BeftnBatch::withoutGlobalScopes()->create([
            'tenant_id' => $tenant1->id,
            'batch_number' => 'DD-TEST-T1-'.strtoupper(Str::random(6)),
            'settlement_date' => now()->addWeekday()->toDateString(),
            'clearing_type' => 'BEFTN',
            'total_count' => 1,
            'total_amount_bdt' => 1500.00,
            'status' => 'pending',
        ]);
        $batch2 = BeftnBatch::withoutGlobalScopes()->create([
            'tenant_id' => $tenant2->id,
            'batch_number' => 'DD-TEST-T2-'.strtoupper(Str::random(6)),
            'settlement_date' => now()->addWeekday()->toDateString(),
            'clearing_type' => 'BEFTN',
            'total_count' => 1,
            'total_amount_bdt' => 2500.00,
            'status' => 'pending',
        ]);

        $superAdmin = $this->makeUser(RbacService::ROLE_SUPER_ADMIN, null);
        $admin1 = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, (int) $tenant1->id);
        $admin2 = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, (int) $tenant2->id);
        $auditor1 = $this->makeUser(RbacService::ROLE_BILLING_AUDITOR, (int) $tenant1->id);
        $clerk1 = $this->makeUser(RbacService::ROLE_BILLING_CLERK, (int) $tenant1->id);
        $noc1 = $this->makeUser(RbacService::ROLE_NOC_ENGINEER, (int) $tenant1->id);
        $nullAdmin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, null);

        $this->assertTrue(Gate::forUser($superAdmin)->allows('delete', $batch1));
        $this->assertTrue(Gate::forUser($admin1)->allows('view', $batch1));
        $this->assertTrue(Gate::forUser($admin1)->allows('update', $batch1));
        $this->assertFalse(Gate::forUser($admin1)->allows('delete', $batch1));
        $this->assertTrue(Gate::forUser($clerk1)->allows('update', $batch1));
        $this->assertTrue(Gate::forUser($auditor1)->allows('view', $batch1));
        $this->assertFalse(Gate::forUser($auditor1)->allows('update', $batch1));
        $this->assertFalse(Gate::forUser($noc1)->allows('viewAny', BeftnBatch::class));

        // Cross-tenant & null-tenant fail closed
        $this->assertFalse(Gate::forUser($admin2)->allows('view', $batch1));
        $this->assertFalse(Gate::forUser($admin2)->allows('update', $batch1));
        $this->assertFalse(Gate::forUser($nullAdmin)->allows('view', $batch1));

        // Query scoping
        $this->actingAs($admin1);
        app(TenantContext::class)->setTenantId((int) $tenant1->id);
        app(TenantContext::class)->setSuperAdmin(false);
        $ids = BeftnBatchResource::getEloquentQuery()->pluck('id')->all();
        $this->assertContains($batch1->id, $ids);
        $this->assertNotContains($batch2->id, $ids);

        $this->actingAs($nullAdmin);
        $this->assertSame([], BeftnBatchResource::getEloquentQuery()->pluck('id')->all());
    }
}
