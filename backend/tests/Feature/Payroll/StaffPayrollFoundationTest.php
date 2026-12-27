<?php

declare(strict_types=1);

namespace Tests\Feature\Payroll;

use App\Models\StaffAdvance;
use App\Models\StaffCommissionRule;
use App\Models\StaffSalaryStructure;
use App\Models\User;
use App\Policies\StaffAdvancePolicy;
use App\Policies\StaffCommissionRulePolicy;
use App\Policies\StaffSalaryStructurePolicy;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StaffPayrollFoundationTest extends TestCase
{
    private const TABLES = [
        'staff_salary_structures',
        'staff_commission_rules',
        'staff_advances',
    ];

    private const RLS_ROLE = 'isp_staff_payroll_rls_verify_role';

    /** @var array<string, list<int>> */
    private array $createdIds = [
        'staff_salary_structures' => [],
        'staff_commission_rules' => [],
        'staff_advances' => [],
    ];

    private function runMigration(): void
    {
        $migration = require database_path('migrations/2026_12_26_000004_create_staff_payroll_foundation_tables.php');
        $migration->up();
    }

    protected function tearDown(): void
    {
        Auth::logout();

        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(true);
        $tenantContext->setTenantId(null);

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SELECT set_config('app.is_super_admin', 'true', false)");
        }

        foreach (self::TABLES as $table) {
            if ($this->createdIds[$table] !== []) {
                DB::table($table)->whereIn('id', $this->createdIds[$table])->delete();
                $this->createdIds[$table] = [];
            }
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SELECT set_config('app.is_super_admin', 'false', false)");
        }

        $tenantContext->setSuperAdmin(false);

        parent::tearDown();
    }

    public function test_staff_payroll_schema_indexes_and_rls_policies(): void
    {
        $this->runMigration();

        $this->assertTrue(Schema::hasColumns('staff_salary_structures', [
            'id',
            'tenant_id',
            'user_id',
            'base_salary_bdt',
            'house_rent_bdt',
            'medical_allowance_bdt',
            'conveyance_allowance_bdt',
            'other_allowance_bdt',
            'fixed_deduction_bdt',
            'effective_from',
            'effective_to',
            'is_active',
            'notes',
            'created_at',
            'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('staff_commission_rules', [
            'id',
            'tenant_id',
            'user_id',
            'rule_type',
            'calculation_type',
            'rate_percent',
            'fixed_amount_bdt',
            'min_amount_bdt',
            'max_commission_bdt',
            'effective_from',
            'effective_to',
            'is_active',
            'description',
            'created_at',
            'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('staff_advances', [
            'id',
            'tenant_id',
            'user_id',
            'amount_bdt',
            'repaid_amount_bdt',
            'status',
            'advance_date',
            'recovery_month',
            'reason',
            'approved_by',
            'approved_at',
            'disbursed_by',
            'disbursed_at',
            'disbursement_reference',
            'rejection_reason',
            'created_at',
            'updated_at',
        ]));

        // Citus-safe tenant_id-scoped indexes
        $salaryIndexes = collect(Schema::getIndexes('staff_salary_structures'));
        $this->assertNotNull($salaryIndexes->first(
            fn (array $idx): bool => ($idx['unique'] ?? false) === true
                && ($idx['columns'] ?? []) === ['tenant_id', 'user_id', 'effective_from']
        ));
        $this->assertNotNull($salaryIndexes->first(
            fn (array $idx): bool => ($idx['columns'] ?? []) === ['tenant_id', 'user_id', 'is_active']
        ));

        $commissionIndexes = collect(Schema::getIndexes('staff_commission_rules'));
        $this->assertNotNull($commissionIndexes->first(
            fn (array $idx): bool => ($idx['columns'] ?? []) === ['tenant_id', 'user_id', 'rule_type', 'is_active']
        ));
        $this->assertNotNull($commissionIndexes->first(
            fn (array $idx): bool => ($idx['columns'] ?? []) === ['tenant_id', 'rule_type', 'is_active']
        ));

        $advanceIndexes = collect(Schema::getIndexes('staff_advances'));
        $this->assertNotNull($advanceIndexes->first(
            fn (array $idx): bool => ($idx['columns'] ?? []) === ['tenant_id', 'user_id', 'status']
        ));
        $this->assertNotNull($advanceIndexes->first(
            fn (array $idx): bool => ($idx['columns'] ?? []) === ['tenant_id', 'status', 'advance_date']
        ));

        if (DB::connection()->getDriverName() === 'pgsql') {
            foreach (self::TABLES as $table) {
                // Verify exact numeric column types (never float/double)
                $floatColumns = DB::select(
                    "SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? AND data_type IN ('real', 'double precision')",
                    [$table]
                );
                $this->assertSame([], $floatColumns, "Table {$table} must not use floating-point columns");

                // Verify ENABLE + FORCE ROW LEVEL SECURITY and tenant_rls policy
                $rlsState = DB::selectOne(
                    'SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ? AND relnamespace = (SELECT oid FROM pg_namespace WHERE nspname = ?)',
                    [$table, 'public']
                );
                $this->assertNotNull($rlsState, "Missing pg_class row for {$table}");
                $this->assertTrue((bool) $rlsState->relrowsecurity, "RLS must be enabled on {$table}");
                $this->assertTrue((bool) $rlsState->relforcerowsecurity, "FORCE RLS must be enabled on {$table}");

                $policy = DB::selectOne(
                    'SELECT policyname, cmd, qual, with_check FROM pg_policies WHERE schemaname = ? AND tablename = ? AND policyname = ?',
                    ['public', $table, 'tenant_rls']
                );
                $this->assertNotNull($policy, "Missing tenant_rls policy on {$table}");
                $this->assertSame('ALL', $policy->cmd);
                $this->assertStringContainsString('app.current_tenant_id', (string) $policy->qual);
                $this->assertStringContainsString('app.current_tenant_id', (string) $policy->with_check);
            }
        }
    }

    public function test_models_cast_decimals_as_strings_and_guard_mass_assignment_and_tenant_spoof(): void
    {
        $this->runMigration();

        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(false);
        $tenantContext->setTenantId(900401);

        $salary = StaffSalaryStructure::create([
            'tenant_id' => 900401,
            'user_id' => 501,
            'base_salary_bdt' => '25000.50',
            'house_rent_bdt' => '5000.25',
            'medical_allowance_bdt' => '1500.00',
            'conveyance_allowance_bdt' => '1000.00',
            'other_allowance_bdt' => '500.75',
            'fixed_deduction_bdt' => '300.10',
            'effective_from' => '2026-12-01',
            'is_active' => true,
        ]);
        $this->createdIds['staff_salary_structures'][] = $salary->id;

        $this->assertSame('25000.50', $salary->base_salary_bdt);
        $this->assertIsString($salary->base_salary_bdt);
        $this->assertSame('5000.25', $salary->house_rent_bdt);
        $this->assertSame('300.10', $salary->fixed_deduction_bdt);
        $this->assertSame(900401, $salary->tenant_id);
        $this->assertNotNull($salary->tenant());
        $this->assertNotNull($salary->user());

        $rule = StaffCommissionRule::create([
            'tenant_id' => 900401,
            'user_id' => 501,
            'rule_type' => StaffCommissionRule::RULE_TYPE_COLLECTION,
            'calculation_type' => StaffCommissionRule::CALC_TYPE_PERCENTAGE,
            'rate_percent' => '2.5000',
            'min_amount_bdt' => '500.00',
            'max_commission_bdt' => '1000.00',
            'effective_from' => '2026-12-01',
            'is_active' => true,
        ]);
        $this->createdIds['staff_commission_rules'][] = $rule->id;

        $this->assertSame('2.5000', $rule->rate_percent);
        $this->assertIsString($rule->rate_percent);
        $this->assertSame('500.00', $rule->min_amount_bdt);
        $this->assertSame('1000.00', $rule->max_commission_bdt);
        $this->assertNotNull($rule->tenant());
        $this->assertNotNull($rule->user());

        // Attempt to mass-assign protected workflow/approval/disbursement fields on StaffAdvance
        $advance = StaffAdvance::create([
            'tenant_id' => 900401,
            'user_id' => 501,
            'amount_bdt' => '8000.00',
            'advance_date' => '2026-12-26',
            'recovery_month' => '2027-01-01',
            'reason' => 'Field transport',
            // Protected fields — MUST be ignored by $fillable
            'status' => StaffAdvance::STATUS_DISBURSED,
            'repaid_amount_bdt' => '8000.00',
            'approved_by' => 999,
            'approved_at' => now(),
            'disbursed_by' => 999,
            'disbursed_at' => now(),
            'disbursement_reference' => 'SPOOF-REF',
            'rejection_reason' => 'Spoofed',
        ]);
        $this->createdIds['staff_advances'][] = $advance->id;

        $freshAdvance = StaffAdvance::withoutGlobalScopes()->findOrFail($advance->id);
        $this->assertSame('8000.00', $freshAdvance->amount_bdt);
        $this->assertIsString($freshAdvance->amount_bdt);
        $this->assertSame('0.00', $freshAdvance->repaid_amount_bdt);
        $this->assertIsString($freshAdvance->repaid_amount_bdt);
        $this->assertSame(StaffAdvance::STATUS_PENDING, $freshAdvance->status);
        $this->assertNull($freshAdvance->approved_by);
        $this->assertNull($freshAdvance->approved_at);
        $this->assertNull($freshAdvance->disbursed_by);
        $this->assertNull($freshAdvance->disbursed_at);
        $this->assertNull($freshAdvance->disbursement_reference);
        $this->assertNull($freshAdvance->rejection_reason);
        $this->assertNotNull($freshAdvance->tenant());
        $this->assertNotNull($freshAdvance->user());
        $this->assertNotNull($freshAdvance->approvedBy());
        $this->assertNotNull($freshAdvance->disbursedBy());

        // Cross-tenant spoof attempt via BelongsToTenant MUST throw AuthorizationException
        $actor = new User;
        $actor->id = 501;
        $actor->tenant_id = 900401;
        $actor->role = RbacService::ROLE_HR_MANAGER;
        Auth::setUser($actor);

        $this->expectException(AuthorizationException::class);
        StaffAdvance::create([
            'tenant_id' => 900402,
            'user_id' => 502,
            'amount_bdt' => '1000.00',
            'advance_date' => '2026-12-26',
        ]);
    }

    public function test_postgresql_rls_blocks_cross_tenant_read_and_insert_for_non_superuser(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL/Citus');
        }

        $this->runMigration();

        $tenantA = 900411;
        $tenantB = 900412;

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

        $salaryA = (int) DB::table('staff_salary_structures')->insertGetId([
            'tenant_id' => $tenantA,
            'user_id' => 11,
            'base_salary_bdt' => '15000.00',
            'effective_from' => '2026-12-01',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $salaryB = (int) DB::table('staff_salary_structures')->insertGetId([
            'tenant_id' => $tenantB,
            'user_id' => 22,
            'base_salary_bdt' => '16000.00',
            'effective_from' => '2026-12-01',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdIds['staff_salary_structures'] = [$salaryA, $salaryB];

        $ruleA = (int) DB::table('staff_commission_rules')->insertGetId([
            'tenant_id' => $tenantA,
            'user_id' => 11,
            'rule_type' => 'collection',
            'calculation_type' => 'percentage',
            'rate_percent' => '2.0000',
            'effective_from' => '2026-12-01',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ruleB = (int) DB::table('staff_commission_rules')->insertGetId([
            'tenant_id' => $tenantB,
            'user_id' => 22,
            'rule_type' => 'new_connection',
            'calculation_type' => 'fixed',
            'fixed_amount_bdt' => '300.00',
            'effective_from' => '2026-12-01',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdIds['staff_commission_rules'] = [$ruleA, $ruleB];

        $advanceA = (int) DB::table('staff_advances')->insertGetId([
            'tenant_id' => $tenantA,
            'user_id' => 11,
            'amount_bdt' => '5000.00',
            'repaid_amount_bdt' => '0.00',
            'status' => 'pending',
            'advance_date' => '2026-12-26',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $advanceB = (int) DB::table('staff_advances')->insertGetId([
            'tenant_id' => $tenantB,
            'user_id' => 22,
            'amount_bdt' => '6000.00',
            'repaid_amount_bdt' => '0.00',
            'status' => 'pending',
            'advance_date' => '2026-12-26',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdIds['staff_advances'] = [$advanceA, $advanceB];

        DB::statement("SELECT set_config('app.is_super_admin', 'false', false)");

        $cases = [
            'staff_salary_structures' => [
                'ids' => [$salaryA, $salaryB],
                'idA' => $salaryA,
                'allowed' => [
                    'tenant_id' => $tenantA,
                    'user_id' => 11,
                    'base_salary_bdt' => '17000.00',
                    'effective_from' => '2027-01-01',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                'blocked' => [
                    'tenant_id' => $tenantB,
                    'user_id' => 22,
                    'base_salary_bdt' => '17000.00',
                    'effective_from' => '2027-01-01',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ],
            'staff_commission_rules' => [
                'ids' => [$ruleA, $ruleB],
                'idA' => $ruleA,
                'allowed' => [
                    'tenant_id' => $tenantA,
                    'user_id' => 11,
                    'rule_type' => 'new_connection',
                    'calculation_type' => 'fixed',
                    'fixed_amount_bdt' => '250.00',
                    'effective_from' => '2027-01-01',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                'blocked' => [
                    'tenant_id' => $tenantB,
                    'user_id' => 22,
                    'rule_type' => 'collection',
                    'calculation_type' => 'percentage',
                    'rate_percent' => '3.0000',
                    'effective_from' => '2027-01-01',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ],
            'staff_advances' => [
                'ids' => [$advanceA, $advanceB],
                'idA' => $advanceA,
                'allowed' => [
                    'tenant_id' => $tenantA,
                    'user_id' => 11,
                    'amount_bdt' => '2000.00',
                    'repaid_amount_bdt' => '0.00',
                    'status' => 'pending',
                    'advance_date' => '2026-12-26',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                'blocked' => [
                    'tenant_id' => $tenantB,
                    'user_id' => 22,
                    'amount_bdt' => '2000.00',
                    'repaid_amount_bdt' => '0.00',
                    'status' => 'pending',
                    'advance_date' => '2026-12-26',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ],
        ];

        DB::beginTransaction();
        try {
            if ($useProbeRole) {
                DB::statement('SET LOCAL ROLE '.self::RLS_ROLE);
            }

            foreach ($cases as $table => $case) {
                // 1. Fail-closed with unset GUC
                DB::statement("SELECT set_config('app.is_super_admin', 'false', true)");
                DB::statement("SELECT set_config('app.current_tenant_id', '', true)");
                $this->assertCount(
                    0,
                    DB::table($table)->whereIn('id', $case['ids'])->get(),
                    "Fail-closed RLS must hide all {$table} rows when GUC is unset"
                );

                // 2. Scoped to tenant A: sees only tenant A row
                DB::statement("SELECT set_config('app.current_tenant_id', ?, true)", [(string) $tenantA]);
                $visible = DB::table($table)->whereIn('id', $case['ids'])->pluck('id')->all();
                $this->assertSame([$case['idA']], $visible, "Tenant A must see only Tenant A rows in {$table}");

                // 3. Same-tenant insert succeeds
                DB::table($table)->insert($case['allowed']);

                // 4. Cross-tenant insert rejected
                $crossBlocked = false;
                try {
                    DB::statement("SAVEPOINT sp_cross_{$table}");
                    DB::table($table)->insert($case['blocked']);
                    DB::statement("RELEASE SAVEPOINT sp_cross_{$table}");
                } catch (QueryException $e) {
                    DB::statement("ROLLBACK TO SAVEPOINT sp_cross_{$table}");
                    $crossBlocked = str_contains(strtolower($e->getMessage()), 'row-level security');
                }
                $this->assertTrue($crossBlocked, "Cross-tenant insert must be blocked by RLS on {$table}");

                // 5. Insert with unset GUC rejected
                DB::statement("SELECT set_config('app.current_tenant_id', '', true)");
                $noGucBlocked = false;
                try {
                    DB::statement("SAVEPOINT sp_noguc_{$table}");
                    DB::table($table)->insert($case['allowed']);
                    DB::statement("RELEASE SAVEPOINT sp_noguc_{$table}");
                } catch (QueryException $e) {
                    DB::statement("ROLLBACK TO SAVEPOINT sp_noguc_{$table}");
                    $noGucBlocked = str_contains(strtolower($e->getMessage()), 'row-level security');
                }
                $this->assertTrue($noGucBlocked, "Unset GUC insert must be blocked by fail-closed RLS on {$table}");
            }
        } finally {
            DB::rollBack();
        }
    }

    public function test_authorization_policies_block_self_approval_non_admin_and_cross_tenant(): void
    {
        $salaryPolicy = new StaffSalaryStructurePolicy;
        $commissionPolicy = new StaffCommissionRulePolicy;
        $advancePolicy = new StaffAdvancePolicy;

        $tenantA = 900421;
        $tenantB = 900422;

        $hrA = $this->makeUser(101, $tenantA, RbacService::ROLE_HR_MANAGER);
        $adminA = $this->makeUser(102, $tenantA, RbacService::ROLE_TENANT_ADMIN);
        $clerkA = $this->makeUser(103, $tenantA, RbacService::ROLE_BILLING_CLERK);
        $auditorA = $this->makeUser(104, $tenantA, RbacService::ROLE_BILLING_AUDITOR);
        $nocA = $this->makeUser(105, $tenantA, RbacService::ROLE_NOC_ENGINEER);
        $resellerA = $this->makeUser(106, $tenantA, RbacService::ROLE_RESELLER_AGENT);
        $hrB = $this->makeUser(201, $tenantB, RbacService::ROLE_HR_MANAGER);
        $superAdmin = $this->makeUser(1, $tenantA, RbacService::ROLE_SUPER_ADMIN);

        $salaryA = new StaffSalaryStructure(['tenant_id' => $tenantA, 'user_id' => 105]);
        $ruleA = new StaffCommissionRule(['tenant_id' => $tenantA, 'user_id' => 106]);
        $advanceForHrA = new StaffAdvance(['tenant_id' => $tenantA, 'user_id' => 101]);
        $advanceForAdminA = new StaffAdvance(['tenant_id' => $tenantA, 'user_id' => 102]);
        $advanceForSuper = new StaffAdvance(['tenant_id' => $tenantA, 'user_id' => 1]);
        $advanceForStaffA = new StaffAdvance(['tenant_id' => $tenantA, 'user_id' => 105]);

        // Authorized same-tenant roles can manage salary structures & commission rules
        $this->assertTrue($salaryPolicy->update($hrA, $salaryA));
        $this->assertTrue($salaryPolicy->update($adminA, $salaryA));
        $this->assertTrue($salaryPolicy->update($clerkA, $salaryA));
        $this->assertTrue($salaryPolicy->view($auditorA, $salaryA));
        $this->assertFalse($salaryPolicy->update($auditorA, $salaryA));

        $this->assertTrue($commissionPolicy->update($hrA, $ruleA));
        $this->assertTrue($commissionPolicy->update($adminA, $ruleA));
        $this->assertTrue($commissionPolicy->update($clerkA, $ruleA));
        $this->assertTrue($commissionPolicy->view($auditorA, $ruleA));
        $this->assertFalse($commissionPolicy->update($auditorA, $ruleA));

        // Non-admin/field roles strictly denied
        foreach ([$nocA, $resellerA] as $staff) {
            $this->assertFalse($salaryPolicy->view($staff, $salaryA));
            $this->assertFalse($salaryPolicy->create($staff));
            $this->assertFalse($commissionPolicy->view($staff, $ruleA));
            $this->assertFalse($commissionPolicy->create($staff));
            $this->assertFalse($advancePolicy->approve($staff, $advanceForStaffA));
            $this->assertFalse($advancePolicy->disburse($staff, $advanceForStaffA));
        }

        // Cross-tenant HR manager denied everything on tenant A records
        $this->assertFalse($salaryPolicy->view($hrB, $salaryA));
        $this->assertFalse($salaryPolicy->update($hrB, $salaryA));
        $this->assertFalse($commissionPolicy->view($hrB, $ruleA));
        $this->assertFalse($commissionPolicy->update($hrB, $ruleA));
        $this->assertFalse($advancePolicy->view($hrB, $advanceForStaffA));
        $this->assertFalse($advancePolicy->approve($hrB, $advanceForStaffA));
        $this->assertFalse($advancePolicy->disburse($hrB, $advanceForStaffA));

        // Authorized different user in same tenant can approve/reject/disburse
        $this->assertTrue($advancePolicy->approve($hrA, $advanceForStaffA));
        $this->assertTrue($advancePolicy->reject($adminA, $advanceForStaffA));
        $this->assertTrue($advancePolicy->disburse($clerkA, $advanceForStaffA));

        // Self-approval, self-rejection, and self-disbursement DENIED regardless of role
        $this->assertFalse($advancePolicy->approve($hrA, $advanceForHrA));
        $this->assertFalse($advancePolicy->reject($hrA, $advanceForHrA));
        $this->assertFalse($advancePolicy->disburse($hrA, $advanceForHrA));
        $this->assertFalse($advancePolicy->approve($adminA, $advanceForAdminA));
        $this->assertFalse($advancePolicy->disburse($adminA, $advanceForAdminA));
        $this->assertFalse($advancePolicy->approve($superAdmin, $advanceForSuper));
        $this->assertFalse($advancePolicy->disburse($superAdmin, $advanceForSuper));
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
