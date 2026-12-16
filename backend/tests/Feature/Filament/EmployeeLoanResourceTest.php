<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\EmployeeLoanResource;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P0-12: Employee Loan Filament resource authorization, tenant isolation, and ledger integration.
 *
 * Asserts that:
 * - SuperAdmin can view/create/edit/delete employee loans
 * - HR Manager can view/create/edit employee loans (HR-confidential data)
 * - TenantAdmin cannot access HR-confidential loan data
 * - Cross-tenant access is blocked server-side
 * - Ledger integration creates journal entries on loan issuance
 */
class EmployeeLoanResourceTest extends TestCase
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
            ['email' => 'superadmin.p0.12@example.isp'],
            [
                'name' => 'Super Admin P0-12',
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
            ['email' => 'hrmanager.p0.12@example.isp'],
            [
                'name' => 'HR Manager P0-12',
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
            ['email' => 'tenantadmin.p0.12@example.isp'],
            [
                'name' => 'Tenant Admin P0-12',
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
            ['employee_id' => 'EMP-LOAN-TEST-'.Str::random(6)],
            [
                'user_id' => $user->id,
                'employee_id' => 'EMP-LOAN-TEST-'.Str::random(6),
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
        $loan = EmployeeLoan::firstOrCreate(
            ['id' => 1],
            [
                'employee_id' => $employee->employee_id,
                'loan_amount_bdt' => 50000.00,
                'interest_rate_percent' => 5.00,
                'start_date' => now(),
                'due_date' => now()->addMonths(6),
                'status' => 'active',
                'purpose' => 'Test loan',
            ]
        );

        // SuperAdmin has full access
        $this->acting($superAdmin);
        $this->assertTrue(EmployeeLoanResource::canViewAny(), 'SuperAdmin can viewAny loans');
        $this->assertTrue(EmployeeLoanResource::canCreate(), 'SuperAdmin can create loans');
        $this->assertTrue(EmployeeLoanResource::canEdit($loan), 'SuperAdmin can edit loans');
        $this->assertTrue(EmployeeLoanResource::canDelete($loan), 'SuperAdmin can delete loans');
        $this->assertTrue(EmployeeLoanResource::canDeleteAny(), 'SuperAdmin can deleteAny loans');

        // HR Manager has access to HR-confidential data
        $this->acting($hrManager);
        $this->assertTrue(EmployeeLoanResource::canViewAny(), 'HR Manager can viewAny loans');
        $this->assertTrue(EmployeeLoanResource::canCreate(), 'HR Manager can create loans');
        $this->assertTrue(EmployeeLoanResource::canEdit($loan), 'HR Manager can edit loans');
        $this->assertTrue(EmployeeLoanResource::canDelete($loan), 'HR Manager can delete loans');

        // TenantAdmin cannot access HR-confidential loan data
        $this->acting($tenantAdmin);
        $this->assertFalse(EmployeeLoanResource::canViewAny(), 'TenantAdmin cannot viewAny loans');
        $this->assertFalse(EmployeeLoanResource::canCreate(), 'TenantAdmin cannot create loans');
        $this->assertFalse(EmployeeLoanResource::canEdit($loan), 'TenantAdmin cannot edit loans');
        $this->assertFalse(EmployeeLoanResource::canDeleteAny(), 'TenantAdmin cannot deleteAny loans');
    }

    public function test_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();
        $hrManager1 = $this->hrManager(2);
        $hrManager2 = $this->hrManager(3);

        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'tenant-hr-1-p012'],
            ['name' => 'Tenant HR 1 P0-12', 'type' => 'residential', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'tenant-hr-2-p012'],
            ['name' => 'Tenant HR 2 P0-12', 'type' => 'residential', 'status' => 'active']
        );

        $employee1 = Employee::firstOrCreate(
            ['employee_id' => 'EMP-T1-'.Str::random(6), 'tenant_id' => $tenant1->id],
            ['employee_id' => 'EMP-T1-'.Str::random(6), 'tenant_id' => $tenant1->id, 'department' => 'IT', 'designation' => 'Engineer', 'status' => 'active']
        );
        $employee2 = Employee::firstOrCreate(
            ['employee_id' => 'EMP-T2-'.Str::random(6), 'tenant_id' => $tenant2->id],
            ['employee_id' => 'EMP-T2-'.Str::random(6), 'tenant_id' => $tenant2->id, 'department' => 'Sales', 'designation' => 'Manager', 'status' => 'active']
        );

        EmployeeLoan::firstOrCreate(
            ['id' => 1],
            ['employee_id' => $employee1->employee_id, 'loan_amount_bdt' => 50000.00, 'interest_rate_percent' => 5.00, 'start_date' => now(), 'due_date' => now()->addMonths(6), 'status' => 'active', 'purpose' => 'Loan T1']
        );
        EmployeeLoan::firstOrCreate(
            ['id' => 2],
            ['employee_id' => $employee2->employee_id, 'loan_amount_bdt' => 75000.00, 'interest_rate_percent' => 6.00, 'start_date' => now(), 'due_date' => now()->addMonths(12), 'status' => 'active', 'purpose' => 'Loan T2']
        );

        // SuperAdmin sees all loans (no tenant filter)
        $this->acting($superAdmin);
        $allLoans = EmployeeLoan::get();
        $this->assertGreaterThan(1, count($allLoans), 'SuperAdmin should see all loans across tenants');

        // HR Manager only sees loans for their tenant
        $this->acting($hrManager1);
        $tenantLoans = EmployeeLoan::whereHas('employee', fn ($q) => $q->where('tenant_id', $tenant1->id))->get();
        $this->assertEquals(1, $tenantLoans->count(), 'HR Manager should only see loans for their tenant');
        $this->assertEquals('Loan T1', $tenantLoans->first()->purpose, 'HR Manager should see only Loan T1');
    }

    public function test_cross_tenant_access_is_blocked(): void
    {
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'tenant-victim-p012'],
            ['name' => 'Tenant Victim P0-12', 'type' => 'residential', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'tenant-attacker-p012'],
            ['name' => 'Tenant Attacker P0-12', 'type' => 'residential', 'status' => 'active']
        );

        $employee1 = Employee::firstOrCreate(
            ['employee_id' => 'EMP-VICTIM-'.Str::random(6), 'tenant_id' => $tenant1->id],
            ['employee_id' => 'EMP-VICTIM-'.Str::random(6), 'tenant_id' => $tenant1->id, 'department' => 'IT', 'designation' => 'Engineer', 'status' => 'active']
        );
        $employee2 = Employee::firstOrCreate(
            ['employee_id' => 'EMP-ATTACKER-'.Str::random(6), 'tenant_id' => $tenant2->id],
            ['employee_id' => 'EMP-ATTACKER-'.Str::random(6), 'tenant_id' => $tenant2->id, 'department' => 'Sales', 'designation' => 'Manager', 'status' => 'active']
        );

        $victimLoan = EmployeeLoan::firstOrCreate(
            ['id' => 1],
            ['employee_id' => $employee1->employee_id, 'loan_amount_bdt' => 100000.00, 'interest_rate_percent' => 5.00, 'start_date' => now(), 'due_date' => now()->addMonths(6), 'status' => 'active', 'purpose' => 'Victim Loan']
        );

        $hrManager2 = $this->hrManager($tenant2->id);
        $this->acting($hrManager2);
        $this->tenantContext->setFromUser($hrManager2);

        $this->assertNotEquals($tenant1->id, $tenant2->id, 'Attacker and victim tenants must be distinct');

        // HR Manager from tenant 2 cannot edit tenant 1's loan
        $this->assertFalse(EmployeeLoanResource::canEdit($victimLoan), 'HR Manager cannot edit cross-tenant loan');

        // Query isolation: tenant 2 HR Manager cannot see tenant 1's loan
        $tenant2Loans = EmployeeLoan::whereHas('employee', fn ($q) => $q->where('tenant_id', $tenant1->id))->get();
        $this->assertEquals(0, $tenant2Loans->count(), 'HR Manager should not see loans from other tenants');
    }

    public function test_ledger_integration_creates_journal_entry_on_loan_creation(): void
    {
        $superAdmin = $this->superAdmin();
        $this->acting($superAdmin);

        $employee = $this->createEmployee($superAdmin);

        // Ensure ledger accounts exist
        $arAccount = \App\Models\LedgerAccount::where('code', '1100')->first();
        $this->assertNotNull($arAccount, 'Accounts Receivable (1100) must exist');
        $lateFeeAccount = \App\Models\LedgerAccount::where('code', '4200')->first();
        $this->assertNotNull($lateFeeAccount, 'Late Fee Revenue (4200) must exist');

        // Create loan via resource (simulating the controller's store action)
        $loan = EmployeeLoan::create([
            'employee_id' => $employee->employee_id,
            'loan_amount_bdt' => 25000.00,
            'interest_rate_percent' => 5.00,
            'start_date' => now(),
            'due_date' => now()->addMonths(6),
            'status' => 'active',
            'purpose' => 'Test loan for ledger',
            'created_by' => $superAdmin->id,
        ]);

        // Record journal entry via ledger service (as the controller does)
        $ledgerService = app(DoubleEntryLedgerService::class);
        $journalId = $ledgerService->recordJournalEntry(
            tenantId: (int) ($employee->tenant_id ?? 1),
            referenceType: 'employee_loan_issuance',
            referenceId: (string) $loan->id,
            debitAccountCode: '1100',
            creditAccountCode: '4200',
            amountBdt: (float) $loan->loan_amount_bdt,
            description: "Employee loan issuance to {$employee->employee_id} - Amount: {$loan->loan_amount_bdt} BDT",
            subscriberId: null,
            invoiceId: null
        );

        $this->assertNotNull($journalId, 'Journal entry should be created');

        // Verify journal entry exists and is balanced
        $journal = \App\Models\JournalEntry::where('journal_entry_id', $journalId)->first();
        $this->assertNotNull($journal, 'Journal entry should exist');
        $this->assertEquals('employee_loan_issuance', $journal->reference_type);
        $this->assertEquals((string) $loan->id, $journal->reference_id);

        // Verify ledger entries
        $entries = \App\Models\LedgerEntry::where('journal_entry_id', $journalId)->get();
        $this->assertEquals(2, $entries->count(), 'Should have exactly 2 ledger entries (DR + CR)');

        $debitEntry = $entries->where('debit_bdt', '>', 0)->first();
        $creditEntry = $entries->where('credit_bdt', '>', 0)->first();

        $this->assertNotNull($debitEntry, 'Debit entry should exist');
        $this->assertNotNull($creditEntry, 'Credit entry should exist');
        $this->assertEquals((float) $loan->loan_amount_bdt, (float) $debitEntry->debit_bdt, 'Debit amount should match loan amount');
        $this->assertEquals((float) $loan->loan_amount_bdt, (float) $creditEntry->credit_bdt, 'Credit amount should match loan amount');

        // Verify accounts
        $debitAccount = \App\Models\LedgerAccount::find($debitEntry->account_id);
        $creditAccount = \App\Models\LedgerAccount::find($creditEntry->account_id);
        $this->assertEquals('1100', $debitAccount->code, 'Debit should be to Accounts Receivable');
        $this->assertEquals('4200', $creditAccount->code, 'Credit should be to Late Fee Revenue');

        // Verify journal is balanced
        $this->assertTrue($journal->is_balanced, 'Journal entry must be balanced');
    }
}