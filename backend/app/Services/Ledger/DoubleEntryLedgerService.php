<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class DoubleEntryLedgerService
{
    private function requireInvoiceTenantId(Invoice $invoice): int
    {
        $tenantId = (int) $invoice->tenant_id;
        if ($tenantId <= 0) {
            throw new InvalidArgumentException("Invoice {$invoice->invoice_id} is missing a valid tenant_id.");
        }

        return $tenantId;
    }

    /**
     * Normalize a monetary amount to an exact 2-decimal string without float math.
     *
     * @return numeric-string
     */
    private function normalizeDecimal(string|int|float|null $amount): string
    {
        if ($amount === null) {
            return '0.00';
        }

        if (is_int($amount)) {
            return bcadd((string) $amount, '0', 2);
        }

        if (is_float($amount)) {
            if (! is_finite($amount)) {
                throw new InvalidArgumentException('Monetary amount must be a finite number.');
            }

            $formatted = number_format($amount, 2, '.', '');
            if (! is_numeric($formatted)) {
                throw new InvalidArgumentException('Monetary amount could not be formatted as decimal.');
            }

            return $formatted;
        }

        $trimmed = trim($amount);
        if ($trimmed === '' || ! is_numeric($trimmed) || ! preg_match('/^-?\d+(?:\.\d+)?$/', $trimmed)) {
            throw new InvalidArgumentException("Invalid monetary amount: {$amount}");
        }

        $negative = str_starts_with($trimmed, '-');
        $abs = $negative ? substr($trimmed, 1) : $trimmed;
        if (! is_numeric($abs)) {
            throw new InvalidArgumentException("Invalid monetary amount: {$amount}");
        }
        $parts = explode('.', $abs, 2);
        $intPart = $parts[0];
        $fracPart = $parts[1] ?? '';

        if (strlen($fracPart) <= 2) {
            $rounded = bcadd($abs, '0', 2);
        } else {
            $truncated = $intPart.'.'.substr($fracPart, 0, 2);
            if (! is_numeric($truncated)) {
                throw new InvalidArgumentException("Invalid monetary amount: {$amount}");
            }
            $thirdDigit = (int) $fracPart[2];
            $rounded = $thirdDigit >= 5 ? bcadd($truncated, '0.01', 2) : $truncated;
        }

        if ($negative && bccomp($rounded, '0.00', 2) !== 0) {
            return bcmul($rounded, '-1', 2);
        }

        return $rounded;
    }

    /**
     * Compute absolute difference between two decimal strings at scale 2.
     *
     * @param  numeric-string  $a
     * @param  numeric-string  $b
     * @return numeric-string
     */
    private function absDecimalDiff(string $a, string $b): string
    {
        $diff = bcsub($a, $b, 2);
        if (! str_starts_with($diff, '-')) {
            return $diff;
        }

        $abs = substr($diff, 1);

        return is_numeric($abs) ? $abs : '0.00';
    }

    /**
     * Record invoice issuance in the general ledger:
     * DR: Accounts Receivable (Total BDT)
     * CR: Broadband Internet Service Revenue (Subtotal BDT)
     * CR: NBR VAT Output Tax Payable 5% (VAT Amount BDT)
     */
    public function recordInvoiceIssuance(Invoice $invoice): string
    {
        return DB::transaction(function () use ($invoice) {
            $tenantId = $this->requireInvoiceTenantId($invoice);
            PostgresTenantGuc::set($tenantId);

            $arAccount = LedgerAccount::forTenant($tenantId)->where('code', LedgerAccount::CODE_ACCOUNTS_RECEIVABLE)->firstOrFail();
            $revAccount = LedgerAccount::forTenant($tenantId)->where('code', LedgerAccount::CODE_BROADBAND_REVENUE)->firstOrFail();
            $vatAccount = LedgerAccount::forTenant($tenantId)->where('code', LedgerAccount::CODE_NBR_VAT_OUTPUT_TAX)->firstOrFail();

            $journalId = (string) Str::uuid();
            $totalCandidate = $invoice->total_bdt;
            $totalBdt = ($totalCandidate !== null && $totalCandidate !== '' && bccomp($this->normalizeDecimal($totalCandidate), '0.00', 2) !== 0)
                ? $this->normalizeDecimal($totalCandidate)
                : $this->normalizeDecimal($invoice->amount_bdt);

            $vatCandidate = $invoice->vat_amount_bdt;
            $vatBdt = ($vatCandidate !== null && $vatCandidate !== '' && bccomp($this->normalizeDecimal($vatCandidate), '0.00', 2) !== 0)
                ? $this->normalizeDecimal($vatCandidate)
                : $this->normalizeDecimal(bcdiv(bcmul($totalBdt, '5', 6), '105', 4));

            $subtotalCandidate = $invoice->subtotal_bdt;
            $subtotalBdt = ($subtotalCandidate !== null && $subtotalCandidate !== '' && bccomp($this->normalizeDecimal($subtotalCandidate), '0.00', 2) !== 0)
                ? $this->normalizeDecimal($subtotalCandidate)
                : bcsub($totalBdt, $vatBdt, 2);

            // Verify exact decimal math
            $expectedTotal = bcadd($subtotalBdt, $vatBdt, 2);
            if (bccomp($this->absDecimalDiff($totalBdt, $expectedTotal), '0.01', 2) > 0) {
                throw new InvalidArgumentException("Invoice total ({$totalBdt}) must equal subtotal ({$subtotalBdt}) + VAT ({$vatBdt})");
            }

            // Create JournalEntry record
            JournalEntry::create([
                'journal_entry_id' => $journalId,
                'tenant_id' => $tenantId,
                'reference_type' => 'invoice_issuance',
                'reference_id' => $invoice->invoice_id,
                'description' => "Invoice #{$invoice->invoice_id} issuance to subscriber",
                'posted_at' => now(),
            ]);

            // 1. DR: Accounts Receivable
            LedgerEntry::create([
                'journal_entry_id' => $journalId,
                'account_id' => $arAccount->id,
                'invoice_id' => $invoice->invoice_id,
                'subscriber_id' => $invoice->subscriber_id,
                'tenant_id' => $tenantId,
                'debit_bdt' => $totalBdt,
                'credit_bdt' => '0.00',
                'description' => "Invoice #{$invoice->invoice_id} issuance to subscriber",
                'posted_at' => now(),
            ]);

            // 2. CR: Revenue
            LedgerEntry::create([
                'journal_entry_id' => $journalId,
                'account_id' => $revAccount->id,
                'invoice_id' => $invoice->invoice_id,
                'subscriber_id' => $invoice->subscriber_id,
                'tenant_id' => $tenantId,
                'debit_bdt' => '0.00',
                'credit_bdt' => $subtotalBdt,
                'description' => "Broadband subscription revenue for invoice #{$invoice->invoice_id}",
                'posted_at' => now(),
            ]);

            // 3. CR: VAT Output Tax
            if (bccomp($vatBdt, '0.00', 2) > 0) {
                LedgerEntry::create([
                    'journal_entry_id' => $journalId,
                    'account_id' => $vatAccount->id,
                    'invoice_id' => $invoice->invoice_id,
                    'subscriber_id' => $invoice->subscriber_id,
                    'tenant_id' => $tenantId,
                    'debit_bdt' => '0.00',
                    'credit_bdt' => $vatBdt,
                    'description' => "NBR 5% Mushak-6.3 VAT on invoice #{$invoice->invoice_id}",
                    'posted_at' => now(),
                ]);
            }

            $this->validateJournalBalance($journalId);

            return $journalId;
        });
    }

    /**
     * Record a balanced two-legged journal entry.
     */
    public function recordJournalEntry(
        int $tenantId,
        string $referenceType,
        string $referenceId,
        string $debitAccountCode,
        string $creditAccountCode,
        string|int|float $amountBdt,
        string $description,
        ?string $subscriberId = null,
        ?string $invoiceId = null,
        ?string $paymentId = null
    ): string {
        return DB::transaction(function () use (
            $tenantId, $referenceType, $referenceId, $debitAccountCode, $creditAccountCode,
            $amountBdt, $description, $subscriberId, $invoiceId, $paymentId
        ) {
            $normalizedAmount = $this->normalizeDecimal($amountBdt);
            if (bccomp($normalizedAmount, '0.00', 2) <= 0) {
                throw new InvalidArgumentException('Journal entry amount must be greater than zero.');
            }

            $tenantContext = app(TenantContext::class);
            if (! $tenantContext->isSuperAdmin() && $tenantContext->getTenantId() !== null && (int) $tenantContext->getTenantId() !== $tenantId) {
                throw new InvalidArgumentException("tenant_id mismatch: active tenant {$tenantContext->getTenantId()} cannot post for tenant {$tenantId}.");
            }
            if (! Tenant::withoutGlobalScopes()->where('id', $tenantId)->exists()) {
                throw new InvalidArgumentException("tenant_id mismatch: tenant {$tenantId} does not exist.");
            }
            if ($tenantId <= 0) {
                throw new InvalidArgumentException('tenant_id must be a positive integer.');
            }
            PostgresTenantGuc::set($tenantId);

            $debitAccount = LedgerAccount::forTenant($tenantId)->where('code', $debitAccountCode)->firstOrFail();
            $creditAccount = LedgerAccount::forTenant($tenantId)->where('code', $creditAccountCode)->firstOrFail();

            $journalId = (string) Str::uuid();

            // Create JournalEntry record
            JournalEntry::create([
                'journal_entry_id' => $journalId,
                'tenant_id' => $tenantId,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'description' => $description,
                'posted_at' => now(),
            ]);

            // 1. DR Leg
            LedgerEntry::create([
                'journal_entry_id' => $journalId,
                'account_id' => $debitAccount->id,
                'invoice_id' => $invoiceId,
                'payment_id' => $paymentId,
                'subscriber_id' => $subscriberId,
                'tenant_id' => $tenantId,
                'debit_bdt' => $normalizedAmount,
                'credit_bdt' => '0.00',
                'description' => "{$description} [{$referenceType}:{$referenceId}]",
                'posted_at' => now(),
            ]);

            // 2. CR Leg
            LedgerEntry::create([
                'journal_entry_id' => $journalId,
                'account_id' => $creditAccount->id,
                'invoice_id' => $invoiceId,
                'payment_id' => $paymentId,
                'subscriber_id' => $subscriberId,
                'tenant_id' => $tenantId,
                'debit_bdt' => '0.00',
                'credit_bdt' => $normalizedAmount,
                'description' => "{$description} [{$referenceType}:{$referenceId}]",
                'posted_at' => now(),
            ]);

            $this->validateJournalBalance($journalId);

            return $journalId;
        });
    }

    /**
     * Record payment settlement in the general ledger:
     * DR: Cash / MFS Clearing (Amount BDT)
     * CR: Accounts Receivable (Amount BDT)
     */
    public function recordPaymentSettlement(Invoice $invoice, Payment $payment): string
    {
        return DB::transaction(function () use ($invoice, $payment) {
            $tenantId = $this->requireInvoiceTenantId($invoice);
            PostgresTenantGuc::set($tenantId);

            $cashAccount = LedgerAccount::forTenant($tenantId)->where('code', LedgerAccount::CODE_CASH_MFS_CLEARING)->firstOrFail();
            $arAccount = LedgerAccount::forTenant($tenantId)->where('code', LedgerAccount::CODE_ACCOUNTS_RECEIVABLE)->firstOrFail();

            $journalId = (string) Str::uuid();
            $amountBdt = $this->normalizeDecimal($payment->amount_bdt);

            if (bccomp($amountBdt, '0.00', 2) <= 0) {
                throw new InvalidArgumentException('Payment amount must be greater than zero.');
            }

            // Create JournalEntry record
            JournalEntry::create([
                'journal_entry_id' => $journalId,
                'tenant_id' => $tenantId,
                'reference_type' => 'payment_settlement',
                'reference_id' => $payment->payment_id,
                'description' => "MFS settlement ({$payment->gateway} - {$payment->trx_id}) for invoice #{$invoice->invoice_id}",
                'posted_at' => $payment->paid_at ?: now(),
            ]);

            // 1. DR: Cash / MFS Clearing
            LedgerEntry::create([
                'journal_entry_id' => $journalId,
                'account_id' => $cashAccount->id,
                'invoice_id' => $invoice->invoice_id,
                'payment_id' => $payment->payment_id,
                'subscriber_id' => $invoice->subscriber_id,
                'tenant_id' => $tenantId,
                'debit_bdt' => $amountBdt,
                'credit_bdt' => '0.00',
                'description' => "MFS settlement ({$payment->gateway} - {$payment->trx_id}) for invoice #{$invoice->invoice_id}",
                'posted_at' => $payment->paid_at ?: now(),
            ]);

            // 2. CR: Accounts Receivable
            LedgerEntry::create([
                'journal_entry_id' => $journalId,
                'account_id' => $arAccount->id,
                'invoice_id' => $invoice->invoice_id,
                'payment_id' => $payment->payment_id,
                'subscriber_id' => $invoice->subscriber_id,
                'tenant_id' => $tenantId,
                'debit_bdt' => '0.00',
                'credit_bdt' => $amountBdt,
                'description' => "Relieve Accounts Receivable for settled invoice #{$invoice->invoice_id}",
                'posted_at' => $payment->paid_at ?: now(),
            ]);

            $this->validateJournalBalance($journalId);

            return $journalId;
        });
    }

    /**
     * Ensure total debits equal total credits for a given journal entry.
     */
    private function validateJournalBalance(string $journalId): void
    {
        $sums = DB::table('ledger_entries')
            ->where('journal_entry_id', $journalId)
            ->selectRaw('SUM(debit_bdt) as total_debit, SUM(credit_bdt) as total_credit')
            ->first();

        $debit = $this->normalizeDecimal($sums->total_debit ?? '0.00');
        $credit = $this->normalizeDecimal($sums->total_credit ?? '0.00');

        if (bccomp($this->absDecimalDiff($debit, $credit), '0.01', 2) > 0) {
            throw new RuntimeException("Double-entry balance check failed for journal {$journalId}: Debits ({$debit}) != Credits ({$credit})");
        }
    }

    /**
     * Get per-tenant trial balance from ledger entries.
     */
    public function getTrialBalance(int $tenantId): array
    {
        $trialBalance = DB::table('ledger_entries')
            ->join('ledger_accounts', 'ledger_entries.account_id', '=', 'ledger_accounts.id')
            ->where('ledger_entries.tenant_id', $tenantId)
            ->where('ledger_accounts.tenant_id', $tenantId)
            ->select('ledger_accounts.code', 'ledger_accounts.name', 'ledger_accounts.type', 'ledger_accounts.normal_balance')
            ->selectRaw('SUM(ledger_entries.debit_bdt) as total_debit, SUM(ledger_entries.credit_bdt) as total_credit')
            ->groupBy('ledger_accounts.code', 'ledger_accounts.name', 'ledger_accounts.type', 'ledger_accounts.normal_balance')
            ->orderBy('ledger_accounts.code')
            ->get();

        return $trialBalance->map(static fn (object $row): array => [
            'code' => (string) $row->code,
            'name' => (string) $row->name,
            'type' => (string) $row->type,
            'normal_balance' => (string) $row->normal_balance,
            'total_debit' => (float) $row->total_debit,
            'total_credit' => (float) $row->total_credit,
        ])->values()->all();
    }

    /**
     * Get per-tenant P&L statement from ledger entries.
     */
    public function getProfitAndLoss(int $tenantId): array
    {
        $trialBalance = $this->getTrialBalance($tenantId);

        $pnl = [
            'revenue' => 0.00,
            'expenses' => 0.00,
            'net_profit' => 0.00,
        ];

        foreach ($trialBalance as $entry) {
            $type = $entry['type'] ?? '';
            $totalCredit = (float) ($entry['total_credit'] ?? 0);
            $totalDebit = (float) ($entry['total_debit'] ?? 0);

            if ($type === 'revenue') {
                // Revenue normally has credit balance: revenue = credits - debits
                $pnl['revenue'] += $totalCredit - $totalDebit;
            }
            if ($type === 'expense') {
                // Expenses normally have debit balance: expenses = debits - credits
                $pnl['expenses'] += $totalDebit - $totalCredit;
            }
        }

        $pnl['net_profit'] = $pnl['revenue'] - $pnl['expenses'];

        return $pnl;
    }

    /**
     * Get per-tenant Balance Sheet from ledger entries.
     */
    public function getBalanceSheet(int $tenantId): array
    {
        $trialBalance = $this->getTrialBalance($tenantId);

        $bs = [
            'assets' => 0.00,
            'liabilities' => 0.00,
            'equity' => 0.00,
        ];

        foreach ($trialBalance as $entry) {
            $code = $entry['code'] ?? '';
            $normalBalance = $entry['normal_balance'] ?? 'debit';
            $totalCredit = (float) ($entry['total_credit'] ?? 0);
            $totalDebit = (float) ($entry['total_debit'] ?? 0);

            // Asset accounts (normal balance: debit)
            if (str_starts_with($code, '1')) {
                if ($normalBalance === 'debit') {
                    $bs['assets'] += $totalDebit - $totalCredit;
                } else {
                    $bs['assets'] += $totalCredit - $totalDebit;
                }
            }
            // Liability accounts (normal balance: credit)
            if (str_starts_with($code, '2')) {
                if ($normalBalance === 'credit') {
                    $bs['liabilities'] += $totalCredit - $totalDebit;
                } else {
                    $bs['liabilities'] += $totalDebit - $totalCredit;
                }
            }
            // Equity accounts (normal balance: credit)
            if (str_starts_with($code, '3') || str_starts_with($code, '49')) {
                if ($normalBalance === 'credit') {
                    $bs['equity'] += $totalCredit - $totalDebit;
                } else {
                    $bs['equity'] += $totalDebit - $totalCredit;
                }
            }
        }

        // Include current-period net profit (retained earnings) so Assets = Liabilities + Equity
        $pnl = $this->getProfitAndLoss($tenantId);
        $bs['equity'] += (float) $pnl['net_profit'];

        $bs['is_balanced'] = abs($bs['assets'] - ($bs['liabilities'] + $bs['equity'])) <= 0.01;

        return $bs;
    }

    /**
     * Get per-tenant Cash Flow statement from ledger entries.
     */
    public function getCashFlow(int $tenantId): array
    {
        $cf = [
            'operating' => 0.00,
            'investing' => 0.00,
            'financing' => 0.00,
            'net_change' => 0.00,
        ];

        // Operating activities: cash flow from core business operations
        // Look at cash account (1010) and operating expense accounts
        $cashAccount = LedgerAccount::forTenant($tenantId)->where('code', '1010')->first();

        if ($cashAccount) {
            $cashEntries = DB::table('ledger_entries')
                ->where('account_id', $cashAccount->id)
                ->where('tenant_id', $tenantId)
                ->get();

            foreach ($cashEntries as $entry) {
                if ($entry->debit_bdt > 0) {
                    $cf['operating'] += $entry->debit_bdt;
                }
                if ($entry->credit_bdt > 0) {
                    $cf['operating'] -= $entry->credit_bdt;
                }
            }
        }

        // Investing activities: look for capital expenditures, asset purchases
        // Simplified: look at entries involving asset accounts (codes starting with 1)
        $assetAccounts = LedgerAccount::forTenant($tenantId)
            ->where('type', 'asset')
            ->where('is_active', true)
            ->pluck('id');

        if ($assetAccounts->isNotEmpty()) {
            $investingEntries = DB::table('ledger_entries')
                ->whereIn('account_id', $assetAccounts)
                ->where('tenant_id', $tenantId)
                ->get();

            foreach ($investingEntries as $entry) {
                // Capital expenditures typically credit cash/debit assets
                if ($entry->debit_bdt > 0 && $entry->account_id !== $cashAccount?->id) {
                    $cf['investing'] += $entry->debit_bdt;
                }
                if ($entry->credit_bdt > 0 && $entry->account_id !== $cashAccount?->id) {
                    $cf['investing'] -= $entry->credit_bdt;
                }
            }
        }

        // Financing activities: look at liability and equity account movements
        $liabilityAccounts = LedgerAccount::forTenant($tenantId)
            ->where('type', 'liability')
            ->where('is_active', true)
            ->pluck('id');

        $equityAccounts = LedgerAccount::forTenant($tenantId)
            ->whereIn('code', ['3000', '4999', '4998'])
            ->where('is_active', true)
            ->pluck('id');

        $combinedAccounts = $liabilityAccounts->merge($equityAccounts)->unique()->values();

        if ($combinedAccounts->isNotEmpty()) {
            $financingEntries = DB::table('ledger_entries')
                ->whereIn('account_id', $combinedAccounts->toArray())
                ->where('tenant_id', $tenantId)
                ->get();

            foreach ($financingEntries as $entry) {
                if ($entry->debit_bdt > 0) {
                    $cf['financing'] += $entry->debit_bdt;
                }
                if ($entry->credit_bdt > 0) {
                    $cf['financing'] -= $entry->credit_bdt;
                }
            }
        }

        $cf['net_change'] = $cf['operating'] + $cf['investing'] + $cf['financing'];

        return $cf;
    }

    /**
     * Get AR aging report per tenant.
     */
    public function getArAging(int $tenantId): array
    {
        // AR aging: look at Accounts Receivable (1100) outstanding by age
        $arAccount = LedgerAccount::forTenant($tenantId)->where('code', LedgerAccount::CODE_ACCOUNTS_RECEIVABLE)->first();

        $result = [
            'current' => 0.00,
            'days_1_30' => 0.00,
            'days_31_60' => 0.00,
            'days_61_90' => 0.00,
            'over_90' => 0.00,
            'total_outstanding' => 0.00,
        ];

        if (! $arAccount) {
            return $result;
        }

        // Get all AR entries (debit balances in AR account)
        $entries = DB::table('ledger_entries')
            ->where('account_id', $arAccount->id)
            ->where('tenant_id', $tenantId)
            ->where('debit_bdt', '>', 0)
            ->get();

        // For simplicity, we'll use the invoice due dates to calculate aging
        // In a full implementation, we'd join with invoices to get due dates
        foreach ($entries as $entry) {
            // Get the associated invoice for due date
            if ($entry->invoice_id) {
                $invoice = Invoice::where('invoice_id', $entry->invoice_id)
                    ->where('tenant_id', $tenantId)
                    ->first();
                if ($invoice) {
                    $dueDate = $invoice->due_date ?? now();
                    $daysOutstanding = now()->diffInDays($dueDate, false);

                    $amount = (float) $entry->debit_bdt;

                    if ($daysOutstanding <= 0) {
                        $result['current'] += $amount;
                    } elseif ($daysOutstanding <= 30) {
                        $result['days_1_30'] += $amount;
                    } elseif ($daysOutstanding <= 60) {
                        $result['days_31_60'] += $amount;
                    } elseif ($daysOutstanding <= 90) {
                        $result['days_61_90'] += $amount;
                    } else {
                        $result['over_90'] += $amount;
                    }

                    $result['total_outstanding'] += $amount;
                }
            }
        }

        // Also add any entries that don't have invoices (manual journal AR entries)
        // For now, we'll count all debit entries in AR as total outstanding
        // and distribute them evenly or leave at 0 for age buckets without invoice data

        return $result;
    }

    /**
     * Get AP aging report per tenant.
     */
    public function getApAging(int $tenantId): array
    {
        // AP aging: look at Payment Gateway Processing Expense (5100) or vendor payables (2200)
        // Accounts payable typically has credit balance (liability account 2200)
        $apAccount = LedgerAccount::forTenant($tenantId)->where('code', LedgerAccount::CODE_NBR_VAT_OUTPUT_TAX)->first();

        $result = [
            'current' => 0.00,
            'days_1_30' => 0.00,
            'days_31_60' => 0.00,
            'days_61_90' => 0.00,
            'over_90' => 0.00,
            'total_outstanding' => 0.00,
        ];

        if (! $apAccount) {
            return $result;
        }

        // Get all entries in the AP/liability account with credit balances
        $entries = DB::table('ledger_entries')
            ->where('account_id', $apAccount->id)
            ->where('tenant_id', $tenantId)
            ->where('credit_bdt', '>', 0)
            ->get();

        foreach ($entries as $entry) {
            $amount = (float) $entry->credit_bdt;
            $referenceDate = null;

            if ($entry->invoice_id) {
                $invoice = Invoice::where('invoice_id', $entry->invoice_id)
                    ->where('tenant_id', $tenantId)
                    ->first();
                if ($invoice) {
                    $referenceDate = $invoice->due_date ?? now();
                }
            } else {
                $referenceDate = $entry->posted_at ? Carbon::parse($entry->posted_at) : now();
            }

            if ($referenceDate !== null) {
                $daysOutstanding = now()->diffInDays($referenceDate, false);

                if ($daysOutstanding <= 0) {
                    $result['current'] += $amount;
                } elseif ($daysOutstanding <= 30) {
                    $result['days_1_30'] += $amount;
                } elseif ($daysOutstanding <= 60) {
                    $result['days_31_60'] += $amount;
                } elseif ($daysOutstanding <= 90) {
                    $result['days_61_90'] += $amount;
                } else {
                    $result['over_90'] += $amount;
                }

                $result['total_outstanding'] += $amount;
            }
        }

        return $result;
    }

    /**
     * Comprehensive Ledger Reconciliation Audit:
     * 1. Checks that every journal entry in the ledger balances.
     * 2. Checks global total debits == total credits.
     * 3. Calculates Trial Balance by account code.
     */
    public function reconcileLedger(?int $tenantId = null): array
    {
        $resolvedTenantId = $tenantId;
        if ($resolvedTenantId === null) {
            $contextTenantId = app(TenantContext::class)->getTenantId();
            if ($contextTenantId !== null && (int) $contextTenantId > 0) {
                $resolvedTenantId = (int) $contextTenantId;
            }
        }

        return DB::transaction(function () use ($resolvedTenantId): array {
            if ($resolvedTenantId !== null && $resolvedTenantId > 0) {
                PostgresTenantGuc::set($resolvedTenantId);
            }

            // 1. Check for any imbalanced journals
            $imbalancedQuery = DB::table('ledger_entries')
                ->select('journal_entry_id')
                ->selectRaw('SUM(debit_bdt) as total_debit, SUM(credit_bdt) as total_credit, ABS(SUM(debit_bdt) - SUM(credit_bdt)) as diff')
                ->groupBy('journal_entry_id')
                ->havingRaw('ABS(SUM(debit_bdt) - SUM(credit_bdt)) > 0.01');

            if ($resolvedTenantId !== null && $resolvedTenantId > 0) {
                $imbalancedQuery->where('tenant_id', $resolvedTenantId);
            }

            $imbalanced = $imbalancedQuery->get();

            // 2. Global totals (tenant-scoped when tenant is resolved)
            $globalQuery = DB::table('ledger_entries')
                ->selectRaw('SUM(debit_bdt) as global_debit, SUM(credit_bdt) as global_credit');

            if ($resolvedTenantId !== null && $resolvedTenantId > 0) {
                $globalQuery->where('tenant_id', $resolvedTenantId);
            }

            $global = $globalQuery->first();

            $globalDebitStr = $this->normalizeDecimal($global->global_debit ?? '0.00');
            $globalCreditStr = $this->normalizeDecimal($global->global_credit ?? '0.00');
            $isBalanced = $imbalanced->isEmpty() && bccomp($this->absDecimalDiff($globalDebitStr, $globalCreditStr), '0.01', 2) <= 0;

            // 3. Trial Balance by Account — explicitly join ledger_accounts on BOTH account_id and tenant_id
            $trialBalanceQuery = DB::table('ledger_entries')
                ->join('ledger_accounts', function ($join): void {
                    $join->on('ledger_entries.account_id', '=', 'ledger_accounts.id')
                        ->on('ledger_entries.tenant_id', '=', 'ledger_accounts.tenant_id');
                })
                ->select('ledger_accounts.code', 'ledger_accounts.name', 'ledger_accounts.type', 'ledger_accounts.normal_balance')
                ->selectRaw('SUM(ledger_entries.debit_bdt) as total_debit, SUM(ledger_entries.credit_bdt) as total_credit')
                ->groupBy('ledger_accounts.code', 'ledger_accounts.name', 'ledger_accounts.type', 'ledger_accounts.normal_balance')
                ->orderBy('ledger_accounts.code');

            if ($resolvedTenantId !== null && $resolvedTenantId > 0) {
                $trialBalanceQuery
                    ->where('ledger_entries.tenant_id', $resolvedTenantId)
                    ->where('ledger_accounts.tenant_id', $resolvedTenantId);
            }

            $trialBalance = $trialBalanceQuery->get();

            return [
                'is_balanced' => $isBalanced,
                'total_debit_bdt' => $globalDebitStr,
                'total_credit_bdt' => $globalCreditStr,
                'imbalanced_count' => $imbalanced->count(),
                'imbalanced_entries' => $imbalanced->toArray(),
                'trial_balance' => $trialBalance->toArray(),
            ];
        });
    }
}
