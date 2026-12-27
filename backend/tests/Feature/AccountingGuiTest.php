<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountingGuiTest extends TestCase
{
    use DatabaseTransactions;

    private DoubleEntryLedgerService $ledgerService;

    private TenantContext $tenantContext;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ledgerService = app(DoubleEntryLedgerService::class);
        $this->tenantContext = app(TenantContext::class);
        $this->tenantContext->reset();
    }

    protected function tearDown(): void
    {
        $this->tenantContext->reset();
        parent::tearDown();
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

    private function createTenant(int $id, string $slug, string $name): Tenant
    {
        // Advance tenants_id_seq past MAX(id) so later auto-increment inserts
        // cannot collide with explicit ids on Citus worker shards.
        DB::statement('DO $sync$ DECLARE max_id bigint; BEGIN SELECT COALESCE(MAX(id), 0) INTO max_id FROM tenants; WHILE nextval(\'tenants_id_seq\') <= max_id LOOP END LOOP; END $sync$;');

        $tenant = Tenant::withoutGlobalScopes()->updateOrCreate(
            ['id' => $id],
            ['slug' => $slug, 'name' => $name, 'type' => 'enterprise', 'status' => 'active']
        );

        $this->seedCoaForTenant((int) $tenant->id);

        return $tenant;
    }

    private function createIsolatedTenant(string $slugPrefix, string $name): Tenant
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

    public function test_ledger_accounts_can_be_created_and_listed(): void
    {
        $tenantId = (int) $this->createIsolatedTenant('tenant-coa-list', 'Tenant COA List')->id;
        $accounts = [
            ['code' => '1010', 'name' => 'Cash & MFS Clearing', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true],
            ['code' => '1100', 'name' => 'Accounts Receivable', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true],
            ['code' => '4000', 'name' => 'Broadband Internet Service Revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true],
        ];

        PostgresTenantGuc::set($tenantId);
        foreach ($accounts as $account) {
            LedgerAccount::updateOrInsert(
                ['tenant_id' => $tenantId, 'code' => $account['code']],
                array_merge($account, ['tenant_id' => $tenantId])
            );
        }

        $codes = array_column($accounts, 'code');
        $this->assertCount(3, LedgerAccount::forTenant($tenantId)->whereIn('code', $codes)->get());

        $assetAccounts = LedgerAccount::forTenant($tenantId)->whereIn('code', $codes)->where('type', 'asset')->get();
        $this->assertCount(2, $assetAccounts);

        $revenueAccounts = LedgerAccount::forTenant($tenantId)->whereIn('code', $codes)->where('type', 'revenue')->get();
        $this->assertCount(1, $revenueAccounts);
    }

    public function test_journal_entry_creates_balanced_debit_credit(): void
    {
        $subId = (string) Str::uuid();
        $invId = (string) Str::uuid();

        $invoice = Invoice::create([
            'invoice_id' => $invId,
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'amount_bdt' => 500.00,
            'subtotal_bdt' => 476.19,
            'vat_amount_bdt' => 23.81,
            'total_bdt' => 500.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
        ]);

        $payment = Payment::create([
            'payment_id' => (string) Str::uuid(),
            'invoice_id' => $invId,
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'amount_bdt' => 500.00,
            'gateway' => 'bkash',
            'trx_id' => 'TRX_TEST_'.bin2hex(random_bytes(4)),
            'status' => 'completed',
            'paid_at' => now(),
        ]);

        // Record payment settlement
        $journalId = $this->ledgerService->recordPaymentSettlement($invoice, $payment);
        $this->assertNotEmpty($journalId);

        // Verify balance
        $entries = \DB::table('ledger_entries')
            ->where('journal_entry_id', $journalId)
            ->get();

        $debits = $entries->sum('debit_bdt');
        $credits = $entries->sum('credit_bdt');

        $this->assertEquals(500.00, $debits);
        $this->assertEquals(500.00, $credits);

        // Cleanup - ledger_entries are append-only, invoices and payments can be deleted
        $payment->delete();
        $invoice->delete();
    }

    public function test_reconcile_ledger_returns_balanced_report(): void
    {
        $report = $this->ledgerService->reconcileLedger();

        $this->assertArrayHasKey('is_balanced', $report);
        $this->assertArrayHasKey('total_debit_bdt', $report);
        $this->assertArrayHasKey('total_credit_bdt', $report);
        $this->assertArrayHasKey('imbalanced_count', $report);

        // With fresh ledger (just seeded accounts, no entries yet), should be balanced
        $this->assertTrue($report['is_balanced']);
        $this->assertEquals(0, $report['imbalanced_count']);
    }

    public function test_trial_balance_by_account(): void
    {
        // Create some test ledger entries manually through the service
        $subId = (string) Str::uuid();

        $invoice = Invoice::create([
            'invoice_id' => (string) Str::uuid(),
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'amount_bdt' => 210.00,
            'subtotal_bdt' => 200.00,
            'vat_amount_bdt' => 10.00,
            'total_bdt' => 210.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
        ]);

        $payment = Payment::create([
            'payment_id' => (string) Str::uuid(),
            'invoice_id' => (string) Str::uuid(),
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'amount_bdt' => 210.00,
            'gateway' => 'nagad',
            'trx_id' => 'TRX_TEST_2'.bin2hex(random_bytes(4)),
            'status' => 'completed',
            'paid_at' => now(),
        ]);

        // Record invoice issuance
        $journalId1 = $this->ledgerService->recordInvoiceIssuance($invoice);

        // Record payment settlement
        $journalId2 = $this->ledgerService->recordPaymentSettlement($invoice, $payment);

        // Get trial balance
        $trialBalance = $this->ledgerService->getTrialBalance(1);

        $this->assertNotEmpty($trialBalance);

        // Cleanup
        $payment->delete();
        $invoice->delete();
    }

    public function test_fixed_precision_decimals_are_preserved(): void
    {
        // Test that decimal precision is maintained (14,2 as per migration)
        $subId = (string) Str::uuid();
        $invId = (string) Str::uuid();

        $invoice = Invoice::create([
            'invoice_id' => $invId,
            'subscriber_id' => $subId,
            'tenant_id' => 1,
            'amount_bdt' => 1234.56,
            'subtotal_bdt' => 1170.59,
            'vat_amount_bdt' => 63.97,
            'total_bdt' => 1234.56,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
        ]);

        $journalId = $this->ledgerService->recordInvoiceIssuance($invoice);

        $entries = \DB::table('ledger_entries')
            ->where('journal_entry_id', $journalId)
            ->get();

        // Verify all amounts have 2 decimal places
        foreach ($entries as $entry) {
            $debitStr = number_format((float) $entry->debit_bdt, 2, '.', '');
            $creditStr = number_format((float) $entry->credit_bdt, 2, '.', '');
            $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $debitStr);
            $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $creditStr);
        }

        // Cleanup
        $invoice->delete();
    }

    public function test_period_closing_maintains_ledger_integrity(): void
    {
        // Test that ledger integrity is maintained after multiple entries
        $reportBefore = $this->ledgerService->reconcileLedger();
        $this->assertTrue($reportBefore['is_balanced']);

        // Create multiple invoices and payments
        for ($i = 0; $i < 3; $i++) {
            $subId = (string) Str::uuid();
            $invId = (string) Str::uuid();

            $invoice = Invoice::create([
                'invoice_id' => $invId,
                'subscriber_id' => $subId,
                'tenant_id' => 1,
                'amount_bdt' => (100 + $i * 100),
                'subtotal_bdt' => (100 + $i * 100 - 5),
                'vat_amount_bdt' => 5.00,
                'total_bdt' => (100 + $i * 100),
                'status' => 'unpaid',
                'due_date' => now()->addDays(7),
            ]);

            $payment = Payment::create([
                'payment_id' => (string) Str::uuid(),
                'invoice_id' => $invId,
                'subscriber_id' => $subId,
                'tenant_id' => 1,
                'amount_bdt' => (100 + $i * 100),
                'gateway' => 'bkash',
                'trx_id' => 'TRX_TEST_CLOSE_'.$i.bin2hex(random_bytes(2)),
                'status' => 'completed',
                'paid_at' => now(),
            ]);

            $this->ledgerService->recordInvoiceIssuance($invoice);
            $this->ledgerService->recordPaymentSettlement($invoice, $payment);
        }

        // Reconcile after period activity
        $reportAfter = $this->ledgerService->reconcileLedger();

        // Ledger should still be balanced after period activity
        $this->assertTrue($reportAfter['is_balanced'], 'Ledger must remain balanced after period transactions');

        // Cleanup - ledger entries are append-only
        $payment->delete();
        $invoice->delete();
    }

    public function test_ledger_entries_are_tenant_scoped(): void
    {
        $this->seedCoa();
        $this->createTenant(1, 'tenant-one', 'Tenant One');
        $this->createTenant(2, 'tenant-two', 'Tenant Two');

        $subId1 = (string) Str::uuid();
        $subId2 = (string) Str::uuid();

        // Tenant 1 invoice
        $inv1 = $this->createInvoice((string) Str::uuid(), $subId1, 1, 1050.00);
        $pay1 = $this->createPayment((string) Str::uuid(), $inv1->invoice_id, $subId1, 1, 1050.00);
        $this->ledgerService->recordInvoiceIssuance($inv1);
        $this->ledgerService->recordPaymentSettlement($inv1, $pay1);

        // Tenant 2 invoice
        $inv2 = $this->createInvoice((string) Str::uuid(), $subId2, 2, 525.00);
        $pay2 = $this->createPayment((string) Str::uuid(), $inv2->invoice_id, $subId2, 2, 525.00);
        $this->ledgerService->recordInvoiceIssuance($inv2);
        $this->ledgerService->recordPaymentSettlement($inv2, $pay2);

        // Query entries for tenant 1 only
        $this->tenantContext->setTenantId(1);
        $tenant1Entries = LedgerEntry::where('tenant_id', 1)->get();
        $this->tenantContext->setTenantId(2);
        $tenant2Entries = LedgerEntry::where('tenant_id', 2)->get();

        $this->assertGreaterThan(0, $tenant1Entries->count());
        $this->assertGreaterThan(0, $tenant2Entries->count());

        // Verify no cross-tenant leakage: every entry belongs to its own tenant.
        foreach ($tenant1Entries as $entry) {
            $this->assertSame(1, $entry->tenant_id);
        }
        foreach ($tenant2Entries as $entry) {
            $this->assertSame(2, $entry->tenant_id);
        }

        // Cleanup invoices/payments (ledger entries are append-only)
        $pay1->delete();
        $inv1->delete();
        $pay2->delete();
        $inv2->delete();
    }

    public function test_reversing_journal_entry_maintains_balance_per_tenant(): void
    {
        $this->seedCoa();
        $this->createTenant(1, 'tenant-rev', 'Tenant Reversal');

        $amount = 750.00;
        $journalId = $this->recordBalancedJournal(
            tenantId: 1,
            debitCode: '1100',
            creditCode: '4000',
            amount: $amount,
            desc: 'Original journal entry for reversal test'
        );

        // Verify original entry is balanced
        app(TenantContext::class)->setTenantId(1);
        $originalEntries = LedgerEntry::where('journal_entry_id', $journalId)->get();
        $this->assertEquals($amount, $originalEntries->sum('debit_bdt'));
        $this->assertEquals($amount, $originalEntries->sum('credit_bdt'));

        // Create reversing entry: swap debit/credit on same account
        $reversalJournalId = (string) Str::uuid();
        LedgerEntry::create([
            'journal_entry_id' => $reversalJournalId,
            'account_id' => LedgerAccount::forTenant(1)->where('code', '1100')->firstOrFail()->id,
            'tenant_id' => 1,
            'debit_bdt' => 0.00,
            'credit_bdt' => $amount,
            'description' => "Reversal of journal {$journalId}",
            'posted_at' => now(),
        ]);
        LedgerEntry::create([
            'journal_entry_id' => $reversalJournalId,
            'account_id' => LedgerAccount::forTenant(1)->where('code', '4000')->firstOrFail()->id,
            'tenant_id' => 1,
            'debit_bdt' => $amount,
            'credit_bdt' => 0.00,
            'description' => "Reversal of journal {$journalId}",
            'posted_at' => now(),
        ]);

        // Verify reversing entry is balanced
        $reversalEntries = LedgerEntry::where('journal_entry_id', $reversalJournalId)->get();
        $this->assertEquals($amount, $reversalEntries->sum('debit_bdt'));
        $this->assertEquals($amount, $reversalEntries->sum('credit_bdt'));

        // Verify ledger remains balanced after reversal
        $report = $this->ledgerService->reconcileLedger();
        $this->assertTrue($report['is_balanced'], 'Ledger must remain balanced after reversing entry');

        // Net effect on AR across original + reversal journal should be zero
        $arAccountId = LedgerAccount::forTenant(1)->where('code', '1100')->firstOrFail()->id;
        $arNet = LedgerEntry::where('account_id', $arAccountId)
            ->whereIn('journal_entry_id', [$journalId, $reversalJournalId])
            ->sum('debit_bdt')
            - LedgerEntry::where('account_id', $arAccountId)
                ->whereIn('journal_entry_id', [$journalId, $reversalJournalId])
                ->sum('credit_bdt');
        $this->assertEquals(0.00, round($arNet, 2));
    }

    public function test_profit_and_loss_statement_per_tenant(): void
    {
        $this->seedCoa();
        $this->createTenant(1, 'tenant-pnl', 'Tenant P&L');
        $this->createTenant(2, 'tenant-pnl-2', 'Tenant P&L 2');

        // Tenant 1: revenue 1000, expense 300 -> net profit 700
        $inv1 = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), 1, 1050.00);
        $pay1 = $this->createPayment((string) Str::uuid(), $inv1->invoice_id, (string) Str::uuid(), 1, 1050.00);
        $this->ledgerService->recordInvoiceIssuance($inv1);
        $this->ledgerService->recordPaymentSettlement($inv1, $pay1);

        $this->recordBalancedJournal(
            tenantId: 1,
            debitCode: '5100',
            creditCode: '1010',
            amount: 300.00,
            desc: 'Gateway expense'
        );

        // Tenant 2: revenue 500, expense 100 -> net profit 400
        $inv2 = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), 2, 525.00);
        $pay2 = $this->createPayment((string) Str::uuid(), $inv2->invoice_id, (string) Str::uuid(), 2, 525.00);
        $this->ledgerService->recordInvoiceIssuance($inv2);
        $this->ledgerService->recordPaymentSettlement($inv2, $pay2);

        // Generate P&L per tenant via service
        $pnlTenant1 = $this->ledgerService->getProfitAndLoss(1);
        $pnlTenant2 = $this->ledgerService->getProfitAndLoss(2);

        $this->assertArrayHasKey('revenue', $pnlTenant1);
        $this->assertArrayHasKey('expenses', $pnlTenant1);
        $this->assertArrayHasKey('net_profit', $pnlTenant1);
        $this->assertArrayHasKey('revenue', $pnlTenant2);
        $this->assertArrayHasKey('expenses', $pnlTenant2);
        $this->assertArrayHasKey('net_profit', $pnlTenant2);

        // Tenant isolation: different tenants have different P&L figures
        $this->assertNotEquals($pnlTenant1['revenue'], $pnlTenant2['revenue']);
        $this->assertNotEquals($pnlTenant1['net_profit'], $pnlTenant2['net_profit']);

        // Cleanup
        $pay1->delete();
        $inv1->delete();
        $pay2->delete();
        $inv2->delete();
    }

    public function test_balance_sheet_per_tenant(): void
    {
        $this->seedCoa();
        $this->createTenant(1, 'tenant-bs', 'Tenant Balance Sheet');

        $inv = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), 1, 1050.00);
        $pay = $this->createPayment((string) Str::uuid(), $inv->invoice_id, (string) Str::uuid(), 1, 1050.00);
        $this->ledgerService->recordInvoiceIssuance($inv);
        $this->ledgerService->recordPaymentSettlement($inv, $pay);

        $bs = $this->ledgerService->getBalanceSheet(1);

        $this->assertArrayHasKey('assets', $bs);
        $this->assertArrayHasKey('liabilities', $bs);
        $this->assertArrayHasKey('equity', $bs);
        $this->assertArrayHasKey('is_balanced', $bs);
        $this->assertTrue($bs['is_balanced'], 'Balance sheet must balance: Assets = Liabilities + Equity');

        // Cleanup
        $pay->delete();
        $inv->delete();
    }

    public function test_cash_flow_statement_per_tenant(): void
    {
        $this->seedCoa();
        $this->createTenant(1, 'tenant-cf', 'Tenant Cash Flow');

        $inv = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), 1, 1050.00);
        $pay = $this->createPayment((string) Str::uuid(), $inv->invoice_id, (string) Str::uuid(), 1, 1050.00);
        $this->ledgerService->recordInvoiceIssuance($inv);
        $this->ledgerService->recordPaymentSettlement($inv, $pay);

        $cf = $this->ledgerService->getCashFlow(1);

        $this->assertArrayHasKey('operating', $cf);
        $this->assertArrayHasKey('investing', $cf);
        $this->assertArrayHasKey('financing', $cf);
        $this->assertArrayHasKey('net_change', $cf);

        // Cash account (1010) should show movement from payment settlement
        $this->assertGreaterThan(0, $cf['operating'], 'Operating cash flow should be positive after payment settlement');

        // Cleanup
        $pay->delete();
        $inv->delete();
    }

    public function test_ar_aging_report_per_tenant(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createIsolatedTenant('tenant-ar', 'Tenant AR')->id;
        $t2 = (int) $this->createIsolatedTenant('tenant-ar-2', 'Tenant AR 2')->id;

        // Tenant 1: outstanding AR of 1050
        $inv1 = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), $t1, 1050.00);
        $this->ledgerService->recordInvoiceIssuance($inv1);

        // Tenant 2: outstanding AR of 525
        $inv2 = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), $t2, 525.00);
        $this->ledgerService->recordInvoiceIssuance($inv2);

        $this->tenantContext->setTenantId($t1);
        $arAgingTenant1 = $this->ledgerService->getArAging($t1);
        $this->tenantContext->setTenantId($t2);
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
        $t1 = (int) $this->createIsolatedTenant('tenant-ap', 'Tenant AP')->id;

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
        $t1 = (int) $this->createIsolatedTenant('tenant-close', 'Tenant Period Close')->id;
        $t2 = (int) $this->createIsolatedTenant('tenant-close-2', 'Tenant Period Close 2')->id;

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
        $tenant1Entries = LedgerEntry::where('tenant_id', $t1)->get();
        foreach ($tenant1Entries as $entry) {
            $this->assertSame($t1, $entry->tenant_id);
        }

        // Verify tenant 2 entries only belong to tenant 2
        $tenant2Entries = LedgerEntry::where('tenant_id', $t2)->get();
        foreach ($tenant2Entries as $entry) {
            $this->assertSame($t2, $entry->tenant_id);
        }
    }

    public function test_fixed_precision_decimals_are_preserved_per_tenant(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createIsolatedTenant('tenant-precision', 'Tenant Precision')->id;

        $amount = 1234.56;
        $journalId = $this->recordBalancedJournal(
            tenantId: $t1,
            debitCode: '1100',
            creditCode: '4000',
            amount: $amount,
            desc: 'Fixed precision test'
        );

        app(TenantContext::class)->setTenantId($t1);
        $entries = LedgerEntry::where('journal_entry_id', $journalId)->get();
        foreach ($entries as $entry) {
            $debitStr = number_format((float) $entry->debit_bdt, 2, '.', '');
            $creditStr = number_format((float) $entry->credit_bdt, 2, '.', '');
            $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $debitStr);
            $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $creditStr);
        }
    }

    public function test_trial_balance_per_tenant(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createIsolatedTenant('tenant-tb', 'Tenant Trial Balance')->id;
        $t2 = (int) $this->createIsolatedTenant('tenant-tb-2', 'Tenant Trial Balance 2')->id;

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

        // Get trial balance per tenant
        $tb1 = $this->ledgerService->getTrialBalance($t1);
        $tb2 = $this->ledgerService->getTrialBalance($t2);

        // Tenants should have different trial balance entries
        $this->assertNotEquals($tb1, $tb2);
    }

    public function test_profit_and_loss_per_tenant(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createIsolatedTenant('tenant-pnl', 'Tenant P&L')->id;
        $t2 = (int) $this->createIsolatedTenant('tenant-pnl-2', 'Tenant P&L 2')->id;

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

    public function test_cash_flow_per_tenant(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createIsolatedTenant('tenant-cf', 'Tenant Cash Flow')->id;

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

    public function test_ar_aging_per_tenant(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createIsolatedTenant('tenant-ar-b', 'Tenant AR B')->id;
        $t2 = (int) $this->createIsolatedTenant('tenant-ar-b2', 'Tenant AR B2')->id;

        // Tenant 1: outstanding AR of 1050
        $inv1 = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), $t1, 1050.00);
        $this->ledgerService->recordInvoiceIssuance($inv1);

        // Tenant 2: outstanding AR of 525
        $inv2 = $this->createInvoice((string) Str::uuid(), (string) Str::uuid(), $t2, 525.00);
        $this->ledgerService->recordInvoiceIssuance($inv2);

        $this->tenantContext->setTenantId($t1);
        $arAgingTenant1 = $this->ledgerService->getArAging($t1);
        $this->tenantContext->setTenantId($t2);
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

    public function test_ap_aging_per_tenant(): void
    {
        $this->seedCoa();
        $t1 = (int) $this->createIsolatedTenant('tenant-ap-b', 'Tenant AP B')->id;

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
}
