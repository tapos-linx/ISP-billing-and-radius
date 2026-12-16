<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FundTransfer;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\ResellerWallet;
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
        // Create two reseller wallets
        $wallet1 = ResellerWallet::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => 1, 'reseller_id' => 1],
            [
                'wallet_id' => (string) Str::uuid(),
                'balance_bdt' => 10000.00,
                'credit_limit_bdt' => 5000.00,
                'commission_rate_pct' => 15.0,
                'status' => 'active',
            ]
        );

        $wallet2 = ResellerWallet::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => 1, 'reseller_id' => 2],
            [
                'wallet_id' => (string) Str::uuid(),
                'balance_bdt' => 5000.00,
                'credit_limit_bdt' => 2000.00,
                'commission_rate_pct' => 10.0,
                'status' => 'active',
            ]
        );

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
        $response = $this->postJson('/api/v1/reseller/fund-transfers', [
            'from_wallet_id' => 'wallet_1',
            'to_wallet_id' => 'wallet_2',
            'amount_bdt' => 2500.00,
            'reference_id' => 'FT-'.time(),
            'description' => 'Test fund transfer',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.data.amount_bdt', 2500.00)
            ->assertJsonPath('data.data.from_wallet_id', 'wallet_1')
            ->assertJsonPath('data.data.to_wallet_id', 'wallet_2')
            ->assertJsonPath('data.data.reference_id')
            ->assertJsonPath('data.data.description', 'Test fund transfer');
    }

    /**
     * Test: Checker can approve a pending fund transfer.
     */
    public function test_checker_can_approve_fund_transfer(): void
    {
        // First, initiate a transfer
        $transfer = $this->createInitiatedTransfer();

        // Approve the transfer
        $response = $this->postJson("/api/v1/reseller/fund-transfers/{$transfer->transfer_id}/approve");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.status', 'approved');

        // Refresh and verify
        $transfer->refresh();
        $this->assertEquals('approved', $transfer->status);
    }

    /**
     * Test: Checker can reject a pending fund transfer.
     */
    public function test_checker_can_reject_fund_transfer(): void
    {
        // First, initiate a transfer
        $transfer = $this->createInitiatedTransfer();

        // Reject the transfer
        $response = $this->postJson("/api/v1/reseller/fund-transfers/{$transfer->transfer_id}/reject");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.status', 'rejected');

        // Refresh and verify
        $transfer->refresh();
        $this->assertEquals('rejected', $transfer->status);
    }

    /**
     * Test: Idempotency - duplicate reference_id should be rejected.
     */
    public function test_idempotency_duplicate_reference_rejected(): void
    {
        // First initiation
        $this->postJson('/api/v1/reseller/fund-transfers', [
            'from_wallet_id' => 'wallet_1',
            'to_wallet_id' => 'wallet_2',
            'amount_bdt' => 1000.00,
            'reference_id' => 'FT-IDEMPOTENCY-TEST',
            'description' => 'Idempotency test',
        ]);

        // Second attempt with same reference_id should fail (unique constraint)
        $response = $this->postJson('/api/v1/reseller/fund-transfers', [
            'from_wallet_id' => 'wallet_1',
            'to_wallet_id' => 'wallet_2',
            'amount_bdt' => 1000.00,
            'reference_id' => 'FT-IDEMPOTENCY-TEST',
            'description' => 'Idempotency test - duplicate',
        ]);

        $response->assertStatus(422)
            ->assertJsonStructure(['error']);
    }

    /**
     * Test: Fund transfer creates ledger entries.
     */
    public function test_fund_transfer_creates_ledger_entries(): void
    {
        // Initiate a transfer
        $transfer = $this->createInitiatedTransfer();

        // Approve the transfer
        $this->postJson("/api/v1/reseller/fund-transfers/{$transfer->transfer_id}/approve");

        // Check that ledger entries were created
        $ledgerEntries = LedgerEntry::where('journal_entry_id', '!=', null)->get();

        // At minimum, we should have entries for the transfer
        $this->assertGreaterThan(0, $ledgerEntries->count());

        // Verify ledger entries have correct debit/credit amounts
        $debitEntries = $ledgerEntries->where('debit_bdt', '>', 0);
        $creditEntries = $ledgerEntries->where('credit_bdt', '>', 0);

        // Should have at least one debit and one credit
        $this->assertGreaterThan(0, $debitEntries->count());
        $this->assertGreaterThan(0, $creditEntries->count());
    }

    /**
     * Test: Get fund transfers for a wallet.
     */
    public function test_get_fund_transfers_for_wallet(): void
    {
        // Create some transfers
        $transfer1 = $this->createInitiatedTransfer();

        // List transfers for the from wallet
        $response = $this->getJson('/api/v1/reseller/fund-transfers/wallets/wallet_1?limit=10');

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
        // Create wallet with low balance
        $wallet = ResellerWallet::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => 1, 'reseller_id' => 99],
            [
                'wallet_id' => (string) Str::uuid(),
                'balance_bdt' => 10.00,
                'credit_limit_bdt' => 0.00,
                'commission_rate_pct' => 15.0,
                'status' => 'active',
            ]
        );

        $response = $this->postJson('/api/v1/reseller/fund-transfers', [
            'from_wallet_id' => $wallet->wallet_id,
            'to_wallet_id' => 'wallet_2',
            'amount_bdt' => 1000.00,
            'reference_id' => 'FT-INSUFFICIENT-TEST',
            'description' => 'Insufficient funds test',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'Insufficient funds');
    }

    /**
     * Helper: Create a initiated transfer for testing.
     */
    protected function createInitiatedTransfer(): FundTransfer
    {
        // Ensure wallets exist
        $wallet1 = ResellerWallet::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => 1, 'reseller_id' => 1],
            [
                'wallet_id' => 'wallet_1',
                'balance_bdt' => 10000.00,
                'credit_limit_bdt' => 5000.00,
                'commission_rate_pct' => 15.0,
                'status' => 'active',
            ]
        );

        $wallet2 = ResellerWallet::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => 1, 'reseller_id' => 2],
            [
                'wallet_id' => 'wallet_2',
                'balance_bdt' => 5000.00,
                'credit_limit_bdt' => 2000.00,
                'commission_rate_pct' => 10.0,
                'status' => 'active',
            ]
        );

        $transfer = $this->postJson('/api/v1/reseller/fund-transfers', [
            'from_wallet_id' => $wallet1->wallet_id,
            'to_wallet_id' => $wallet2->wallet_id,
            'amount_bdt' => 2500.00,
            'reference_id' => 'FT-'.time(),
            'description' => 'Test transfer',
        ])->json('data');

        return FundTransfer::withoutGlobalScopes()->where('reference_id', $transfer['reference_id'])->first();
    }
}
