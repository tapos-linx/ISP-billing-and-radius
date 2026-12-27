<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FundTransfer;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\ResellerWallet;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P2-01: Reseller Fund Transfer Feature Tests
 *
 * Tests the maker-checker fund transfer workflow with idempotency and ledger integration.
 */
class FundTransferFeatureTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    protected ResellerWallet $wallet1;

    protected ResellerWallet $wallet2;

    protected function setUp(): void
    {
        parent::setUp();

        // SuperAdmin passes both auth.token and every permission middleware.
        $this->withHeaders($this->apiAuthHeaders());

        // Ensure test reseller wallets and accounts exist
        $this->setupTestData();
    }

    /**
     * Set up test reseller wallets and ledger accounts.
     */
    protected function setupTestData(): void
    {
        $this->wallet1 = ResellerWallet::withoutGlobalScopes()->create([
            'tenant_id' => 1,
            'reseller_id' => random_int(100000, 999999),
            'wallet_id' => (string) Str::uuid(),
            'balance_bdt' => 10000.00,
            'credit_limit_bdt' => 5000.00,
            'commission_rate_pct' => 15.0,
            'status' => 'active',
        ]);

        $this->wallet2 = ResellerWallet::withoutGlobalScopes()->create([
            'tenant_id' => 1,
            'reseller_id' => random_int(100000, 999999),
            'wallet_id' => (string) Str::uuid(),
            'balance_bdt' => 5000.00,
            'credit_limit_bdt' => 2000.00,
            'commission_rate_pct' => 10.0,
            'status' => 'active',
        ]);

        // Ensure ledger accounts exist
        if (! LedgerAccount::where('code', '1010')->exists()) {
            LedgerAccount::create([
                'code' => '1010',
                'name' => 'Cash & MFS Clearing',
                'type' => 'asset',
                'normal_balance' => 'debit',
                'is_active' => true,
            ]);
        }
    }

    /**
     * Test: Maker can initiate a fund transfer.
     */
    public function test_maker_can_initiate_fund_transfer(): void
    {
        $ref = 'FT-'.Str::random(10);

        $response = $this->postJson('/api/v1/reseller/fund-transfers', [
            'from_wallet_id' => $this->wallet1->wallet_id,
            'to_wallet_id' => $this->wallet2->wallet_id,
            'amount_bdt' => 2500.00,
            'reference_id' => $ref,
            'description' => 'Test fund transfer',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.amount_bdt', 2500)
            ->assertJsonPath('data.from_wallet_id', $this->wallet1->wallet_id)
            ->assertJsonPath('data.to_wallet_id', $this->wallet2->wallet_id)
            ->assertJsonPath('data.reference_id', $ref)
            ->assertJsonPath('data.description', 'Test fund transfer');
    }

    /**
     * Test: Checker can approve a pending fund transfer.
     */
    public function test_checker_can_approve_fund_transfer(): void
    {
        $transfer = $this->createInitiatedTransfer();

        $response = $this->postJson("/api/v1/reseller/fund-transfers/{$transfer->transfer_id}/approve");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.status', 'approved');

        PostgresTenantGuc::set(1);
        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);
    }

    /**
     * Test: Checker can reject a pending fund transfer.
     */
    public function test_checker_can_reject_fund_transfer(): void
    {
        $transfer = $this->createInitiatedTransfer();

        $response = $this->postJson("/api/v1/reseller/fund-transfers/{$transfer->transfer_id}/reject");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.status', 'rejected');

        PostgresTenantGuc::set(1);
        $transfer->refresh();
        $this->assertEquals('rejected', $transfer->status);
    }

    /**
     * Test: Idempotency - duplicate reference_id should be rejected.
     */
    public function test_idempotency_duplicate_reference_rejected(): void
    {
        $ref = 'FT-IDEMPOTENCY-'.Str::random(8);

        $first = $this->postJson('/api/v1/reseller/fund-transfers', [
            'from_wallet_id' => $this->wallet1->wallet_id,
            'to_wallet_id' => $this->wallet2->wallet_id,
            'amount_bdt' => 1000.00,
            'reference_id' => $ref,
            'description' => 'Idempotency test',
        ]);
        $first->assertStatus(201);

        $response = $this->postJson('/api/v1/reseller/fund-transfers', [
            'from_wallet_id' => $this->wallet1->wallet_id,
            'to_wallet_id' => $this->wallet2->wallet_id,
            'amount_bdt' => 1000.00,
            'reference_id' => $ref,
            'description' => 'Idempotency test - duplicate',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['reference_id']);
    }

    /**
     * Test: Fund transfer creates ledger entries.
     */
    public function test_fund_transfer_creates_ledger_entries(): void
    {
        $transfer = $this->createInitiatedTransfer();

        $this->postJson("/api/v1/reseller/fund-transfers/{$transfer->transfer_id}/approve")
            ->assertStatus(200);

        app(TenantContext::class)->setTenantId(1);
        $ledgerEntries = LedgerEntry::whereNotNull('journal_entry_id')->get();
        $this->assertGreaterThan(0, $ledgerEntries->count());

        $debitEntries = $ledgerEntries->where('debit_bdt', '>', 0);
        $creditEntries = $ledgerEntries->where('credit_bdt', '>', 0);

        $this->assertGreaterThan(0, $debitEntries->count());
        $this->assertGreaterThan(0, $creditEntries->count());
    }

    /**
     * Test: Get fund transfers for a wallet.
     */
    public function test_get_fund_transfers_for_wallet(): void
    {
        $transfer1 = $this->createInitiatedTransfer();

        $response = $this->getJson("/api/v1/reseller/fund-transfers/wallets/{$this->wallet1->wallet_id}?limit=10");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.transfer_id', $transfer1->transfer_id);
    }

    /**
     * Test: Insufficient funds rejection.
     */
    public function test_insufficient_funds_rejected(): void
    {
        $wallet = ResellerWallet::withoutGlobalScopes()->create([
            'tenant_id' => 1,
            'reseller_id' => random_int(100000, 999999),
            'wallet_id' => (string) Str::uuid(),
            'balance_bdt' => 10.00,
            'credit_limit_bdt' => 0.00,
            'commission_rate_pct' => 15.0,
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/v1/reseller/fund-transfers', [
            'from_wallet_id' => $wallet->wallet_id,
            'to_wallet_id' => $this->wallet2->wallet_id,
            'amount_bdt' => 1000.00,
            'reference_id' => 'FT-INSUFFICIENT-'.Str::random(8),
            'description' => 'Insufficient funds test',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'Insufficient funds');
    }

    /**
     * Helper: Create an initiated transfer for testing.
     */
    protected function createInitiatedTransfer(): FundTransfer
    {
        $ref = 'FT-'.Str::random(10);

        $response = $this->postJson('/api/v1/reseller/fund-transfers', [
            'from_wallet_id' => $this->wallet1->wallet_id,
            'to_wallet_id' => $this->wallet2->wallet_id,
            'amount_bdt' => 2500.00,
            'reference_id' => $ref,
            'description' => 'Test transfer',
        ]);
        $response->assertStatus(201);

        PostgresTenantGuc::set(1);
        /** @var FundTransfer $transfer */
        $transfer = FundTransfer::withoutGlobalScopes()->where('reference_id', $ref)->firstOrFail();

        return $transfer;
    }
}
