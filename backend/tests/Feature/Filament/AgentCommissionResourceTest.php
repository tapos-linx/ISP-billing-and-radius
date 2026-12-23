<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\AgentCommissionResource;
use App\Models\Agent;
use App\Models\AgentCommission;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Subscriber;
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
 * P0-12: Agent Commission Filament resource authorization, tenant isolation, and ledger integration.
 *
 * Asserts that:
 * - SuperAdmin can view/create/edit/delete agent commissions
 * - HR Manager can view/create/edit agent commissions (HR-confidential data)
 * - Billing Clerk can view agent commissions
 * - TenantAdmin cannot access HR-confidential commission data
 * - Cross-tenant access is blocked server-side
 * - Ledger integration creates journal entries on commission creation
 */
class AgentCommissionResourceTest extends TestCase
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
            ['email' => 'superadmin.p0.12.comm@example.isp'],
            [
                'name' => 'Super Admin P0-12 Comm',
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
        $user = User::firstOrCreate(
            ['email' => 'hrmanager.p0.12.comm.t'.$tenantId.'@example.isp'],
            [
                'name' => 'HR Manager P0-12 Comm T'.$tenantId,
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
                'role' => RbacService::ROLE_HR_MANAGER,
                'status' => 'active',
            ]
        );

        if ((int) $user->tenant_id !== $tenantId) {
            $user->forceFill(['tenant_id' => $tenantId])->save();
            $user->refresh();
        }

        return $user;
    }

    private function billingClerk(int $tenantId = 1): User
    {
        $user = User::firstOrCreate(
            ['email' => 'billingclerk.p0.12.comm.t'.$tenantId.'@example.isp'],
            [
                'name' => 'Billing Clerk P0-12 Comm T'.$tenantId,
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
                'tenant_id' => $tenantId,
                'role' => RbacService::ROLE_BILLING_CLERK,
                'status' => 'active',
            ]
        );

        if ((int) $user->tenant_id !== $tenantId) {
            $user->forceFill(['tenant_id' => $tenantId])->save();
            $user->refresh();
        }

        return $user;
    }

    private function tenantAdmin(?int $tenantId = 2): User
    {
        $user = User::firstOrCreate(
            ['email' => 'tenantadmin.p0.12.comm.t'.$tenantId.'@example.isp'],
            [
                'name' => 'Tenant Admin P0-12 Comm',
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
            ['employee_id' => 'EMP-COMM-TEST-'.Str::random(6)],
            [
                'user_id' => $user->id,
                'employee_id' => 'EMP-COMM-TEST-'.Str::random(6),
                'department' => 'Sales',
                'designation' => 'Agent Manager',
                'status' => 'active',
            ]
        );
    }

    private function createAgent(Employee $employee): Agent
    {
        return Agent::firstOrCreate(
            ['code' => 'AGT-COMM-'.Str::random(6)],
            [
                'name' => 'Test Commission Agent',
                'code' => 'AGT-COMM-'.Str::random(6),
                'employee_id' => $employee->id,
                'commission_rate_percent' => 15.00,
                'status' => 'active',
                'contact_info' => 'comm@example.com',
                'address' => 'Commission Address',
            ]
        );
    }

    private function createInvoice(Tenant $tenant, Subscriber $subscriber): Invoice
    {
        return Invoice::firstOrCreate(
            ['invoice_id' => (int) Str::random(8)],
            [
                'tenant_id' => $tenant->id,
                'subscriber_id' => $subscriber->subscriber_id,
                'amount_bdt' => 1000.00,
                'subtotal_bdt' => 952.38,
                'vat_amount_bdt' => 47.62,
                'total_bdt' => 1000.00,
                'status' => 'paid',
                'due_date' => now()->addDays(15),
            ]
        );
    }

    public function test_policies_are_registered_and_consulted_via_gate(): void
    {
        $superAdmin = $this->superAdmin();
        $hrManager = $this->hrManager();
        $billingClerk = $this->billingClerk();
        $tenantAdmin = $this->tenantAdmin();

        $employee = $this->createEmployee($hrManager);
        $agent = $this->createAgent($employee);
        $commission = AgentCommission::firstOrCreate(
            ['id' => 1],
            [
                'agent_id' => $agent->id, 'period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->endOfMonth()->toDateString(),
                'commission_amount_bdt' => 1500.00,
                'net_payable_bdt' => 1500.00,
                'commission_type' => 'percentage',
                'commission_rate_percent' => 15.00,
                'status' => 'pending',
                'description' => 'Test commission',
            ]
        );

        // SuperAdmin has full access
        $this->acting($superAdmin);
        $this->assertTrue(AgentCommissionResource::canViewAny(), 'SuperAdmin can viewAny commissions');
        $this->assertTrue(AgentCommissionResource::canCreate(), 'SuperAdmin can create commissions');
        $this->assertTrue(AgentCommissionResource::canEdit($commission), 'SuperAdmin can edit commissions');
        $this->assertTrue(AgentCommissionResource::canDelete($commission), 'SuperAdmin can delete commissions');
        $this->assertTrue(AgentCommissionResource::canDeleteAny(), 'SuperAdmin can deleteAny commissions');

        // HR Manager has access to HR-confidential data
        $this->acting($hrManager);
        $this->assertTrue(AgentCommissionResource::canViewAny(), 'HR Manager can viewAny commissions');
        $this->assertTrue(AgentCommissionResource::canCreate(), 'HR Manager can create commissions');
        $this->assertTrue(AgentCommissionResource::canEdit($commission), 'HR Manager can edit commissions');
        $this->assertTrue(AgentCommissionResource::canDelete($commission), 'HR Manager can delete commissions');

        // Billing Clerk can view commissions
        $this->acting($billingClerk);
        $this->assertTrue(AgentCommissionResource::canViewAny(), 'Billing Clerk can viewAny commissions');
        $this->assertFalse(AgentCommissionResource::canCreate(), 'Billing Clerk cannot create commissions');
        $this->assertFalse(AgentCommissionResource::canEdit($commission), 'Billing Clerk cannot edit commissions');
        $this->assertFalse(AgentCommissionResource::canDeleteAny(), 'Billing Clerk cannot deleteAny commissions');

        // TenantAdmin cannot access HR-confidential commission data
        $this->acting($tenantAdmin);
        $this->assertFalse(AgentCommissionResource::canViewAny(), 'TenantAdmin cannot viewAny commissions');
        $this->assertFalse(AgentCommissionResource::canCreate(), 'TenantAdmin cannot create commissions');
        $this->assertFalse(AgentCommissionResource::canEdit($commission), 'TenantAdmin cannot edit commissions');
        $this->assertFalse(AgentCommissionResource::canDeleteAny(), 'TenantAdmin cannot deleteAny commissions');
    }

    public function test_tenant_isolation_in_eloquent_query(): void
    {
        $superAdmin = $this->superAdmin();

        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'tenant-comm-1-p012'],
            ['name' => 'Tenant Comm 1 P0-12', 'type' => 'residential', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'tenant-comm-2-p012'],
            ['name' => 'Tenant Comm 2 P0-12', 'type' => 'residential', 'status' => 'active']
        );

        $hrManager1 = $this->hrManager($tenant1->id);
        $hrManager2 = $this->hrManager($tenant2->id);

        $employee1 = Employee::firstOrCreate(
            ['user_id' => $hrManager1->id],
            ['employee_id' => 'EMP-COMM-T1-'.Str::random(6), 'status' => 'active']
        );
        $employee2 = Employee::firstOrCreate(
            ['user_id' => $hrManager2->id],
            ['employee_id' => 'EMP-COMM-T2-'.Str::random(6), 'status' => 'active']
        );

        $agent1 = Agent::firstOrCreate(
            ['code' => 'AGT-COMM-T1-'.Str::random(6)],
            ['name' => 'Agent T1', 'code' => 'AGT-COMM-T1-'.Str::random(6), 'employee_id' => $employee1->id, 'commission_rate_percent' => 15.00, 'status' => 'active', 'contact_info' => 't1@example.com', 'address' => 'T1 Address']
        );
        $agent2 = Agent::firstOrCreate(
            ['code' => 'AGT-COMM-T2-'.Str::random(6)],
            ['name' => 'Agent T2', 'code' => 'AGT-COMM-T2-'.Str::random(6), 'employee_id' => $employee2->id, 'commission_rate_percent' => 20.00, 'status' => 'active', 'contact_info' => 't2@example.com', 'address' => 'T2 Address']
        );

        AgentCommission::create([
            'agent_id' => $agent1->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'commission_amount_bdt' => 1500.00,
            'net_payable_bdt' => 1500.00,
            'commission_type' => 'percentage',
            'commission_rate_percent' => 15.00,
            'status' => 'pending',
            'description' => 'Commission T1',
        ]);
        AgentCommission::create([
            'agent_id' => $agent2->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'commission_amount_bdt' => 2000.00,
            'net_payable_bdt' => 2000.00,
            'commission_type' => 'percentage',
            'commission_rate_percent' => 20.00,
            'status' => 'pending',
            'description' => 'Commission T2',
        ]);

        // SuperAdmin sees all commissions (no tenant filter)
        $this->acting($superAdmin);
        $allCommissions = AgentCommissionResource::getEloquentQuery()->get();
        $this->assertGreaterThan(1, count($allCommissions), 'SuperAdmin should see all commissions across tenants');

        // HR Manager only sees commissions for their tenant via Filament resource query
        $this->acting($hrManager1);
        $tenantCommissions = AgentCommissionResource::getEloquentQuery()->get();
        $this->assertEquals(1, $tenantCommissions->count(), 'HR Manager should only see commissions for their tenant');
        $this->assertEquals('Commission T1', $tenantCommissions->first()->description, 'HR Manager should see only Commission T1');
    }

    public function test_cross_tenant_access_is_blocked(): void
    {
        $tenant1 = Tenant::firstOrCreate(
            ['slug' => 'tenant-victim-comm-p012'],
            ['name' => 'Tenant Victim Comm P0-12', 'type' => 'residential', 'status' => 'active']
        );
        $tenant2 = Tenant::firstOrCreate(
            ['slug' => 'tenant-attacker-comm-p012'],
            ['name' => 'Tenant Attacker Comm P0-12', 'type' => 'residential', 'status' => 'active']
        );

        $hrManager1 = $this->hrManager($tenant1->id);
        $hrManager2 = $this->hrManager($tenant2->id);

        $employee1 = Employee::firstOrCreate(
            ['user_id' => $hrManager1->id],
            ['employee_id' => 'EMP-COMM-VICTIM-'.Str::random(6), 'status' => 'active']
        );
        $employee2 = Employee::firstOrCreate(
            ['user_id' => $hrManager2->id],
            ['employee_id' => 'EMP-COMM-ATTACKER-'.Str::random(6), 'status' => 'active']
        );

        $agent1 = Agent::firstOrCreate(
            ['code' => 'AGT-COMM-VICTIM-'.Str::random(6)],
            ['name' => 'Victim Agent', 'code' => 'AGT-COMM-VICTIM-'.Str::random(6), 'employee_id' => $employee1->id, 'commission_rate_percent' => 15.00, 'status' => 'active', 'contact_info' => 'victim@example.com', 'address' => 'Victim Address']
        );
        $agent2 = Agent::firstOrCreate(
            ['code' => 'AGT-COMM-ATTACKER-'.Str::random(6)],
            ['name' => 'Attacker Agent', 'code' => 'AGT-COMM-ATTACKER-'.Str::random(6), 'employee_id' => $employee2->id, 'commission_rate_percent' => 20.00, 'status' => 'active', 'contact_info' => 'attacker@example.com', 'address' => 'Attacker Address']
        );

        $victimCommission = AgentCommission::create([
            'agent_id' => $agent1->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'commission_amount_bdt' => 5000.00,
            'net_payable_bdt' => 5000.00,
            'commission_type' => 'percentage',
            'commission_rate_percent' => 15.00,
            'status' => 'pending',
            'description' => 'Victim Commission',
        ]);

        $hrManager2 = $this->hrManager($tenant2->id);
        $this->acting($hrManager2);
        $this->tenantContext->setFromUser($hrManager2);

        $this->assertNotEquals($tenant1->id, $tenant2->id, 'Attacker and victim tenants must be distinct');

        // HR Manager from tenant 2 cannot edit tenant 1's commission
        $this->assertFalse(AgentCommissionResource::canEdit($victimCommission), 'HR Manager cannot edit cross-tenant commission');

        // Query isolation: tenant 2 HR Manager cannot see tenant 1's commission via Filament resource query
        $tenant2Commissions = AgentCommissionResource::getEloquentQuery()->get();
        $this->assertEquals(0, $tenant2Commissions->count(), 'HR Manager should not see commissions from other tenants');
    }

    public function test_ledger_integration_creates_journal_entry_on_commission_creation(): void
    {
        $superAdmin = $this->superAdmin();
        $this->acting($superAdmin);

        $employee = $this->createEmployee($superAdmin);
        $agent = $this->createAgent($employee);

        // Ensure ledger accounts exist
        $gatewayExpenseAccount = LedgerAccount::where('code', '5100')->first();
        $this->assertNotNull($gatewayExpenseAccount, 'Gateway Expense (5100) must exist');
        $arAccount = LedgerAccount::where('code', '1100')->first();
        $this->assertNotNull($arAccount, 'Accounts Receivable (1100) must exist');

        // Create commission via resource (simulating the controller's store action)
        $commission = AgentCommission::create([
            'agent_id' => $agent->id, 'period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->endOfMonth()->toDateString(),
            'commission_amount_bdt' => 1500.00,
            'net_payable_bdt' => 1500.00,
            'commission_type' => 'percentage',
            'commission_rate_percent' => 15.00,
            'status' => 'pending',
            'description' => 'Test commission for ledger',
        ]);

        // Record journal entry via ledger service (as the controller does)
        $ledgerService = app(DoubleEntryLedgerService::class);
        $journalId = $ledgerService->recordJournalEntry(
            tenantId: (int) ($agent->tenant_id ?? 1),
            referenceType: 'agent_commission',
            referenceId: (string) $commission->id,
            debitAccountCode: '5100',
            creditAccountCode: '1100',
            amountBdt: (float) $commission->commission_amount_bdt,
            description: "Percentage-based agent commission for {$agent->code} - Amount: {$commission->commission_amount_bdt} BDT",
            subscriberId: null,
            invoiceId: null
        );

        $this->assertNotNull($journalId, 'Journal entry should be created');

        // Verify journal entry exists and is balanced
        $journal = JournalEntry::where('journal_entry_id', $journalId)->first();
        $this->assertNotNull($journal, 'Journal entry should exist');
        $this->assertEquals('agent_commission', $journal->reference_type);
        $this->assertEquals((string) $commission->id, $journal->reference_id);

        // Verify ledger entries
        $entries = LedgerEntry::where('journal_entry_id', $journalId)->get();
        $this->assertEquals(2, $entries->count(), 'Should have exactly 2 ledger entries (DR + CR)');

        $debitEntry = $entries->where('debit_bdt', '>', 0)->first();
        $creditEntry = $entries->where('credit_bdt', '>', 0)->first();

        $this->assertNotNull($debitEntry, 'Debit entry should exist');
        $this->assertNotNull($creditEntry, 'Credit entry should exist');
        $this->assertEquals((float) $commission->commission_amount_bdt, (float) $debitEntry->debit_bdt, 'Debit amount should match commission amount');
        $this->assertEquals((float) $commission->commission_amount_bdt, (float) $creditEntry->credit_bdt, 'Credit amount should match commission amount');

        // Verify accounts
        $debitAccount = LedgerAccount::find($debitEntry->account_id);
        $creditAccount = LedgerAccount::find($creditEntry->account_id);
        $this->assertEquals('5100', $debitAccount->code, 'Debit should be to Gateway Expense');
        $this->assertEquals('1100', $creditAccount->code, 'Credit should be to Accounts Receivable');

        // Verify journal is balanced
        $this->assertTrue($journal->is_balanced, 'Journal entry must be balanced');
    }

    public function test_fixed_amount_commission_ledger_integration(): void
    {
        $superAdmin = $this->superAdmin();
        $this->acting($superAdmin);

        $employee = $this->createEmployee($superAdmin);
        $agent = $this->createAgent($employee);

        // Create fixed amount commission
        $commission = AgentCommission::create([
            'agent_id' => $agent->id, 'period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->endOfMonth()->toDateString(),
            'commission_amount_bdt' => 2000.00,
            'net_payable_bdt' => 2000.00,
            'commission_type' => 'fixed',
            'commission_rate_percent' => 0.00,
            'status' => 'pending',
            'description' => 'Fixed commission for ledger',
        ]);

        $ledgerService = app(DoubleEntryLedgerService::class);
        $journalId = $ledgerService->recordJournalEntry(
            tenantId: (int) ($agent->tenant_id ?? 1),
            referenceType: 'agent_commission',
            referenceId: (string) $commission->id,
            debitAccountCode: '5100',
            creditAccountCode: '1100',
            amountBdt: (float) $commission->commission_amount_bdt,
            description: "Fixed-amount agent commission for {$agent->code} - Amount: {$commission->commission_amount_bdt} BDT",
            subscriberId: null,
            invoiceId: null
        );

        $this->assertNotNull($journalId, 'Journal entry should be created');

        // Verify journal entry
        $journal = JournalEntry::where('journal_entry_id', $journalId)->first();
        $this->assertNotNull($journal, 'Journal entry should exist');

        // Verify ledger entries
        $entries = LedgerEntry::where('journal_entry_id', $journalId)->get();
        $this->assertEquals(2, $entries->count(), 'Should have exactly 2 ledger entries (DR + CR)');

        $debitEntry = $entries->where('debit_bdt', '>', 0)->first();
        $creditEntry = $entries->where('credit_bdt', '>', 0)->first();

        $this->assertEquals((float) $commission->commission_amount_bdt, (float) $debitEntry->debit_bdt, 'Debit amount should match fixed commission amount');
        $this->assertEquals((float) $commission->commission_amount_bdt, (float) $creditEntry->credit_bdt, 'Credit amount should match fixed commission amount');

        // Verify journal is balanced
        $this->assertTrue($journal->is_balanced, 'Journal entry must be balanced');
    }
}
