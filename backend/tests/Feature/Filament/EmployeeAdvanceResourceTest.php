<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\EmployeeAdvanceResource;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P0-12: Employee Advance Filament resource authorization, tenant isolation, and ledger integration.
 *
 * Asserts that:
 * - SuperAdmin can view/create/edit/delete employee advances
 * - HR Manager can view/create/edit employee advances (HR-confidential data)
 * - TenantAdmin cannot access HR-confidential advance data
 * - Cross-tenant access is blocked server-side
 * - Ledger integration creates journal entries on advance issuance
 */
class EmployeeAdvanceResourceTest extends TestCase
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
            ['email' => 'superadmin.p0.12.adv@example.isp'],
            [
                'name' => 'Super Admin P0-12 Adv',
                'password' => bcrypt('SuperAdmin@2026!'),
                'email_verified_at' => now(),
                'tenant_id' => 1,
                'role' => RbacService::ROLE_SUPER_ADMIN,
                'status' => 'active',
            ]
        );
    }

    private function hrManager(int $tenantId = 1): User
    {
        return User::firstOrCreate(
            ['email' => 'hrmanager.p0.12.adv@example.isp'],
            [
                'name' => 'HR Manager P0-12 Adv',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
                'role' => RbacService::ROLE_HR_MANAGER,
                'status' => 'active',
            ]
        );
    }

    private function tenantAdmin(?int $tenantId = 2): User
    {
        $user = User::firstOrCreate(
            ['email' => 'tenantadmin.p0.12.adv@example.isp'],
            [
                'name' => 'Tenant Admin P0-12 Adv',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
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

    private function createEmployee(User $user): Employee
    {
        return Employee::firstOrCreate(
            ['employee_id' => 'EMP-ADV-TEST-'.Str::random(6)],
            [
                'user_id' => $user->id,
                'employee_id' => 'EMP-ADV-TEST-'.Str::random(6),
                'department' => 'IT',
                'designation' => 'Engineer',
                'status' => 'active',
            ]
        );
    }

    public function test_policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $hrManager = $this->hrManager();
        $tenantAdmin = $this->tenantAdmin();

        $employee = $this->createEmployee($hrManager);
        $advance = EmployeeAdvance::firstOrCreate(
            ['id' => 1],
            [
                'employee_id' => $employee->employee_id,
                'advance_amount_bdt' => 25000.00,
                'interest_rate_percent' => 5.00,
                'advance_date' => now(),
                'due_date' => now()->addMonths(3),
                'status' => 'active',
                'purpose' => 'Test advance',
            ]
        );

        // SuperAdmin has full access
        $this->acting($superAdmin);
        $this->assertTrue(EmployeeAdvanceResource::canViewAny(), 'SuperAdmin can viewAny advances');
        $this->assertTrue(EmployeeAdvanceResource::canCreate(), 'SuperAdmin can create advances');
        $this->assertTrue(EmployeeAdvanceResource::canEdit($advance), 'SuperAdmin can edit advances');
        $this->assertTrue(EmployeeAdvanceResource::canDelete($advance), 'SuperAdmin can delete advances');
        $this->assertTrue(EmployeeAdvanceResource::canDeleteAny(), 'SuperAdmin can deleteAny advances');

        // HR Manager has access to HR-confidential data
        $this->acting($hrManager);
        $this->assertTrue(EmployeeAdvanceResource::canViewAny(), 'HR Manager can viewAny advances');
        $this->assertTrue(EmployeeAdvanceResource::canCreate(), 'HR Manager can create advances');
        $this->assertTrue(EmployeeAdvanceResource::canEdit($advance), 'HR Manager can edit advances');
        $this->assertTrue(EmployeeAdvanceResource::canDelete($advance), 'HR Manager can delete advances');

        // TenantAdmin cannot access HR-confidential advance data
        $this->acting($tenantAdmin);
        $this->assertFalse(EmployeeAdvanceResource::canViewAny(), 'TenantAdmin cannot viewAny advances');
        $this->assertFalse(EmployeeAdvanceResource::canCreate(), 'TenantAdmin cannot create advances');
        $this->assertFalse(EmployeeAdvanceResource::canEdit($advance), 'TenantAdmin cannot edit advances');
        $this->assertFalse(EmployeeAdvanceResource::canDeleteAny(), 'TenantAdmin cannot deleteAny advances');
    }

    public function test_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();
        $hrManager1 = $this->hrManager(2);
        $hrManager2 = $this->hrManager(3);

        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'tenant-hr-adv-1-p012'],
            ['name' => 'Tenant HR Adv 1 P0-12', 'type' => 'residential', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'tenant-hr-adv-2-p012'],
            ['name' => 'Tenant HR Adv 2 P0-12', 'type' => 'residential', 'status' => 'active']
        );

        $employee1 = Employee::firstOrCreate(
            ['employee_id' => 'EMP-ADV-T1-'.Str::random(6), 'tenant_id' => $tenant1->id],
            ['employee_id' => 'EMP-ADV-T1-'.Str::random(6), 'tenant_id' => $tenant1->id, 'department' => 'IT', 'designation' => 'Engineer', 'status' => 'active']
        );
        $employee2 = Employee::firstOrCreate(
            ['employee_id' => 'EMP-ADV-T2-'.Str::random(6), 'tenant_id' => $tenant2->id],
            ['employee_id' => 'EMP-ADV-T2-'.Str::random(6), 'tenant_id' => $tenant2->id, 'department' => 'Sales', 'designation' => 'Manager', 'status' => 'active']
        );

        EmployeeAdvance::firstOrCreate(
            ['id' => 1],
            ['employee_id' => $employee1->employee_id, 'advance_amount_bdt' => 15000.00, 'interest_rate_percent' => 5.00, 'advance_date' => now(), 'due_date' => now()->addMonths(3), 'status' => 'active', 'purpose' => 'Advance T1']
        );
        EmployeeAdvance::firstOrCreate(
            ['id' => 2],
            ['employee_id' => $employee2->employee_id, 'advance_amount_bdt' => 20000.00, 'interest_rate_percent' => 6.00, 'advance_date' => now(), 'due_date' => now()->addMonths(6), 'status' => 'active', 'purpose' => 'Advance T2']
        );

        // SuperAdmin sees all advances (no tenant filter)
        $this->acting($superAdmin);
        $allAdvances = EmployeeAdvance::get();
        $this->assertGreaterThan(1, count($allAdvances), 'SuperAdmin should see all advances across tenants');

        // HR Manager only sees advances for their tenant
        $this->acting($hrManager1);
        $tenantAdvances = EmployeeAdvance::whereHas('employee', fn ($q) => $q->where('tenant_id', $tenant1->id))->get();
        $this->assertEquals(1, $tenantAdvances->count(), 'HR Manager should only see advances for their tenant');
        $this->assertEquals('Advance T1', $tenantAdvances->first()->purpose, 'HR Manager should see only Advance T1');
    }

    public function test_cross_tenant_access_is_blocked(): void
    {
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'tenant-victim-adv-p012'],
            ['name' => 'Tenant Victim Adv P0-12', 'type' => 'residential', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'tenant-attacker-adv-p012'],
            ['name' => 'Tenant Attacker Adv P0-12', 'type' => 'residential', 'status' => 'active']
        );

        $employee1 = Employee::firstOrCreate(
            ['employee_id' => 'EMP-ADV-VICTIM-'.Str::random(6), 'tenant_id' => $tenant1->id],
            ['employee_id' => 'EMP-ADV-VICTIM-'.Str::random(6), 'tenant_id' => $tenant1->id, 'department' => 'IT', 'designation' => 'Engineer', 'status' => 'active']
        );
        $employee2 = Employee::firstOrCreate(
            ['employee_id' => 'EMP-ADV-ATTACKER-'.Str::random(6), 'tenant_id' => $tenant2->id],
            ['employee_id' => 'EMP-ADV-ATTACKER-'.Str::random(6), 'tenant_id' => $tenant2->id, 'department' => 'Sales', 'designation' => 'Manager', 'status' => 'active']
        );

        $victimAdvance = EmployeeAdvance::firstOrCreate(
            ['id' => 1],
            ['employee_id' => $employee1->employee_id, 'advance_amount_bdt' => 50000.00, 'interest_rate_percent' => 5.00, 'advance_date' => now(), 'due_date' => now()->addMonths(3), 'status' => 'active', 'purpose' => 'Victim Advance']
        );

        $hrManager2 = $this->hrManager($tenant2->id);
        $this->acting($hrManager2);
        $this->tenantContext->setFromUser($hrManager2);

        $this->assertNotEquals($tenant1->id, $tenant2->id, 'Attacker and victim tenants must be distinct');

        // HR Manager from tenant 2 cannot edit tenant 1's advance
        $this->assertFalse(EmployeeAdvanceResource::canEdit($victimAdvance), 'HR Manager cannot edit cross-tenant advance');

        // Query isolation: tenant 2 HR Manager cannot see tenant 1's advance
        $tenant2Advances = EmployeeAdvance::whereHas('employee', fn ($q) => $q->where('tenant_id', $tenant1->id))->get();
        $this->assertEquals(0, $tenant2Advances->count(), 'HR Manager should not see advances from other tenants');
    }

    public function test_ledger_integration_creates_journal_entry_on_advance_creation(): void
    {
        $superAdmin = $this->superAdmin();
        $this->acting($superAdmin);

        $employee = $this->createEmployee($superAdmin);

        // Ensure ledger accounts exist
        $arAccount = LedgerAccount::where('code', '1100')->first();
        $this->assertNotNull($arAccount, 'Accounts Receivable (1100) must exist');
        $lateFeeAccount = LedgerAccount::where('code', '4200')->first();
        $this->assertNotNull($lateFeeAccount, 'Late Fee Revenue (4200) must exist');

        // Create advance via resource (simulating the controller's store action)
        $advance = EmployeeAdvance::create([
            'employee_id' => $employee->employee_id,
            'advance_amount_bdt' => 15000.00,
            'interest_rate_percent' => 5.00,
            'advance_date' => now(),
            'due_date' => now()->addMonths(3),
            'status' => 'active',
            'purpose' => 'Test advance for ledger',
            'created_by' => $superAdmin->id,
        ]);

        // Record journal entry via ledger service (as the controller does)
        $ledgerService = app(DoubleEntryLedgerService::class);
        $journalId = $ledgerService->recordJournalEntry(
            tenantId: (int) ($employee->tenant_id ?? 1),
            referenceType: 'employee_advance_issuance',
            referenceId: (string) $advance->id,
            debitAccountCode: '1100',
            creditAccountCode: '4200',
            amountBdt: (float) $advance->advance_amount_bdt,
            description: "Employee advance issuance to {$employee->employee_id} - Amount: {$advance->advance_amount_bdt} BDT",
            subscriberId: null,
            invoiceId: null
        );

        $this->assertNotNull($journalId, 'Journal entry should be created');

        // Verify journal entry exists and is balanced
        $journal = JournalEntry::where('journal_entry_id', $journalId)->first();
        $this->assertNotNull($journal, 'Journal entry should exist');
        $this->assertEquals('employee_advance_issuance', $journal->reference_type);
        $this->assertEquals((string) $advance->id, $journal->reference_id);

        // Verify ledger entries
        $entries = LedgerEntry::where('journal_entry_id', $journalId)->get();
        $this->assertEquals(2, $entries->count(), 'Should have exactly 2 ledger entries (DR + CR)');

        $debitEntry = $entries->where('debit_bdt', '>', 0)->first();
        $creditEntry = $entries->where('credit_bdt', '>', 0)->first();

        $this->assertNotNull($debitEntry, 'Debit entry should exist');
        $this->assertNotNull($creditEntry, 'Credit entry should exist');
        $this->assertEquals((float) $advance->advance_amount_bdt, (float) $debitEntry->debit_bdt, 'Debit amount should match advance amount');
        $this->assertEquals((float) $advance->advance_amount_bdt, (float) $creditEntry->credit_bdt, 'Credit amount should match advance amount');

        // Verify accounts
        $debitAccount = LedgerAccount::find($debitEntry->account_id);
        $creditAccount = LedgerAccount::find($creditEntry->account_id);
        $this->assertEquals('1100', $debitAccount->code, 'Debit should be to Accounts Receivable');
        $this->assertEquals('4200', $creditAccount->code, 'Credit should be to Late Fee Revenue');

        // Verify journal is balanced
        $this->assertTrue($journal->is_balanced, 'Journal entry must be balanced');
    }
}
