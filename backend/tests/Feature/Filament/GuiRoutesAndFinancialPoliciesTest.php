<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\IpPoolResource;
use App\Filament\Resources\LedgerEntryResource;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Verifies the 4 fixed dead Filament route references and the 4 fail-closed
 * tenant-scoped financial/immutable-ledger policies.
 */
class GuiRoutesAndFinancialPoliciesTest extends TestCase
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

    public function test_fixed_filament_routes_exist_and_dead_routes_are_removed(): void
    {
        $this->assertTrue(Route::has('filament.admin.resources.ledger-entries.index'));
        $this->assertTrue(Route::has('filament.admin.resources.ip-pools.create'));

        $this->assertFalse(Route::has('filament.admin.resources.ledger-entry-resource.index'));
        $this->assertFalse(Route::has('filament.resources.ip-pools.create'));
        $this->assertFalse(Route::has('filament.admin.resources.network-alarms.edit'));

        $tenant = Tenant::query()->firstOrFail();

        $ledgerUrl = LedgerEntryResource::getUrl('index', ['tenant' => $tenant]);
        $ipPoolCreateUrl = IpPoolResource::getUrl('create', ['tenant' => $tenant]);

        $this->assertStringContainsString('/ledger-entries', $ledgerUrl);
        $this->assertStringContainsString('/ip-pools/create', $ipPoolCreateUrl);

        $ledgerSrc = (string) file_get_contents(app_path('Filament/Resources/LedgerEntryResource.php'));
        $ipPoolSrc = (string) file_get_contents(app_path('Filament/Resources/IpPoolResource/Pages/ListIpPools.php'));
        $nocSrc = (string) file_get_contents(app_path('Filament/Pages/NocCommandCenter.php'));

        $this->assertStringNotContainsString('ledger-entry-resource.index', $ledgerSrc);
        $this->assertStringNotContainsString('filament.resources.ip-pools.create', $ipPoolSrc);
        $this->assertStringNotContainsString('network-alarms.edit', $nocSrc);
    }

    public function test_bank_statement_policies_enforce_strict_tenant_isolation(): void
    {
        $superAdmin = $this->makeUser(RbacService::ROLE_SUPER_ADMIN, null);
        $tenant1Admin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, 1);
        $tenant2Admin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, 2);
        $nullTenantAdmin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, null);

        $stmt1 = (new BankStatement)->forceFill(['statement_id' => (string) Str::uuid(), 'tenant_id' => 1]);
        $line1 = (new BankStatementLine)->forceFill(['line_id' => (string) Str::uuid(), 'tenant_id' => 1]);
        $stmtNull = (new BankStatement)->forceFill(['statement_id' => (string) Str::uuid(), 'tenant_id' => null]);

        // SuperAdmin full access
        $this->assertTrue(Gate::forUser($superAdmin)->allows('view', $stmt1));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('update', $line1));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('delete', $stmt1));

        // Same-tenant allowed for view/update, denied for delete
        $this->assertTrue(Gate::forUser($tenant1Admin)->allows('view', $stmt1));
        $this->assertTrue(Gate::forUser($tenant1Admin)->allows('update', $stmt1));
        $this->assertTrue(Gate::forUser($tenant1Admin)->allows('view', $line1));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('delete', $stmt1));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('deleteAny', BankStatement::class));

        // Cross-tenant strictly denied
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('view', $stmt1));
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('update', $stmt1));
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('view', $line1));
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('update', $line1));

        // Null tenant fails closed
        $this->assertFalse(Gate::forUser($nullTenantAdmin)->allows('view', $stmt1));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('view', $stmtNull));
    }

    public function test_ledger_account_and_immutable_ledger_entry_policies(): void
    {
        $superAdmin = $this->makeUser(RbacService::ROLE_SUPER_ADMIN, null);
        $tenant1Admin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, 1);
        $tenant2Admin = $this->makeUser(RbacService::ROLE_TENANT_ADMIN, 2);
        $auditor1 = $this->makeUser(RbacService::ROLE_BILLING_AUDITOR, 1);
        $noc1 = $this->makeUser(RbacService::ROLE_NOC_ENGINEER, 1);

        $account1 = (new LedgerAccount)->forceFill(['id' => 1, 'tenant_id' => 1]);
        $entry1 = (new LedgerEntry)->forceFill(['id' => 1, 'tenant_id' => 1]);
        $entryNull = (new LedgerEntry)->forceFill(['id' => 2, 'tenant_id' => null]);

        // LedgerAccount tenant scoping & role gates
        $this->assertTrue(Gate::forUser($superAdmin)->allows('delete', $account1));
        $this->assertTrue(Gate::forUser($tenant1Admin)->allows('view', $account1));
        $this->assertTrue(Gate::forUser($tenant1Admin)->allows('update', $account1));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('delete', $account1));
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('view', $account1));
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('update', $account1));
        $this->assertTrue(Gate::forUser($auditor1)->allows('view', $account1));
        $this->assertFalse(Gate::forUser($auditor1)->allows('update', $account1));
        $this->assertFalse(Gate::forUser($noc1)->allows('viewAny', LedgerAccount::class));

        // LedgerEntry is strictly append-only (update/delete denied even for SuperAdmin)
        $this->assertTrue(Gate::forUser($superAdmin)->allows('view', $entry1));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('create', LedgerEntry::class));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('update', $entry1));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('delete', $entry1));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('deleteAny', LedgerEntry::class));

        // Cross-tenant and null-tenant strictly denied
        $this->assertTrue(Gate::forUser($tenant1Admin)->allows('view', $entry1));
        $this->assertFalse(Gate::forUser($tenant2Admin)->allows('view', $entry1));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('view', $entryNull));
        $this->assertFalse(Gate::forUser($tenant1Admin)->allows('create', LedgerEntry::class));
        $this->assertFalse(Gate::forUser($noc1)->allows('viewAny', LedgerEntry::class));
    }
}
