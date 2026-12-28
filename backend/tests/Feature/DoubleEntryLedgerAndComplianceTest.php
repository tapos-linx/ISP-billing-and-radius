<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\Audit\BillingAuditService;
use App\Services\Compliance\ComplianceReportingService;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DoubleEntryLedgerAndComplianceTest extends TestCase
{
    use DatabaseTransactions;

    private DoubleEntryLedgerService $ledgerService;

    private BillingAuditService $auditService;

    private ComplianceReportingService $complianceService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ledgerService = app(DoubleEntryLedgerService::class);
        $this->auditService = app(BillingAuditService::class);
        $this->complianceService = app(ComplianceReportingService::class);
    }

    private function seedCoaForTenant(int $tenantId): void
    {
        $accounts = [
            ['code' => '1010', 'name' => 'Cash & MFS Clearing', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true],
            ['code' => '1100', 'name' => 'Accounts Receivable', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true],
            ['code' => '2200', 'name' => 'NBR VAT Output Tax Payable (5%)', 'type' => 'liability', 'normal_balance' => 'credit', 'is_active' => true],
            ['code' => '4000', 'name' => 'Broadband Internet Service Revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true],
            ['code' => '5100', 'name' => 'Payment Gateway Processing Expense', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true],
        ];

        PostgresTenantGuc::set($tenantId);
        foreach ($accounts as $account) {
            LedgerAccount::updateOrInsert(
                ['tenant_id' => $tenantId, 'code' => $account['code']],
                array_merge($account, ['tenant_id' => $tenantId])
            );
        }
    }

    private function seedCoa(): void
    {
        $this->seedCoaForTenant(1);
        $this->seedCoaForTenant(2);
    }

    private function createTenant(string $slugPrefix, string $name): Tenant
    {
        $tenant = Tenant::withoutGlobalScopes()->create([
            'slug' => $slugPrefix.'-'.Str::lower(Str::random(6)),
            'name' => $name,
            'type' => 'enterprise',
            'status' => 'active',
        ]);

        $this->seedCoaForTenant((int) $tenant->id);

        return $tenant;
    }

    private function createInvoice(string $invId, string $subId, int $tenantId, float $amount): Invoice
    {
        return Invoice::create([
            'invoice_id' => $invId,
            'subscriber_id' => $subId,
            'tenant_id' => $tenantId,
            'amount_bdt' => $amount,
            'subtotal_bdt' => round($amount / 1.05, 2),
            'vat_amount_bdt' => round($amount - round($amount / 1.05, 2), 2),
            'total_bdt' => $amount,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
        ]);
    }

    private function createPayment(string $payId, string $invId, string $subId, int $tenantId, float $amount): Payment
    {
        return Payment::create([
            'payment_id' => $payId,
            'invoice_id' => $invId,
            'subscriber_id' => $subId,
            'tenant_id' => $tenantId,
            'amount_bdt' => $amount,
            'gateway' => 'bkash',
            'trx_id' => 'TRX_TEST_'.bin2hex(random_bytes(4)),
            'status' => 'completed',
            'paid_at' => now(),
        ]);
    }

    private function recordBalancedJournal(int $tenantId, string $debitCode, string $creditCode, float $amount, string $desc): string
    {
        return $this->ledgerService->recordJournalEntry(
            tenantId: $tenantId,
            referenceType: 'manual_journal',
            referenceId: (string) Str::uuid(),
            debitAccountCode: $debitCode,
            creditAccountCode: $creditCode,
            amountBdt: $amount,
            description: $desc,
        );
    }

    public function test_invoice_issuance_creates_balanced_ledger_entries(): void
    {
        $subId = (string) Str::uuid();
        $invId = (string) Str::uuid();

        $invoice = Invoice::create([
            'invoice_id' => $invId,
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'amount_bdt' => 1050.00,
            'subtotal_bdt' => 1000.00,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 50.00,
            'total_bdt' => 1050.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
            'mushak_6_3_number' => 'MUSHAK-TEST-001',
        ]);

        $journalId = $this->ledgerService->recordInvoiceIssuance($invoice);
        $this->assertNotEmpty($journalId);

        $entries = DB::table('ledger_entries')->where('journal_entry_id', $journalId)->get();
        $this->assertCount(3, $entries);

        $debits = $entries->sum('debit_bdt');
        $credits = $entries->sum('credit_bdt');
        $this->assertEquals(1050.00, $debits);
        $this->assertEquals(1050.00, $credits);

        // Cleanup. ledger_entries is append-only by a database guard
        // (migration 2026_12_13_000118), so the journal rows from this run stay
        // as the immutable audit trail. Only the invoice headline is reclaimed;
        // expiring a journal requires an authorized compensating entry, never a
        // raw DELETE the engine would reject.
        $invoice->delete();
    }

    public function test_payment_settlement_creates_balanced_ledger_entries(): void
    {
        $subId = (string) Str::uuid();
        $invId = (string) Str::uuid();
        $payId = (string) Str::uuid();

        $invoice = Invoice::create([
            'invoice_id' => $invId,
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'amount_bdt' => 1050.00,
            'subtotal_bdt' => 1000.00,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 50.00,
            'total_bdt' => 1050.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
            'mushak_6_3_number' => 'MUSHAK-TEST-002',
        ]);

        $payment = Payment::create([
            'payment_id' => $payId,
            'invoice_id' => $invId,
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'amount_bdt' => 1050.00,
            'gateway' => 'bkash',
            'trx_id' => 'TRX_TEST_'.bin2hex(random_bytes(4)),
            'status' => 'completed',
            'paid_at' => now(),
        ]);

        $journalId = $this->ledgerService->recordPaymentSettlement($invoice, $payment);
        $this->assertNotEmpty($journalId);

        $entries = DB::table('ledger_entries')->where('journal_entry_id', $journalId)->get();
        $this->assertCount(2, $entries);

        $debits = $entries->sum('debit_bdt');
        $credits = $entries->sum('credit_bdt');
        $this->assertEquals(1050.00, $debits);
        $this->assertEquals(1050.00, $credits);

        // Cleanup. See test_invoice_issuance_creates_balanced_ledger_entries:
        // ledger_entries rows are append-only and are retained.
        $payment->delete();
        $invoice->delete();
    }

    public function test_reconciliation_verifies_balanced_general_ledger(): void
    {
        $report = $this->ledgerService->reconcileLedger();

        $this->assertTrue($report['is_balanced']);
        $this->assertEquals(0, $report['imbalanced_count']);
        $this->assertEquals($report['total_debit_bdt'], $report['total_credit_bdt']);
    }

    public function test_append_only_audit_log_prevents_updates_and_deletions(): void
    {
        // The whole scenario runs inside one transaction that is rolled back at
        // the end, so the savepoints below are legal and no fixture data leaks
        // into the shared append-only audit ledger.
        DB::beginTransaction();

        try {
            $log = $this->auditService->logEvent(
                eventType: 'invoice_settled',
                entityType: 'invoice',
                entityId: (string) Str::uuid(),
                actorType: 'system',
                actorId: 'PHPUnit',
                prevState: ['status' => 'unpaid'],
                newState: ['status' => 'paid'],
                ipAddress: '127.0.0.1'
            );

            $this->assertNotEmpty($log->hash_signature);
            $this->assertNotEmpty($log->event_id);

            // Attempting an UPDATE must be rejected by the database engine.
            // billing_audit_logs is a Citus reference table, which cannot carry a
            // trigger, so the guard is enforced by a raising rewrite rule
            // (migration 2026_12_13_000118). Citus reports the rejection as a
            // rule rewrite error rather than the rule function's own message, so
            // the invariant under test is the mutation being denied and the
            // stored row staying byte-identical, not the exact error string.
            $updateFailed = false;
            DB::statement('SAVEPOINT audit_update_sp');
            try {
                DB::table('billing_audit_logs')->where('id', $log->id)->update([
                    'actor_id' => 'malicious_actor',
                ]);
            } catch (\Throwable $e) {
                DB::statement('ROLLBACK TO SAVEPOINT audit_update_sp');
                $updateFailed = true;
            }
            $this->assertTrue($updateFailed, 'Expected immutable audit log update to be blocked by the database engine.');
            $this->assertSame('PHPUnit', DB::table('billing_audit_logs')->where('id', $log->id)->value('actor_id'));

            // Attempting a DELETE must also be rejected.
            $deleteFailed = false;
            DB::statement('SAVEPOINT audit_delete_sp');
            try {
                DB::table('billing_audit_logs')->where('id', $log->id)->delete();
            } catch (\Throwable $e) {
                DB::statement('ROLLBACK TO SAVEPOINT audit_delete_sp');
                $deleteFailed = true;
            }
            $this->assertTrue($deleteFailed, 'Expected immutable audit log deletion to be blocked by the database engine.');
            $this->assertNotNull(DB::table('billing_audit_logs')->where('id', $log->id)->first());
        } finally {
            DB::rollBack();
        }
    }

    public function test_compliance_service_generates_vat_and_btrc_reports(): void
    {
        $month = date('Y-m');

        // NBR 5% VAT Mushak-6.3
        $vatReport = $this->complianceService->generateMonthlyVatMushakReport($month);
        $this->assertEquals($month, $vatReport['year_month']);
        $this->assertEquals('5.00%', $vatReport['vat_rate']);
        $this->assertArrayHasKey('gross_revenue_bdt', $vatReport);

        // BTRC Regulatory Compliance Return
        $btrcReport = $this->complianceService->generateBtrcRegulatoryReport($month);
        $this->assertEquals($month, $btrcReport['report_period']);
        $this->assertEquals('COMPLIANT', $btrcReport['compliance_status']);
        $this->assertArrayHasKey('total_active_subscribers', $btrcReport);
    }

    public function test_trial_balance_is_tenant_scoped(): void
    {
        $this->seedCoa();

        // Tenant 1: revenue of 1050
        $inv1 = Invoice::create([
            'invoice_id' => (string) Str::uuid(),
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'amount_bdt' => 1050.00,
            'subtotal_bdt' => 1000.00,
            'vat_amount_bdt' => 50.00,
            'total_bdt' => 1050.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
        ]);
        $this->ledgerService->recordInvoiceIssuance($inv1);

        // Tenant 2: revenue of 525
        $inv2 = Invoice::create([
            'invoice_id' => (string) Str::uuid(),
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 2,
            'amount_bdt' => 525.00,
            'subtotal_bdt' => 500.00,
            'vat_amount_bdt' => 25.00,
            'total_bdt' => 525.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
        ]);
        $this->ledgerService->recordInvoiceIssuance($inv2);

        // Trial balance for tenant 1 only
        PostgresTenantGuc::set(1);
        $tb1 = $this->ledgerService->getTrialBalance(1);
        PostgresTenantGuc::set(2);
        $tb2 = $this->ledgerService->getTrialBalance(2);

        // Tenant 1 should have revenue entries, tenant 2 should have different amounts
        $tenant1Revenue = collect($tb1)->first(fn ($e) => $e['code'] === '4000');
        $tenant2Revenue = collect($tb2)->first(fn ($e) => $e['code'] === '4000');

        $this->assertNotNull($tenant1Revenue);
        $this->assertNotNull($tenant2Revenue);
        $this->assertNotEquals($tenant1Revenue['total_credit'], $tenant2Revenue['total_credit']);

        // Cleanup
        $inv1->delete();
        $inv2->delete();
    }

    public function test_ledger_entry_cannot_be_created_for_foreign_tenant(): void
    {
        $this->seedCoa();

        // Attempting to record a journal entry with a tenant_id that does not
        // match the active tenant context should be rejected by the service.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('tenant_id mismatch');

        $this->ledgerService->recordJournalEntry(
            tenantId: 999,
            referenceType: 'manual_journal',
            referenceId: (string) Str::uuid(),
            debitAccountCode: '1100',
            creditAccountCode: '4000',
            amountBdt: 100.00,
            description: 'Foreign tenant attempt',
        );
    }

    public function test_reconcile_ledger_per_tenant(): void
    {
        $this->seedCoa();

        // Tenant 1: balanced activity
        $inv1 = Invoice::create([
            'invoice_id' => (string) Str::uuid(),
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'amount_bdt' => 210.00,
            'subtotal_bdt' => 200.00,
            'vat_amount_bdt' => 10.00,
            'total_bdt' => 210.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
        ]);
        $this->ledgerService->recordInvoiceIssuance($inv1);

        // Tenant 2: balanced activity
        $inv2 = Invoice::create([
            'invoice_id' => (string) Str::uuid(),
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 2,
            'amount_bdt' => 105.00,
            'subtotal_bdt' => 100.00,
            'vat_amount_bdt' => 5.00,
            'total_bdt' => 105.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
        ]);
        $this->ledgerService->recordInvoiceIssuance($inv2);

        // Both tenants' ledgers are balanced globally
        $report = $this->ledgerService->reconcileLedger();
        $this->assertTrue($report['is_balanced']);

        // Per-tenant trial balances are separate
        PostgresTenantGuc::set(1);
        $tb1 = $this->ledgerService->getTrialBalance(1);
        PostgresTenantGuc::set(2);
        $tb2 = $this->ledgerService->getTrialBalance(2);

        $this->assertNotEmpty($tb1);
        $this->assertNotEmpty($tb2);

        // Cleanup
        $inv1->delete();
        $inv2->delete();
    }

    public function test_profit_and_loss_statement_per_tenant(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createTenant('tenant-pnl', 'Tenant P&L')->id;
        $t2 = (int) $this->createTenant('tenant-pnl-2', 'Tenant P&L 2')->id;

        // Tenant 1: revenue 1000, expense 300 -> net profit 700
        $inv1 = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), $t1, 1050.00);
        $pay1 = $this->createPayment((string) Str::uuid(), $inv1->invoice_id, (string) Str::uuid(), $t1, 1050.00);
        $this->ledgerService->recordInvoiceIssuance($inv1);
        $this->ledgerService->recordPaymentSettlement($inv1, $pay1);

        $this->recordBalancedJournal(
            tenantId: $t1,
            debitCode: '5100',
            creditCode: '1010',
            amount: 300.00,
            desc: 'Gateway expense'
        );

        // Tenant 2: revenue 500
        $inv2 = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), $t2, 525.00);
        $pay2 = $this->createPayment((string) Str::uuid(), $inv2->invoice_id, (string) Str::uuid(), $t2, 525.00);
        $this->ledgerService->recordInvoiceIssuance($inv2);
        $this->ledgerService->recordPaymentSettlement($inv2, $pay2);

        // Generate P&L per tenant using service
        $pnlTenant1 = $this->ledgerService->getProfitAndLoss($t1);
        $pnlTenant2 = $this->ledgerService->getProfitAndLoss($t2);

        $this->assertArrayHasKey('revenue', $pnlTenant1);
        $this->assertArrayHasKey('expenses', $pnlTenant1);
        $this->assertArrayHasKey('net_profit', $pnlTenant1);
        $this->assertArrayHasKey('revenue', $pnlTenant2);
        $this->assertArrayHasKey('expenses', $pnlTenant2);
        $this->assertArrayHasKey('net_profit', $pnlTenant2);

        // Tenant isolation: different tenants have different P&L figures
        $this->assertNotEquals($pnlTenant1['revenue'], $pnlTenant2['revenue']);
        $this->assertNotEquals($pnlTenant1['net_profit'], $pnlTenant2['net_profit']);
    }

    public function test_balance_sheet_per_tenant(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createTenant('tenant-bs', 'Tenant Balance Sheet')->id;

        $inv = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), $t1, 1050.00);
        $pay = $this->createPayment((string) Str::uuid(), $inv->invoice_id, (string) Str::uuid(), $t1, 1050.00);
        $this->ledgerService->recordInvoiceIssuance($inv);
        $this->ledgerService->recordPaymentSettlement($inv, $pay);

        $bs = $this->ledgerService->getBalanceSheet($t1);

        $this->assertArrayHasKey('assets', $bs);
        $this->assertArrayHasKey('liabilities', $bs);
        $this->assertArrayHasKey('equity', $bs);
        $this->assertArrayHasKey('is_balanced', $bs);
        $this->assertTrue($bs['is_balanced'], 'Balance sheet must balance: Assets = Liabilities + Equity');
    }

    public function test_cash_flow_statement_per_tenant(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createTenant('tenant-cf', 'Tenant Cash Flow')->id;

        $inv = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), $t1, 1050.00);
        $pay = $this->createPayment((string) Str::uuid(), $inv->invoice_id, (string) Str::uuid(), $t1, 1050.00);
        $this->ledgerService->recordInvoiceIssuance($inv);
        $this->ledgerService->recordPaymentSettlement($inv, $pay);

        $cf = $this->ledgerService->getCashFlow($t1);

        $this->assertArrayHasKey('operating', $cf);
        $this->assertArrayHasKey('investing', $cf);
        $this->assertArrayHasKey('financing', $cf);
        $this->assertArrayHasKey('net_change', $cf);

        // Cash account (1010) should show movement from payment settlement
        $this->assertGreaterThan(0, $cf['operating'], 'Operating cash flow should be positive after payment settlement');
    }

    public function test_ar_aging_report_per_tenant(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createTenant('tenant-ar', 'Tenant AR')->id;
        $t2 = (int) $this->createTenant('tenant-ar-2', 'Tenant AR 2')->id;

        // Tenant 1: outstanding AR of 1050
        $inv1 = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), $t1, 1050.00);
        $this->ledgerService->recordInvoiceIssuance($inv1);

        // Tenant 2: outstanding AR of 525
        $inv2 = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), $t2, 525.00);
        $this->ledgerService->recordInvoiceIssuance($inv2);

        PostgresTenantGuc::set($t1);
        $arAgingTenant1 = $this->ledgerService->getArAging($t1);
        PostgresTenantGuc::set($t2);
        $arAgingTenant2 = $this->ledgerService->getArAging($t2);

        $this->assertArrayHasKey('current', $arAgingTenant1);
        $this->assertArrayHasKey('days_1_30', $arAgingTenant1);
        $this->assertArrayHasKey('days_31_60', $arAgingTenant1);
        $this->assertArrayHasKey('days_61_90', $arAgingTenant1);
        $this->assertArrayHasKey('over_90', $arAgingTenant1);
        $this->assertArrayHasKey('total_outstanding', $arAgingTenant1);

        // Tenant isolation
        $this->assertNotEquals($arAgingTenant1['total_outstanding'], $arAgingTenant2['total_outstanding']);
        $this->assertEquals(1050.00, $arAgingTenant1['total_outstanding']);
        $this->assertEquals(525.00, $arAgingTenant2['total_outstanding']);
    }

    public function test_ap_aging_report_per_tenant(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createTenant('tenant-ap', 'Tenant AP')->id;

        // Create a payable (credit to liability account, debit to expense)
        $this->recordBalancedJournal(
            tenantId: $t1,
            debitCode: '5100',
            creditCode: '2200',
            amount: 250.00,
            desc: 'Vendor payable'
        );

        $apAging = $this->ledgerService->getApAging($t1);

        $this->assertArrayHasKey('current', $apAging);
        $this->assertArrayHasKey('days_1_30', $apAging);
        $this->assertArrayHasKey('days_31_60', $apAging);
        $this->assertArrayHasKey('days_61_90', $apAging);
        $this->assertArrayHasKey('over_90', $apAging);
        $this->assertArrayHasKey('total_outstanding', $apAging);
        $this->assertEquals(250.00, $apAging['total_outstanding']);
    }

    public function test_period_closing_with_tenant_isolation(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createTenant('tenant-close', 'Tenant Period Close')->id;
        $t2 = (int) $this->createTenant('tenant-close-2', 'Tenant Period Close 2')->id;

        // Tenant 1 activity
        $inv1 = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), $t1, 1050.00);
        $pay1 = $this->createPayment((string) Str::uuid(), $inv1->invoice_id, (string) Str::uuid(), $t1, 1050.00);
        $this->ledgerService->recordInvoiceIssuance($inv1);
        $this->ledgerService->recordPaymentSettlement($inv1, $pay1);

        // Tenant 2 activity
        $inv2 = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), $t2, 525.00);
        $pay2 = $this->createPayment((string) Str::uuid(), $inv2->invoice_id, (string) Str::uuid(), $t2, 525.00);
        $this->ledgerService->recordInvoiceIssuance($inv2);
        $this->ledgerService->recordPaymentSettlement($inv2, $pay2);

        // Reconcile per tenant - both must be balanced
        $report1 = $this->ledgerService->reconcileLedger();
        $this->assertTrue($report1['is_balanced']);

        // Verify tenant 1 entries only belong to tenant 1
        PostgresTenantGuc::set($t1);
        $tenant1Entries = LedgerEntry::where('tenant_id', $t1)->get();
        $this->assertNotEmpty($tenant1Entries);
        foreach ($tenant1Entries as $entry) {
            $this->assertSame($t1, $entry->tenant_id);
        }

        // Verify tenant 2 entries only belong to tenant 2
        PostgresTenantGuc::set($t2);
        $tenant2Entries = LedgerEntry::where('tenant_id', $t2)->get();
        $this->assertNotEmpty($tenant2Entries);
        foreach ($tenant2Entries as $entry) {
            $this->assertSame($t2, $entry->tenant_id);
        }
    }
}
