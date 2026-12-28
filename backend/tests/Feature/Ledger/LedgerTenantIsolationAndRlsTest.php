<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LedgerTenantIsolationAndRlsTest extends TestCase
{
    use DatabaseTransactions;

    private const RLS_ROLE = 'isp_ledger_accounts_rls_verify_role';

    private const TABLE = 'ledger_accounts';

    private DoubleEntryLedgerService $ledgerService;

    private int $tenantAId;

    private int $tenantBId;

    private int $tenantCId;

    private bool $roleCreated = false;

    private bool $useProbeRole = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ledgerService = app(DoubleEntryLedgerService::class);

        $suffix = Str::lower(Str::random(6));

        $this->tenantAId = (int) Tenant::withoutGlobalScopes()->create([
            'name' => "Ledger Iso A {$suffix}",
            'slug' => "ledger-iso-a-{$suffix}",
            'type' => 'enterprise',
            'status' => 'active',
        ])->id;

        $this->tenantBId = (int) Tenant::withoutGlobalScopes()->create([
            'name' => "Ledger Iso B {$suffix}",
            'slug' => "ledger-iso-b-{$suffix}",
            'type' => 'enterprise',
            'status' => 'active',
        ])->id;

        // Tenant C intentionally has no ledger_accounts rows to verify no fallback occurs.
        $this->tenantCId = (int) Tenant::withoutGlobalScopes()->create([
            'name' => "Ledger Iso C {$suffix}",
            'slug' => "ledger-iso-c-{$suffix}",
            'type' => 'enterprise',
            'status' => 'active',
        ])->id;

        if (DB::connection()->getDriverName() === 'pgsql') {
            $canCreateRole = (bool) (DB::selectOne('SELECT rolcreaterole FROM pg_roles WHERE rolname = current_user')->rolcreaterole ?? false);
            if ($canCreateRole) {
                try {
                    DB::statement('CREATE ROLE '.self::RLS_ROLE.' NOSUPERUSER NOBYPASSRLS NOINHERIT');
                } catch (\Throwable) {
                    // Role may already exist from a prior run.
                }
                DB::statement('GRANT '.self::RLS_ROLE.' TO current_user');
                try {
                    DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON '.self::TABLE.' TO '.self::RLS_ROLE);
                    DB::statement('GRANT USAGE, SELECT ON SEQUENCE '.self::TABLE.'_id_seq TO '.self::RLS_ROLE);
                    $this->roleCreated = true;
                    $this->useProbeRole = true;
                } catch (\Throwable) {
                    $this->roleCreated = false;
                    $this->useProbeRole = false;
                }
            }

            // When already running as a non-superuser NOBYPASSRLS role, RLS is
            // enforced directly and no probe role switch is required.
            if (! $this->roleCreated) {
                $current = DB::selectOne('SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user');
                $this->roleCreated = ! (($current->rolsuper ?? false) || ($current->rolbypassrls ?? false));
            }
        }
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            try {
                $this->leaveProbeRole();
            } catch (\Throwable) {
                // ignore
            }
            try {
                DB::statement('RESET ROLE');
            } catch (\Throwable) {
                // ignore
            }
            try {
                PostgresTenantGuc::clear();
            } catch (\Throwable) {
                // ignore
            }
        }

        parent::tearDown();
    }

    private function enterProbeRole(): void
    {
        if ($this->useProbeRole) {
            DB::statement('SET LOCAL ROLE '.self::RLS_ROLE);
        }
    }

    private function leaveProbeRole(): void
    {
        if ($this->useProbeRole) {
            DB::statement('SET LOCAL ROLE NONE');
        }
    }

    /**
     * @return array<string, LedgerAccount>
     */
    private function seedTenantAccounts(int $tenantId): array
    {
        PostgresTenantGuc::set($tenantId);

        $defs = [
            ['code' => '1010', 'name' => "Cash T{$tenantId}", 'type' => 'asset', 'normal_balance' => 'debit'],
            ['code' => '1100', 'name' => "AR T{$tenantId}", 'type' => 'asset', 'normal_balance' => 'debit'],
            ['code' => '1200', 'name' => "Equipment T{$tenantId}", 'type' => 'asset', 'normal_balance' => 'debit'],
            ['code' => '2200', 'name' => "VAT Payable T{$tenantId}", 'type' => 'liability', 'normal_balance' => 'credit'],
            ['code' => '3000', 'name' => "Equity T{$tenantId}", 'type' => 'equity', 'normal_balance' => 'credit'],
            ['code' => '4000', 'name' => "Revenue T{$tenantId}", 'type' => 'revenue', 'normal_balance' => 'credit'],
            ['code' => '5100', 'name' => "Gateway Expense T{$tenantId}", 'type' => 'expense', 'normal_balance' => 'debit'],
        ];

        $accounts = [];
        foreach ($defs as $def) {
            $accounts[$def['code']] = LedgerAccount::create([
                'tenant_id' => $tenantId,
                'code' => $def['code'],
                'name' => $def['name'],
                'type' => $def['type'],
                'normal_balance' => $def['normal_balance'],
                'is_active' => true,
            ]);
        }

        return $accounts;
    }

    #[Test]
    public function migration_enables_force_fail_closed_rls_idempotently_and_down_preserves_it(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL RLS assertions require pgsql.');
        }

        $migration = require database_path('migrations/2026_12_26_000008_enable_force_rls_on_ledger_accounts.php');
        $migration->up();
        $migration->up();
        $migration->down();

        $meta = DB::selectOne(
            'SELECT relrowsecurity, relforcerowsecurity FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relname = ?',
            ['public', self::TABLE]
        );

        $this->assertNotNull($meta);
        $this->assertTrue((bool) $meta->relrowsecurity, 'RLS must be enabled on ledger_accounts');
        $this->assertTrue((bool) $meta->relforcerowsecurity, 'FORCE RLS must be enabled on ledger_accounts');

        $policy = DB::selectOne(
            'SELECT qual, with_check FROM pg_policies WHERE schemaname = ? AND tablename = ? AND policyname = ?',
            ['public', self::TABLE, 'tenant_rls']
        );

        $this->assertNotNull($policy, 'tenant_rls policy must exist on ledger_accounts');
        $this->assertNotNull($policy->qual);
        $this->assertNotNull($policy->with_check);

        foreach (['qual', 'with_check'] as $column) {
            $sql = (string) $policy->{$column};
            $this->assertStringContainsString('NULLIF', $sql);
            $this->assertStringNotContainsString('IS NULL OR', $sql);
            $this->assertStringNotContainsString("= '' OR", $sql);
        }
    }

    #[Test]
    public function ledger_accounts_rls_is_fail_closed_under_non_superuser_role(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL RLS assertions require pgsql.');
        }

        if (! $this->roleCreated) {
            $this->markTestSkipped('Current DB role cannot create non-superuser probe role.');
        }

        $accA = $this->seedTenantAccounts($this->tenantAId)['1010'];
        $accB = $this->seedTenantAccounts($this->tenantBId)['1010'];
        PostgresTenantGuc::clear();

        $this->enterProbeRole();

        // 1. Cleared context -> 0 rows and INSERT fails with 42501
        PostgresTenantGuc::clear();
        $this->assertCount(0, DB::table(self::TABLE)->whereIn('id', [$accA->id, $accB->id])->get());

        $insertFailed = false;
        $insertError = '';
        try {
            DB::transaction(function (): void {
                DB::table(self::TABLE)->insert([
                    'tenant_id' => $this->tenantAId,
                    'code' => '9901',
                    'name' => 'Should Fail No GUC',
                    'type' => 'asset',
                    'normal_balance' => 'debit',
                    'is_active' => true,
                ]);
            });
        } catch (\Throwable $e) {
            $insertFailed = true;
            $insertError = $e->getMessage();
        }
        $this->assertTrue($insertFailed, 'Expected INSERT without tenant GUC to fail');
        $this->assertStringContainsString('42501', $insertError);

        // 2. Empty and unset GUC -> 0 rows
        DB::statement("SET LOCAL app.current_tenant_id = ''");
        $this->assertCount(0, DB::table(self::TABLE)->whereIn('id', [$accA->id, $accB->id])->get());

        DB::statement('RESET app.current_tenant_id');
        $this->assertCount(0, DB::table(self::TABLE)->whereIn('id', [$accA->id, $accB->id])->get());

        // 3. Tenant A context -> sees only A, allows A CRUD, blocks B CRUD
        PostgresTenantGuc::set($this->tenantAId);
        $visibleA = DB::table(self::TABLE)->whereIn('id', [$accA->id, $accB->id])->get();
        $this->assertCount(1, $visibleA);
        $this->assertSame((int) $accA->id, (int) $visibleA[0]->id);

        $newId = (int) DB::table(self::TABLE)->insertGetId([
            'tenant_id' => $this->tenantAId,
            'code' => '9902',
            'name' => 'Tenant A Probe',
            'type' => 'asset',
            'normal_balance' => 'debit',
            'is_active' => true,
        ]);
        $this->assertSame(1, DB::table(self::TABLE)->where('id', $newId)->update(['name' => 'Tenant A Probe Updated']));
        $this->assertSame(1, DB::table(self::TABLE)->where('id', $newId)->delete());

        // Cross-tenant INSERT fails with 42501
        $crossInsertFailed = false;
        $crossInsertError = '';
        try {
            DB::transaction(function (): void {
                DB::table(self::TABLE)->insert([
                    'tenant_id' => $this->tenantBId,
                    'code' => '9903',
                    'name' => 'Cross Tenant Probe',
                    'type' => 'asset',
                    'normal_balance' => 'debit',
                    'is_active' => true,
                ]);
            });
        } catch (\Throwable $e) {
            $crossInsertFailed = true;
            $crossInsertError = $e->getMessage();
        }
        $this->assertTrue($crossInsertFailed, 'Expected cross-tenant INSERT to fail');
        $this->assertStringContainsString('42501', $crossInsertError);

        $this->assertSame(0, DB::table(self::TABLE)->where('id', $accB->id)->update(['name' => 'Hacked']));
        $this->assertSame(0, DB::table(self::TABLE)->where('id', $accB->id)->delete());

        // 4. Switch to Tenant B -> sees only B
        PostgresTenantGuc::set($this->tenantBId);
        $visibleB = DB::table(self::TABLE)->whereIn('id', [$accA->id, $accB->id])->get();
        $this->assertCount(1, $visibleB);
        $this->assertSame((int) $accB->id, (int) $visibleB[0]->id);

        // 5. Super admin grants global read; clear restores fail-closed
        PostgresTenantGuc::setSuperAdmin(true);
        $visibleAll = DB::table(self::TABLE)->whereIn('id', [$accA->id, $accB->id])->get();
        $this->assertCount(2, $visibleAll);

        PostgresTenantGuc::clear();
        $this->assertCount(0, DB::table(self::TABLE)->whereIn('id', [$accA->id, $accB->id])->get());

        $this->leaveProbeRole();
        PostgresTenantGuc::clear();
    }

    #[Test]
    public function ledger_service_write_methods_scope_accounts_to_tenant_and_reject_missing_tenant_coa(): void
    {
        $accountsA = $this->seedTenantAccounts($this->tenantAId);
        $accountsB = $this->seedTenantAccounts($this->tenantBId);

        $invA = Invoice::create([
            'invoice_id' => (string) Str::uuid(),
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $this->tenantAId,
            'amount_bdt' => 1050.00,
            'subtotal_bdt' => 1000.00,
            'vat_amount_bdt' => 50.00,
            'total_bdt' => 1050.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(10),
        ]);

        $payA = Payment::create([
            'payment_id' => (string) Str::uuid(),
            'invoice_id' => $invA->invoice_id,
            'subscriber_id' => $invA->subscriber_id,
            'tenant_id' => $this->tenantAId,
            'amount_bdt' => 1050.00,
            'gateway' => 'bkash',
            'trx_id' => 'TRX_ISO_'.bin2hex(random_bytes(4)),
            'status' => 'completed',
            'paid_at' => now(),
        ]);

        PostgresTenantGuc::set($this->tenantAId);
        $issuanceJournalId = $this->ledgerService->recordInvoiceIssuance($invA);
        $settlementJournalId = $this->ledgerService->recordPaymentSettlement($invA, $payA);
        $manualJournalId = $this->ledgerService->recordJournalEntry(
            $this->tenantAId,
            'manual_test',
            'REF-A-1',
            '1200',
            '3000',
            2000.00,
            'Equipment purchase Tenant A'
        );

        $accountIdsUsed = DB::table('ledger_entries')
            ->whereIn('journal_entry_id', [$issuanceJournalId, $settlementJournalId, $manualJournalId])
            ->pluck('account_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $tenantAAccountIds = array_map(static fn (LedgerAccount $a): int => (int) $a->id, array_values($accountsA));
        $tenantBAccountIds = array_map(static fn (LedgerAccount $a): int => (int) $a->id, array_values($accountsB));

        foreach ($accountIdsUsed as $accountId) {
            $this->assertContains($accountId, $tenantAAccountIds);
            $this->assertNotContains($accountId, $tenantBAccountIds);
        }

        // Tenant C has no LedgerAccount rows; every write path must throw rather than borrowing A or B.
        $invC = Invoice::create([
            'invoice_id' => (string) Str::uuid(),
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $this->tenantCId,
            'amount_bdt' => 525.00,
            'subtotal_bdt' => 500.00,
            'vat_amount_bdt' => 25.00,
            'total_bdt' => 525.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(10),
        ]);
        $payC = Payment::create([
            'payment_id' => (string) Str::uuid(),
            'invoice_id' => $invC->invoice_id,
            'subscriber_id' => $invC->subscriber_id,
            'tenant_id' => $this->tenantCId,
            'amount_bdt' => 525.00,
            'gateway' => 'nagad',
            'trx_id' => 'TRX_ISOC_'.bin2hex(random_bytes(4)),
            'status' => 'completed',
            'paid_at' => now(),
        ]);

        try {
            $this->ledgerService->recordInvoiceIssuance($invC);
            $this->fail('Expected ModelNotFoundException for tenant C invoice issuance');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->ledgerService->recordPaymentSettlement($invC, $payC);
            $this->fail('Expected ModelNotFoundException for tenant C payment settlement');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->ledgerService->recordJournalEntry(
                $this->tenantCId,
                'manual_test',
                'REF-C-1',
                '1010',
                '4000',
                100.00,
                'Should fail for Tenant C'
            );
            $this->fail('Expected ModelNotFoundException for tenant C manual journal entry');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function cash_flow_ar_aging_ap_aging_and_trial_balance_are_strictly_tenant_isolated(): void
    {
        $this->seedTenantAccounts($this->tenantAId);
        $this->seedTenantAccounts($this->tenantBId);

        // Tenant A: 1,050 BDT invoice (1,000 rev + 50 VAT) + 1,050 settlement + 2,000 equipment (3000 equity)
        $invA = Invoice::create([
            'invoice_id' => (string) Str::uuid(),
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $this->tenantAId,
            'amount_bdt' => 1050.00,
            'subtotal_bdt' => 1000.00,
            'vat_amount_bdt' => 50.00,
            'total_bdt' => 1050.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(15),
        ]);
        $payA = Payment::create([
            'payment_id' => (string) Str::uuid(),
            'invoice_id' => $invA->invoice_id,
            'subscriber_id' => $invA->subscriber_id,
            'tenant_id' => $this->tenantAId,
            'amount_bdt' => 1050.00,
            'gateway' => 'bkash',
            'trx_id' => 'TRX_RPTA_'.bin2hex(random_bytes(4)),
            'status' => 'completed',
            'paid_at' => now(),
        ]);

        PostgresTenantGuc::set($this->tenantAId);
        $this->ledgerService->recordInvoiceIssuance($invA);
        $this->ledgerService->recordPaymentSettlement($invA, $payA);
        $this->ledgerService->recordJournalEntry(
            $this->tenantAId,
            'capex',
            'CAPEX-A-1',
            '1200',
            '3000',
            2000.00,
            'Capex Tenant A'
        );

        // Tenant B: 4,200 BDT invoice (4,000 rev + 200 VAT) + 4,200 settlement + 7,000 equipment (3000 equity)
        $invB = Invoice::create([
            'invoice_id' => (string) Str::uuid(),
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $this->tenantBId,
            'amount_bdt' => 4200.00,
            'subtotal_bdt' => 4000.00,
            'vat_amount_bdt' => 200.00,
            'total_bdt' => 4200.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(45),
        ]);
        $payB = Payment::create([
            'payment_id' => (string) Str::uuid(),
            'invoice_id' => $invB->invoice_id,
            'subscriber_id' => $invB->subscriber_id,
            'tenant_id' => $this->tenantBId,
            'amount_bdt' => 4200.00,
            'gateway' => 'nagad',
            'trx_id' => 'TRX_RPTB_'.bin2hex(random_bytes(4)),
            'status' => 'completed',
            'paid_at' => now(),
        ]);

        PostgresTenantGuc::set($this->tenantBId);
        $this->ledgerService->recordInvoiceIssuance($invB);
        $this->ledgerService->recordPaymentSettlement($invB, $payB);
        $this->ledgerService->recordJournalEntry(
            $this->tenantBId,
            'capex',
            'CAPEX-B-1',
            '1200',
            '3000',
            7000.00,
            'Capex Tenant B'
        );

        // Verify Tenant A reports
        PostgresTenantGuc::set($this->tenantAId);
        $cfA = $this->ledgerService->getCashFlow($this->tenantAId);
        $arA = $this->ledgerService->getArAging($this->tenantAId);
        $apA = $this->ledgerService->getApAging($this->tenantAId);
        $tbA = $this->ledgerService->getTrialBalance($this->tenantAId);

        $this->assertEqualsWithDelta(1050.00, $cfA['operating'], 0.01);
        $this->assertEqualsWithDelta(2000.00, $cfA['investing'], 0.01);
        $this->assertEqualsWithDelta(-2050.00, $cfA['financing'], 0.01);
        $this->assertEqualsWithDelta(1050.00, $arA['total_outstanding'], 0.01);
        $this->assertEqualsWithDelta(1050.00, $arA['days_1_30'], 0.01);
        $this->assertEqualsWithDelta(50.00, $apA['total_outstanding'], 0.01);
        $this->assertEqualsWithDelta(50.00, $apA['days_1_30'], 0.01);
        $this->assertNotEmpty($tbA);

        // Verify Tenant B reports
        PostgresTenantGuc::set($this->tenantBId);
        $cfB = $this->ledgerService->getCashFlow($this->tenantBId);
        $arB = $this->ledgerService->getArAging($this->tenantBId);
        $apB = $this->ledgerService->getApAging($this->tenantBId);
        $tbB = $this->ledgerService->getTrialBalance($this->tenantBId);

        $this->assertEqualsWithDelta(4200.00, $cfB['operating'], 0.01);
        $this->assertEqualsWithDelta(7000.00, $cfB['investing'], 0.01);
        $this->assertEqualsWithDelta(-7200.00, $cfB['financing'], 0.01);
        $this->assertEqualsWithDelta(4200.00, $arB['total_outstanding'], 0.01);
        $this->assertEqualsWithDelta(4200.00, $arB['days_31_60'], 0.01);
        $this->assertEqualsWithDelta(200.00, $apB['total_outstanding'], 0.01);
        $this->assertEqualsWithDelta(200.00, $apB['days_31_60'], 0.01);
        $this->assertNotEmpty($tbB);

        // Tenant C (no accounts) must return zeroes / empty arrays, never aggregating A or B.
        PostgresTenantGuc::set($this->tenantCId);
        $cfC = $this->ledgerService->getCashFlow($this->tenantCId);
        $arC = $this->ledgerService->getArAging($this->tenantCId);
        $apC = $this->ledgerService->getApAging($this->tenantCId);
        $tbC = $this->ledgerService->getTrialBalance($this->tenantCId);

        $this->assertEqualsWithDelta(0.00, $cfC['operating'], 0.01);
        $this->assertEqualsWithDelta(0.00, $cfC['investing'], 0.01);
        $this->assertEqualsWithDelta(0.00, $cfC['financing'], 0.01);
        $this->assertEqualsWithDelta(0.00, $arC['total_outstanding'], 0.01);
        $this->assertEqualsWithDelta(0.00, $apC['total_outstanding'], 0.01);
        $this->assertSame([], $tbC);
    }
}
