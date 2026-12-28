<?php

declare(strict_types=1);

namespace Tests\Feature\Payroll;

use App\Models\CashCollection;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\PayrollRun;
use App\Models\StaffAdvance;
use App\Models\StaffCommissionRule;
use App\Models\StaffSalaryStructure;
use App\Models\User;
use App\Policies\PayrollRunPolicy;
use App\Services\Payroll\MonthlyPayrollService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class MonthlyPayrollRunTest extends TestCase
{
    private const TABLES = [
        'payroll_runs',
        'payroll_run_items',
    ];

    private const RLS_ROLE = 'isp_payroll_runs_rls_verify_role';

    /** @var list<int> */
    private array $cleanupTenantIds = [];

    /** @var list<string> */
    private array $createdCollectionIds = [];

    private function runMigrations(): void
    {
        (require database_path('migrations/2026_12_26_000004_create_staff_payroll_foundation_tables.php'))->up();
        (require database_path('migrations/2026_12_26_000005_create_payroll_runs_tables.php'))->up();
        (require database_path('migrations/2026_12_26_000007_scope_ledger_accounts_code_unique_by_tenant.php'))->up();
    }

    protected function tearDown(): void
    {
        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(true);
        $tenantContext->setTenantId(null);

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SELECT set_config('app.is_super_admin', 'true', false)");
        }

        if ($this->createdCollectionIds !== []) {
            DB::table('cash_collections')->whereIn('collection_id', $this->createdCollectionIds)->delete();
            $this->createdCollectionIds = [];
        }

        if ($this->cleanupTenantIds !== []) {
            DB::table('payroll_run_items')->whereIn('tenant_id', $this->cleanupTenantIds)->delete();
            DB::table('payroll_runs')->whereIn('tenant_id', $this->cleanupTenantIds)->delete();
            DB::table('staff_advances')->whereIn('tenant_id', $this->cleanupTenantIds)->delete();
            DB::table('staff_commission_rules')->whereIn('tenant_id', $this->cleanupTenantIds)->delete();
            DB::table('staff_salary_structures')->whereIn('tenant_id', $this->cleanupTenantIds)->delete();
            $this->cleanupTenantIds = [];
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SELECT set_config('app.is_super_admin', 'false', false)");
        }

        $tenantContext->setSuperAdmin(false);

        parent::tearDown();
    }

    public function test_payroll_runs_schema_unique_period_indexes_and_rls(): void
    {
        $this->runMigrations();

        $this->assertTrue(Schema::hasColumns('payroll_runs', [
            'id',
            'run_id',
            'tenant_id',
            'period_year',
            'period_month',
            'status',
            'total_base_salary_bdt',
            'total_allowances_bdt',
            'total_commission_bdt',
            'total_fixed_deduction_bdt',
            'total_advance_deduction_bdt',
            'total_net_pay_bdt',
            'staff_count',
            'journal_entry_id',
            'generated_by',
            'posted_at',
        ]));

        $this->assertTrue(Schema::hasColumns('payroll_run_items', [
            'id',
            'tenant_id',
            'payroll_run_id',
            'user_id',
            'salary_structure_id',
            'base_salary_bdt',
            'allowances_bdt',
            'collection_commission_bdt',
            'new_connection_commission_bdt',
            'fixed_deduction_bdt',
            'advance_deduction_bdt',
            'gross_pay_bdt',
            'net_pay_bdt',
            'metadata',
        ]));

        $runIndexes = collect(Schema::getIndexes('payroll_runs'));
        $this->assertNotNull($runIndexes->first(
            fn (array $idx): bool => ($idx['unique'] ?? false) === true
                && ($idx['columns'] ?? []) === ['tenant_id', 'period_year', 'period_month']
        ));

        $itemIndexes = collect(Schema::getIndexes('payroll_run_items'));
        $this->assertNotNull($itemIndexes->first(
            fn (array $idx): bool => ($idx['unique'] ?? false) === true
                && ($idx['columns'] ?? []) === ['tenant_id', 'payroll_run_id', 'user_id']
        ));

        if (DB::connection()->getDriverName() === 'pgsql') {
            foreach (self::TABLES as $table) {
                $floatColumns = DB::select(
                    "SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? AND data_type IN ('real', 'double precision')",
                    [$table]
                );
                $this->assertSame([], $floatColumns, "Table {$table} must not use floating-point columns");

                $rlsState = DB::selectOne(
                    'SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ? AND relnamespace = (SELECT oid FROM pg_namespace WHERE nspname = ?)',
                    [$table, 'public']
                );
                $this->assertNotNull($rlsState);
                $this->assertTrue((bool) $rlsState->relrowsecurity);
                $this->assertTrue((bool) $rlsState->relforcerowsecurity);

                $policy = DB::selectOne(
                    'SELECT cmd, qual, with_check FROM pg_policies WHERE schemaname = ? AND tablename = ? AND policyname = ?',
                    ['public', $table, 'tenant_rls']
                );
                $this->assertNotNull($policy);
                $this->assertSame('ALL', $policy->cmd);
                $this->assertStringContainsString('app.current_tenant_id', (string) $policy->qual);
                $this->assertStringContainsString('app.current_tenant_id', (string) $policy->with_check);
            }
        }
    }

    public function test_generate_monthly_payroll_run_calculates_exact_decimals_and_posts_balanced_ledger(): void
    {
        $this->runMigrations();

        $tenantId = random_int(910000, 919999);
        $this->cleanupTenantIds[] = $tenantId;
        $collectorId = 701;
        $actor = $this->makeUser(700, $tenantId, RbacService::ROLE_HR_MANAGER);

        // Seed salary structure: base 20000.00 + allowances 4500.50 - fixed deduction 250.25
        StaffSalaryStructure::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'user_id' => $collectorId,
            'base_salary_bdt' => '20000.00',
            'house_rent_bdt' => '3000.00',
            'medical_allowance_bdt' => '1000.25',
            'conveyance_allowance_bdt' => '500.25',
            'other_allowance_bdt' => '0.00',
            'fixed_deduction_bdt' => '250.25',
            'effective_from' => '2026-12-01',
            'is_active' => true,
        ]);

        // Seed collection commission rule: 2.5000%
        StaffCommissionRule::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'user_id' => $collectorId,
            'rule_type' => StaffCommissionRule::RULE_TYPE_COLLECTION,
            'calculation_type' => StaffCommissionRule::CALC_TYPE_PERCENTAGE,
            'rate_percent' => '2.5000',
            'effective_from' => '2026-12-01',
            'is_active' => true,
        ]);

        // Seed tenant-wide new connection rule: fixed 150.00 BDT per connection
        StaffCommissionRule::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'user_id' => null,
            'rule_type' => StaffCommissionRule::RULE_TYPE_NEW_CONNECTION,
            'calculation_type' => StaffCommissionRule::CALC_TYPE_FIXED,
            'fixed_amount_bdt' => '150.00',
            'effective_from' => '2026-12-01',
            'is_active' => true,
        ]);

        // Seed verified + deposited collections totaling 10000.00 BDT (2.5% = 250.00 BDT)
        // Plus 1 pending collection (5000.00 BDT) that MUST be ignored!
        DB::statement("SELECT set_config('app.is_super_admin', 'true', false)");
        $c1 = (string) Str::uuid();
        $c2 = (string) Str::uuid();
        $cPending = (string) Str::uuid();
        $this->createdCollectionIds = [$c1, $c2, $cPending];

        DB::table('cash_collections')->insert([
            [
                'collection_id' => $c1,
                'tenant_id' => $tenantId,
                'collector_id' => $collectorId,
                'subscriber_id' => (string) Str::uuid(),
                'receipt_number' => 'PRL-VER-'.strtoupper(Str::random(6)),
                'amount_bdt' => '6000.00',
                'status' => CashCollection::STATUS_VERIFIED,
                'collected_at' => '2026-12-10 10:00:00',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'collection_id' => $c2,
                'tenant_id' => $tenantId,
                'collector_id' => $collectorId,
                'subscriber_id' => (string) Str::uuid(),
                'receipt_number' => 'PRL-DEP-'.strtoupper(Str::random(6)),
                'amount_bdt' => '4000.00',
                'status' => CashCollection::STATUS_DEPOSITED,
                'collected_at' => '2026-12-15 12:00:00',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'collection_id' => $cPending,
                'tenant_id' => $tenantId,
                'collector_id' => $collectorId,
                'subscriber_id' => (string) Str::uuid(),
                'receipt_number' => 'PRL-PND-'.strtoupper(Str::random(6)),
                'amount_bdt' => '5000.00',
                'status' => CashCollection::STATUS_PENDING,
                'collected_at' => '2026-12-20 12:00:00',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::statement("SELECT set_config('app.is_super_admin', 'false', false)");
        PostgresTenantGuc::set($tenantId);

        // Seed 1 disbursed advance (3000.00, 500.00 already repaid => 2500.00 deducted)
        $advance = new StaffAdvance([
            'tenant_id' => $tenantId,
            'user_id' => $collectorId,
            'amount_bdt' => '3000.00',
            'advance_date' => '2026-12-05',
            'recovery_month' => '2026-12-01',
        ]);
        $advance->status = StaffAdvance::STATUS_DISBURSED;
        $advance->repaid_amount_bdt = '500.00';
        $advance->save();

        // Seed 1 pending advance that MUST be ignored
        $pendingAdvance = StaffAdvance::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'user_id' => $collectorId,
            'amount_bdt' => '1000.00',
            'advance_date' => '2026-12-12',
            'recovery_month' => '2026-12-01',
        ]);

        // Expected calculation:
        // base       = 20000.00
        // allowances =  4500.50
        // col comm   =   250.00 (2.5% of 10000.00)
        // new conn   =   450.00 (3 * 150.00)
        // gross      = 25200.50
        // fixed ded  =   250.25
        // adv ded    =  2500.00
        // net pay    = 22450.25
        $service = app(MonthlyPayrollService::class);
        $run = $service->generate($actor, $tenantId, 2026, 12, [
            'new_connections_by_user' => [$collectorId => 3],
            'notes' => 'December 2026 payroll run',
        ]);

        $this->assertSame(PayrollRun::STATUS_POSTED, $run->status);
        $this->assertSame(1, $run->staff_count);
        $this->assertSame('20000.00', $run->total_base_salary_bdt);
        $this->assertSame('4500.50', $run->total_allowances_bdt);
        $this->assertSame('700.00', $run->total_commission_bdt);
        $this->assertSame('250.25', $run->total_fixed_deduction_bdt);
        $this->assertSame('2500.00', $run->total_advance_deduction_bdt);
        $this->assertSame('22450.25', $run->total_net_pay_bdt);
        $this->assertNotNull($run->journal_entry_id);
        $this->assertIsString($run->total_net_pay_bdt);

        // Verify line item
        $item = $run->items->first();
        $this->assertNotNull($item);
        $this->assertSame('250.00', $item->collection_commission_bdt);
        $this->assertSame('450.00', $item->new_connection_commission_bdt);
        $this->assertSame('25200.50', $item->gross_pay_bdt);
        $this->assertSame('22450.25', $item->net_pay_bdt);

        // Verify advance repayment updated
        PostgresTenantGuc::set($tenantId);
        $freshAdvance = StaffAdvance::withoutGlobalScopes()->findOrFail($advance->id);
        $this->assertSame('3000.00', $freshAdvance->repaid_amount_bdt);
        $this->assertSame(StaffAdvance::STATUS_REPAID, $freshAdvance->status);

        $freshPending = StaffAdvance::withoutGlobalScopes()->findOrFail($pendingAdvance->id);
        $this->assertSame('0.00', $freshPending->repaid_amount_bdt);
        $this->assertSame(StaffAdvance::STATUS_PENDING, $freshPending->status);

        // Verify balanced tenant-scoped double-entry ledger posting
        DB::statement("SELECT set_config('app.current_tenant_id', ?, false)", [(string) $tenantId]);
        $journal = JournalEntry::where('tenant_id', $tenantId)
            ->where('journal_entry_id', $run->journal_entry_id)
            ->first();
        $this->assertNotNull($journal);
        $this->assertSame('payroll_run', $journal->reference_type);
        $this->assertSame($run->run_id, $journal->reference_id);

        $entries = DB::table('ledger_entries')
            ->where('tenant_id', $tenantId)
            ->where('journal_entry_id', $run->journal_entry_id)
            ->get();
        $this->assertCount(2, $entries);

        $debitSum = '0.00';
        $creditSum = '0.00';
        foreach ($entries as $entry) {
            $debitSum = bcadd($debitSum, (string) $entry->debit_bdt, 2);
            $creditSum = bcadd($creditSum, (string) $entry->credit_bdt, 2);
        }
        $this->assertSame('22450.25', $debitSum);
        $this->assertSame('22450.25', $creditSum);

        DB::transaction(function () use ($tenantId, $entries): void {
            PostgresTenantGuc::set($tenantId);

            $expenseAccount = LedgerAccount::forTenant($tenantId)->where('code', LedgerAccount::CODE_PAYROLL_EXPENSE)->firstOrFail();
            $payableAccount = LedgerAccount::forTenant($tenantId)->where('code', LedgerAccount::CODE_PAYROLL_PAYABLE)->firstOrFail();
            $this->assertTrue($entries->contains(fn ($e): bool => (int) $e->account_id === (int) $expenseAccount->id && bccomp((string) $e->debit_bdt, '22450.25', 2) === 0));
            $this->assertTrue($entries->contains(fn ($e): bool => (int) $e->account_id === (int) $payableAccount->id && bccomp((string) $e->credit_bdt, '22450.25', 2) === 0));
        });

        // Duplicate monthly run for same (tenant_id, year, month) MUST fail with zero duplicate ledger postings
        $duplicateBlocked = false;
        try {
            $service->generate($actor, $tenantId, 2026, 12);
        } catch (RuntimeException $e) {
            $duplicateBlocked = str_contains($e->getMessage(), 'already exists');
        }
        $this->assertTrue($duplicateBlocked, 'Duplicate payroll run for the same tenant/period must be rejected');

        PostgresTenantGuc::set($tenantId);
        $this->assertSame(1, PayrollRun::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('period_year', 2026)->where('period_month', 12)->count());
        $this->assertSame(1, JournalEntry::where('tenant_id', $tenantId)->where('reference_type', 'payroll_run')->count());
        $this->assertSame(2, DB::table('ledger_entries')->where('tenant_id', $tenantId)->where('journal_entry_id', $run->journal_entry_id)->count());
    }

    public function test_postgresql_rls_and_policy_block_cross_tenant_and_unauthorized_roles(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL/Citus');
        }

        $this->runMigrations();

        $tenantA = random_int(920000, 924999);
        $tenantB = random_int(925000, 929999);
        $this->cleanupTenantIds = [$tenantA, $tenantB];

        $policy = new PayrollRunPolicy;
        $service = app(MonthlyPayrollService::class);

        $hrA = $this->makeUser(801, $tenantA, RbacService::ROLE_HR_MANAGER);
        $hrB = $this->makeUser(802, $tenantB, RbacService::ROLE_HR_MANAGER);
        $auditorA = $this->makeUser(803, $tenantA, RbacService::ROLE_BILLING_AUDITOR);
        $nocA = $this->makeUser(804, $tenantA, RbacService::ROLE_NOC_ENGINEER);
        $resellerA = $this->makeUser(805, $tenantA, RbacService::ROLE_RESELLER_AGENT);

        // Policy checks
        $runA = new PayrollRun(['tenant_id' => $tenantA]);
        $this->assertTrue($policy->generate($hrA, $tenantA));
        $this->assertFalse($policy->generate($hrB, $tenantA));
        $this->assertFalse($policy->generate($auditorA, $tenantA));
        $this->assertFalse($policy->generate($nocA, $tenantA));
        $this->assertFalse($policy->generate($resellerA, $tenantA));
        $this->assertTrue($policy->view($auditorA, $runA));
        $this->assertFalse($policy->view($hrB, $runA));
        $this->assertFalse($policy->view($nocA, $runA));

        // Service rejects cross-tenant & unauthorized generation before touching DB
        $blockedCross = false;
        try {
            $service->generate($hrB, $tenantA, 2026, 12);
        } catch (AuthorizationException) {
            $blockedCross = true;
        }
        $this->assertTrue($blockedCross, 'Cross-tenant payroll generation must be rejected');

        $blockedNoc = false;
        try {
            $service->generate($nocA, $tenantA, 2026, 12);
        } catch (AuthorizationException) {
            $blockedNoc = true;
        }
        $this->assertTrue($blockedNoc, 'Unauthorized role payroll generation must be rejected');

        // Live non-superuser PostgreSQL RLS verification
        $currentRole = DB::selectOne('SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user');
        $useProbeRole = (bool) (($currentRole->rolsuper ?? false) || ($currentRole->rolbypassrls ?? false));

        if ($useProbeRole) {
            $exists = DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [self::RLS_ROLE]);
            if ($exists === null) {
                DB::statement('CREATE ROLE '.self::RLS_ROLE.' NOSUPERUSER NOBYPASSRLS NOINHERIT');
            }
            DB::statement('GRANT '.self::RLS_ROLE.' TO current_user');
            foreach (self::TABLES as $table) {
                DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO ".self::RLS_ROLE);
                DB::statement("GRANT USAGE, SELECT ON SEQUENCE {$table}_id_seq TO ".self::RLS_ROLE);
            }
        }

        DB::statement("SELECT set_config('app.is_super_admin', 'true', false)");
        $runIdA = (int) DB::table('payroll_runs')->insertGetId([
            'run_id' => (string) Str::uuid(),
            'tenant_id' => $tenantA,
            'period_year' => 2026,
            'period_month' => 11,
            'status' => 'posted',
            'generated_by' => 801,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $runIdB = (int) DB::table('payroll_runs')->insertGetId([
            'run_id' => (string) Str::uuid(),
            'tenant_id' => $tenantB,
            'period_year' => 2026,
            'period_month' => 11,
            'status' => 'posted',
            'generated_by' => 802,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::statement("SELECT set_config('app.is_super_admin', 'false', false)");

        DB::beginTransaction();
        try {
            if ($useProbeRole) {
                DB::statement('SET LOCAL ROLE '.self::RLS_ROLE);
            }

            // Fail-closed when GUC is unset
            DB::statement("SELECT set_config('app.is_super_admin', 'false', true)");
            DB::statement("SELECT set_config('app.current_tenant_id', '', true)");
            $this->assertCount(0, DB::table('payroll_runs')->whereIn('id', [$runIdA, $runIdB])->get());

            // Scoped to tenant A: sees only tenant A row
            DB::statement("SELECT set_config('app.current_tenant_id', ?, true)", [(string) $tenantA]);
            $visible = DB::table('payroll_runs')->whereIn('id', [$runIdA, $runIdB])->pluck('id')->all();
            $this->assertSame([$runIdA], $visible);

            // Cross-tenant insert blocked
            $crossInsertBlocked = false;
            try {
                DB::statement('SAVEPOINT sp_cross_payroll_run');
                DB::table('payroll_runs')->insert([
                    'run_id' => (string) Str::uuid(),
                    'tenant_id' => $tenantB,
                    'period_year' => 2026,
                    'period_month' => 12,
                    'status' => 'posted',
                    'generated_by' => 801,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::statement('RELEASE SAVEPOINT sp_cross_payroll_run');
            } catch (QueryException $e) {
                DB::statement('ROLLBACK TO SAVEPOINT sp_cross_payroll_run');
                $crossInsertBlocked = str_contains(strtolower($e->getMessage()), 'row-level security');
            }
            $this->assertTrue($crossInsertBlocked, 'Cross-tenant payroll_runs insert must be blocked by RLS');
        } finally {
            DB::rollBack();
        }
    }

    private function makeUser(int $id, int $tenantId, string $role): User
    {
        $user = new User;
        $user->id = $id;
        $user->tenant_id = $tenantId;
        $user->role = $role;

        return $user;
    }
}
