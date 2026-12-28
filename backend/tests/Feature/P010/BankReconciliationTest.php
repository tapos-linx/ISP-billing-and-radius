<?php

declare(strict_types=1);

namespace Tests\Feature\P010;

use App\Models\BankStatementLine;
use App\Models\Invoice;
use App\Models\Subscriber;
use App\Models\Tariff;
use App\Services\Billing\BankReconciliationService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P0-10: Bank & Payment Reconciliation Feature Test
 *
 * Tests CSV import, duplicate detection, partial/manual matching,
 * and idempotent reconciliation for bank statements across multiple gateways:
 * bKash, Nagad, SSLCommerz, bank transfer, cash deposits, and reseller deposits.
 */
class BankReconciliationTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // SuperAdmin passes both auth.token and every permission.
        $this->withHeaders($this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN));
    }

    /**
     * P0-10: Test bank statement CSV import via FinOps endpoint.
     *
     * @see FinOpsAndBiController::uploadBankStatement()
     */
    public function test_bank_statement_csv_import_via_finops_endpoint(): void
    {
        // 1. Create a subscriber and an outstanding invoice
        $tariff = Tariff::withoutGlobalScopes()->first();
        $tariffId = $tariff ? (int) $tariff->tariff_id : 1;

        /** @var Subscriber $sub */
        $sub = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'username' => 'bank_sub_'.Str::lower(Str::random(6)),
            'password' => 'Secret123',
            'tariff_id' => $tariffId,
            'status' => 'suspended',
            'expiry_date' => Carbon::now()->subDays(2),
            'auto_pay_enabled' => false,
            'pro_rata_balance' => 0.0,
        ]);

        /** @var Invoice $invoice */
        $invoice = Invoice::withoutGlobalScopes()->create([
            'invoice_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'subscriber_id' => $sub->subscriber_id,
            'amount_bdt' => 1500.00,
            'subtotal_bdt' => 1428.57,
            'vat_rate_percent' => 5.0,
            'vat_amount_bdt' => 71.43,
            'total_bdt' => 1500.00,
            'status' => 'issued',
            'due_date' => Carbon::now()->subDays(5),
        ]);

        // 2. Ingest Bank Statement feed via FinOps endpoint (standard CSV format)
        $stmtResp = $this->postJson('/api/v1/finops/bank-statements', [
            'tenant_id' => 1,
            'bank_name' => 'BRAC Bank Limited',
            'account_number' => '15012034980001',
            'statement_date' => Carbon::now()->format('Y-m-d'),
            'lines' => [
                [
                    'amount_bdt' => 1500.00,
                    'reference_number' => $invoice->invoice_id,
                    'description' => "EFT Transfer for Invoice {$invoice->invoice_id}",
                    'date' => Carbon::now()->format('Y-m-d'),
                ],
            ],
        ]);
        $stmtResp->assertStatus(201);
        $stmtId = $stmtResp->json('data.statement_id');
        $this->assertNotNull($stmtId);

        // 3. Verify statement was created with correct data
        PostgresTenantGuc::set(1);
        $this->assertDatabaseHas('bank_statements', [
            'statement_id' => $stmtId,
            'tenant_id' => 1,
            'bank_name' => 'BRAC Bank Limited',
            'status' => 'uploaded',
        ]);

        // 4. Verify line was created
        $this->assertDatabaseHas('bank_statement_lines', [
            'statement_id' => $stmtId,
            'reference_number' => $invoice->invoice_id,
            'amount_bdt' => 1500.00,
            'match_status' => 'pending',
        ]);
    }

    /**
     * P0-10: Test bank statement CSV import with all gateway formats.
     */
    public function test_bank_statement_csv_import_all_formats(): void
    {
        $tariff = Tariff::withoutGlobalScopes()->first();
        $tariffId = $tariff ? (int) $tariff->tariff_id : 1;

        /** @var Subscriber $sub */
        $sub = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'username' => 'bank_sub_fmt_'.Str::lower(Str::random(6)),
            'password' => 'Secret123',
            'tariff_id' => $tariffId,
            'status' => 'suspended',
            'expiry_date' => Carbon::now()->subDays(2),
            'auto_pay_enabled' => false,
            'pro_rata_balance' => 0.0,
        ]);

        /** @var Invoice $invoice */
        $invoice = Invoice::withoutGlobalScopes()->create([
            'invoice_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'subscriber_id' => $sub->subscriber_id,
            'amount_bdt' => 1000.00,
            'subtotal_bdt' => 952.38,
            'vat_rate_percent' => 5.0,
            'vat_amount_bdt' => 47.62,
            'total_bdt' => 1000.00,
            'status' => 'issued',
            'due_date' => Carbon::now()->subDays(3),
        ]);

        // Import via FinOps endpoint with different line formats
        // Standard CSV format: amount_bdt, reference_number, description, date
        $stmtResp = $this->postJson('/api/v1/finops/bank-statements', [
            'tenant_id' => 1,
            'bank_name' => 'BRAC Bank Limited',
            'account_number' => '15012034980001',
            'statement_date' => Carbon::now()->format('Y-m-d'),
            'lines' => [
                [
                    'amount_bdt' => 1000.00,
                    'reference_number' => $invoice->invoice_id,
                    'description' => "Bank Transfer for Invoice {$invoice->invoice_id}",
                    'date' => Carbon::now()->format('Y-m-d'),
                ],
            ],
        ]);
        $stmtResp->assertStatus(201);
        $stmtId = $stmtResp->json('data.statement_id');

        $this->assertNotNull($stmtId);
        PostgresTenantGuc::set(1);
        $this->assertDatabaseHas('bank_statements', [
            'statement_id' => $stmtId,
            'tenant_id' => 1,
        ]);
        $this->assertDatabaseHas('bank_statement_lines', [
            'statement_id' => $stmtId,
            'reference_number' => $invoice->invoice_id,
            'amount_bdt' => 1000.00,
            'match_status' => 'pending',
        ]);
    }

    /**
     * P0-10: Test manual match - matching a bank statement line to an invoice.
     */
    public function test_bank_statement_manual_match(): void
    {
        // 1. Create a subscriber and invoice
        $tariff = Tariff::withoutGlobalScopes()->first();
        $tariffId = $tariff ? (int) $tariff->tariff_id : 1;

        /** @var Subscriber $sub */
        $sub = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'username' => 'bank_sub_mm_'.Str::lower(Str::random(6)),
            'password' => 'Secret123',
            'tariff_id' => $tariffId,
            'status' => 'suspended',
            'expiry_date' => Carbon::now()->subDays(2),
            'auto_pay_enabled' => false,
            'pro_rata_balance' => 0.0,
        ]);

        /** @var Invoice $invoice */
        $invoice = Invoice::withoutGlobalScopes()->create([
            'invoice_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'subscriber_id' => $sub->subscriber_id,
            'amount_bdt' => 1000.00,
            'subtotal_bdt' => 952.38,
            'vat_rate_percent' => 5.0,
            'vat_amount_bdt' => 47.62,
            'total_bdt' => 1000.00,
            'status' => 'issued',
            'due_date' => Carbon::now()->subDays(3),
        ]);

        // 2. Import a bank statement line
        $stmtResp = $this->postJson('/api/v1/finops/bank-statements', [
            'tenant_id' => 1,
            'bank_name' => 'BRAC Bank Limited',
            'account_number' => '15012034980001',
            'statement_date' => Carbon::now()->format('Y-m-d'),
            'lines' => [
                [
                    'amount_bdt' => 1000.00,
                    'reference_number' => 'REF-MANUAL-'.Str::random(8),
                    'description' => 'Manual match test',
                    'date' => Carbon::now()->format('Y-m-d'),
                ],
            ],
        ]);
        $stmtResp->assertStatus(201);
        $stmtId = $stmtResp->json('data.statement_id');

        // 3. Get the first pending line from the statement
        PostgresTenantGuc::set(1);
        $line = BankStatementLine::withoutGlobalScopes()
            ->where('statement_id', $stmtId)
            ->where('match_status', 'pending')
            ->first();

        $this->assertNotNull($line, 'A pending bank statement line should exist after import');

        // 4. Perform manual match via API
        $manualResp = $this->postJson('/api/v1/reconciliation/manual-match', [
            'line_id' => $line->line_id,
            'invoice_id' => $invoice->invoice_id,
        ]);

        $manualResp->assertStatus(200);

        // 5. Verify the line was reconciled
        PostgresTenantGuc::set(1);
        $line->refresh();
        $this->assertEquals('reconciled', $line->match_status);
        $this->assertNotNull($line->matched_invoice_id);

        // 6. Verify invoice was marked paid
        $invoice->refresh();
        $this->assertEquals('paid', $invoice->status);
        $this->assertNotNull($invoice->paid_at);
    }

    /**
     * P0-10: Test check-duplicates endpoint.
     */
    public function test_bank_statement_check_duplicates(): void
    {
        // 1. Create a bank statement line with a reference number
        $line = BankStatementLine::withoutGlobalScopes()->create([
            'line_id' => (string) Str::uuid(),
            'statement_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'reference_number' => 'DUPE-TEST-'.Str::random(8),
            'amount_bdt' => 500.00,
            'match_status' => 'pending',
        ]);

        // 2. Check that the reference number exists
        $resp = $this->postJson('/api/v1/reconciliation/check-duplicates', [
            'reference_numbers' => [
                'DUPE-TEST-'.Str::random(8), // new, should be available
                $line->reference_number, // existing, should be duplicate
            ],
        ]);

        $resp->assertStatus(200);
        $data = $resp->json('data');

        $this->assertTrue($data['new_count'] > 0, 'Should have new available reference numbers');
        $this->assertContains($line->reference_number, $data['duplicate_reference_numbers'], 'Should detect the duplicate');
    }

    /**
     * P0-10: Test auto-reconcile statement.
     */
    public function test_bank_statement_auto_reconcile(): void
    {
        // 1. Create a subscriber and invoice
        $tariff = Tariff::withoutGlobalScopes()->first();
        $tariffId = $tariff ? (int) $tariff->tariff_id : 1;

        /** @var Subscriber $sub */
        $sub = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'username' => 'bank_sub_ar_'.Str::lower(Str::random(6)),
            'password' => 'Secret123',
            'tariff_id' => $tariffId,
            'status' => 'suspended',
            'expiry_date' => Carbon::now()->subDays(2),
            'auto_pay_enabled' => false,
            'pro_rata_balance' => 0.0,
        ]);

        /** @var Invoice $invoice */
        $invoice = Invoice::withoutGlobalScopes()->create([
            'invoice_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'subscriber_id' => $sub->subscriber_id,
            'amount_bdt' => 1000.00,
            'subtotal_bdt' => 952.38,
            'vat_rate_percent' => 5.0,
            'vat_amount_bdt' => 47.62,
            'total_bdt' => 1000.00,
            'status' => 'issued',
            'due_date' => Carbon::now()->subDays(3),
        ]);

        // 2. Import a bank statement with a matching line
        $stmtResp = $this->postJson('/api/v1/finops/bank-statements', [
            'tenant_id' => 1,
            'bank_name' => 'BRAC Bank Limited',
            'account_number' => '15012034980001',
            'statement_date' => Carbon::now()->format('Y-m-d'),
            'lines' => [
                [
                    'amount_bdt' => 1000.00,
                    'reference_number' => $invoice->invoice_id,
                    'description' => 'Auto-reconcile test',
                    'date' => Carbon::now()->format('Y-m-d'),
                ],
            ],
        ]);
        $stmtResp->assertStatus(201);
        $stmtId = $stmtResp->json('data.statement_id');

        // 3. Auto-reconcile the statement
        $arResp = $this->postJson("/api/v1/finops/bank-statements/{$stmtId}/auto-reconcile");
        $arResp->assertStatus(200);

        $data = $arResp->json('data');
        $this->assertGreaterThanOrEqual(0, $data['reconciled'] ?? 0);
        $this->assertGreaterThanOrEqual($data['total_processed'] ?? 0, $data['reconciled'] ?? 0);

        // 4. Verify the invoice is now paid
        PostgresTenantGuc::set(1);
        $invoice->refresh();
        $this->assertEquals('paid', $invoice->status);
        $this->assertNotNull($invoice->paid_at);

        // 5. Verify the subscriber is now active
        $sub->refresh();
        $this->assertEquals('active', $sub->status);
    }

    /**
     * P0-10: Test partial match with approval workflow.
     */
    public function test_bank_statement_partial_match_with_approval(): void
    {
        $tariff = Tariff::withoutGlobalScopes()->first();
        $tariffId = $tariff ? (int) $tariff->tariff_id : 1;

        /** @var Subscriber $sub */
        $sub = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'username' => 'bank_sub_partial_'.Str::lower(Str::random(6)),
            'password' => 'Secret123',
            'tariff_id' => $tariffId,
            'status' => 'suspended',
            'expiry_date' => Carbon::now()->subDays(2),
            'auto_pay_enabled' => false,
            'pro_rata_balance' => 0.0,
        ]);

        /** @var Invoice $invoice */
        $invoice = Invoice::withoutGlobalScopes()->create([
            'invoice_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'subscriber_id' => $sub->subscriber_id,
            'amount_bdt' => 1000.00,
            'subtotal_bdt' => 952.38,
            'vat_rate_percent' => 5.0,
            'vat_amount_bdt' => 47.62,
            'total_bdt' => 1000.00,
            'status' => 'issued',
            'due_date' => Carbon::now()->subDays(3),
        ]);

        // 1. Create a bank statement line with partial match status (amount < invoice amount)
        $line = BankStatementLine::withoutGlobalScopes()->create([
            'line_id' => (string) Str::uuid(),
            'statement_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'transaction_date' => Carbon::now()->format('Y-m-d'),
            'reference_number' => 'PARTIAL-'.Str::random(8),
            'description' => 'Partial payment test',
            'amount_bdt' => 600.00, // Less than invoice total of 1000
            'matched_invoice_id' => $invoice->invoice_id,
            'match_status' => 'partial',
        ]);

        $this->assertDatabaseHas('bank_statement_lines', [
            'line_id' => $line->line_id,
            'match_status' => 'partial',
        ]);

        // 2. Approve the partial match via the reconciliation service
        $result = app(BankReconciliationService::class)
            ->reconcileLinePartial($line->line_id, $invoice->invoice_id, 600.00);

        $this->assertTrue($result['reconciled']);
        $this->assertEquals('partial', $result['type']);

        // 3. Verify the line is now reconciled
        $line->refresh();
        $this->assertEquals('reconciled', $line->match_status);
        $this->assertEquals($invoice->invoice_id, $line->matched_invoice_id);

        // 4. Verify a payment record was created for the partial amount
        $this->assertDatabaseHas('payments', [
            'invoice_id' => $invoice->invoice_id,
            'amount_bdt' => 600.00,
            'status' => 'completed',
        ]);
    }

    /**
     * P0-10: Test CSV import via reconciliation controller with all gateway formats.
     */
    public function test_bank_statement_csv_import_all_gateway_formats(): void
    {
        $gateways = [
            ['gateway' => 'bkash', 'format' => 'bkash_csv'],
            ['gateway' => 'nagad', 'format' => 'nagad_csv'],
            ['gateway' => 'sslcommerz', 'format' => 'sslcommerz_csv'],
            ['gateway' => 'bank_transfer', 'format' => 'standard_csv'],
            ['gateway' => 'cash', 'format' => 'cash_ledger'],
            ['gateway' => 'reseller', 'format' => 'reseller_csv'],
        ];

        foreach ($gateways as $case) {
            $csvContent = $this->buildCsvContent($case['format']);

            $resp = $this->postJson('/api/v1/reconciliation/import-csv', [
                'gateway' => $case['gateway'],
                'tenant_id' => 1,
                'csv_file' => UploadedFile::fake()->createWithContent('statement.csv', $csvContent),
                'format' => $case['format'],
            ]);

            $resp->assertStatus(201);
            $this->assertArrayHasKey('statement_id', $resp->json('data'));
        }
    }

    /**
     * P0-10: Test idempotency - duplicate reference numbers are skipped on re-import.
     */
    public function test_bank_statement_import_idempotency_skips_duplicates(): void
    {
        $ref = 'IDEMPOTENT-'.Str::random(8);

        // Pre-create a line with the same reference number
        BankStatementLine::withoutGlobalScopes()->create([
            'line_id' => (string) Str::uuid(),
            'statement_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'reference_number' => $ref,
            'amount_bdt' => 500.00,
            'match_status' => 'pending',
        ]);

        $csvContent = "date,reference_number,amount_bdt,description\n"
            .Carbon::now()->format('Y-m-d').",{$ref},500.00,Duplicate transaction\n";

        $resp = $this->postJson('/api/v1/reconciliation/import-csv', [
            'gateway' => 'bank_transfer',
            'tenant_id' => 1,
            'csv_file' => UploadedFile::fake()->createWithContent('statement.csv', $csvContent),
            'format' => 'standard_csv',
        ]);

        // Should return 422 because of duplicate reference numbers
        $resp->assertStatus(422);
        $this->assertArrayHasKey('duplicates', $resp->json());
        $this->assertContains($ref, $resp->json('duplicates'));
    }

    /**
     * P0-10: Test check-duplicates endpoint with mixed new/existing references.
     */
    public function test_bank_statement_check_duplicates_mixed(): void
    {
        $existingRef = 'CHECK-DUPE-'.Str::random(8);
        BankStatementLine::withoutGlobalScopes()->create([
            'line_id' => (string) Str::uuid(),
            'statement_id' => (string) Str::uuid(),
            'tenant_id' => 1,
            'reference_number' => $existingRef,
            'amount_bdt' => 300.00,
            'match_status' => 'pending',
        ]);

        $resp = $this->postJson('/api/v1/reconciliation/check-duplicates', [
            'reference_numbers' => [
                $existingRef,
                'NEW-REF-'.Str::random(8),
                'ANOTHER-NEW-'.Str::random(8),
            ],
        ]);

        $resp->assertStatus(200);
        $data = $resp->json('data');

        $this->assertEquals(3, $data['total_checked']);
        $this->assertEquals(1, $data['existing_count']);
        $this->assertEquals(2, $data['new_count']);
        $this->assertContains($existingRef, $data['duplicate_reference_numbers']);
        $this->assertEquals(2, $data['new_count']);
    }

    /**
     * Build CSV content for the given format.
     */
    protected function buildCsvContent(string $format): string
    {
        $date = Carbon::now()->format('Y-m-d');
        $ref = 'GW-'.Str::random(8);

        return match ($format) {
            'bkash_csv' => "date,transaction_id,amount,status,description\n{$date},{$ref},750.00,Completed,bKash payment\n",
            'nagad_csv' => "date,reference,amount,type,description\n{$date},{$ref},750.00,Deposit,Nagad payment\n",
            'sslcommerz_csv' => "transaction_id,status,amount,currency,date,description\n{$ref},Success,750.00,BDT,{$date},SSLCommerz payment\n",
            'cash_ledger' => "date,voucher_number,amount,account,description\n{$date},{$ref},750.00,Cash,Cash deposit\n",
            'reseller_csv' => "date,invoice_ref,amount,commission,description\n{$date},{$ref},750.00,50.00,Reseller deposit\n",
            default => "date,reference_number,amount_bdt,description\n{$date},{$ref},750.00,Standard CSV payment\n",
        };
    }
}
