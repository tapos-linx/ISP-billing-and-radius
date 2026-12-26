<?php

declare(strict_types=1);

namespace App\Services\Payroll;

use App\Models\CashCollection;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\StaffAdvance;
use App\Models\StaffCommissionRule;
use App\Models\StaffSalaryStructure;
use App\Models\User;
use App\Policies\PayrollRunPolicy;
use App\Services\Audit\BillingAuditService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Atomic, tenant-scoped monthly payroll run generator.
 *
 * Wraps duplicate-period guard, locked reads, exact bcmath calculations,
 * advance repayment marking, balanced double-entry expense ledger posting,
 * and tamper-evident audit logging inside a single DB::transaction().
 */
class MonthlyPayrollService
{
    private const ALLOWED_CREDIT_ACCOUNTS = [
        LedgerAccount::CODE_PAYROLL_PAYABLE => ['name' => 'Payroll Payable', 'type' => 'liability', 'normal_balance' => 'credit'],
        LedgerAccount::CODE_CASH_MFS_CLEARING => ['name' => 'Cash & MFS Clearing', 'type' => 'asset', 'normal_balance' => 'debit'],
    ];

    public function __construct(
        private readonly PayrollRunPolicy $policy,
        private readonly BillingAuditService $auditService,
    ) {}

    /**
     * Generate and post a monthly payroll run for a tenant.
     *
     * @param  array{
     *   credit_account_code?: string,
     *   new_connections_by_user?: array<int|string, int>,
     *   connection_fee_by_user?: array<int|string, string>,
     *   notes?: string|null,
     * }  $options
     */
    public function generate(
        User $actor,
        int $tenantId,
        int $year,
        int $month,
        array $options = [],
    ): PayrollRun {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('tenant_id must be a positive integer.');
        }

        if ($year < 2000 || $year > 2100) {
            throw new InvalidArgumentException('period_year must be between 2000 and 2100.');
        }

        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('period_month must be between 1 and 12.');
        }

        $creditAccountCode = (string) ($options['credit_account_code'] ?? LedgerAccount::CODE_PAYROLL_PAYABLE);
        if (! array_key_exists($creditAccountCode, self::ALLOWED_CREDIT_ACCOUNTS)) {
            throw new InvalidArgumentException("Unsupported credit_account_code: {$creditAccountCode}.");
        }

        if (! $this->policy->generate($actor, $tenantId)) {
            throw new AuthorizationException('You are not authorized to generate payroll for this tenant.');
        }

        $periodStart = CarbonImmutable::create($year, $month, 1);
        if ($periodStart === null) {
            throw new InvalidArgumentException(sprintf('Invalid payroll period: %04d-%02d.', $year, $month));
        }
        $periodStart = $periodStart->startOfMonth();
        $periodEnd = $periodStart->endOfMonth();
        $newConnectionsByUser = $options['new_connections_by_user'] ?? [];
        $connectionFeeByUser = $options['connection_fee_by_user'] ?? [];
        $notes = isset($options['notes']) ? (string) $options['notes'] : null;

        $tenantContext = app(TenantContext::class);
        $prevTenantId = $tenantContext->getTenantId();
        $prevSuperAdmin = $tenantContext->isSuperAdmin();

        $tenantContext->setTenantId($tenantId);
        $tenantContext->setSuperAdmin(false);

        try {
            return DB::transaction(function () use (
                $actor,
                $tenantId,
                $year,
                $month,
                $periodStart,
                $periodEnd,
                $creditAccountCode,
                $newConnectionsByUser,
                $connectionFeeByUser,
                $notes,
            ): PayrollRun {
                PostgresTenantGuc::set($tenantId);

                // 1. Reject duplicate run for (tenant_id, period_year, period_month)
                $existing = PayrollRun::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('period_year', $year)
                    ->where('period_month', $month)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    throw new RuntimeException(
                        sprintf('Payroll run already exists for tenant %d period %04d-%02d.', $tenantId, $year, $month)
                    );
                }

                // 2. Lock active salary structures overlapping the period (latest effective_from per user wins)
                /** @var Collection<int, StaffSalaryStructure> $structures */
                $structures = StaffSalaryStructure::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->whereDate('effective_from', '<=', $periodEnd->toDateString())
                    ->where(function ($query) use ($periodStart): void {
                        $query->whereNull('effective_to')
                            ->orWhereDate('effective_to', '>=', $periodStart->toDateString());
                    })
                    ->orderBy('user_id')
                    ->orderByDesc('effective_from')
                    ->lockForUpdate()
                    ->get()
                    ->unique('user_id')
                    ->keyBy('user_id');

                if ($structures->isEmpty()) {
                    throw new RuntimeException(
                        sprintf('No active staff salary structures found for tenant %d in %04d-%02d.', $tenantId, $year, $month)
                    );
                }

                // 3. Load active commission rules overlapping the period
                /** @var Collection<int, StaffCommissionRule> $rules */
                $rules = StaffCommissionRule::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->whereDate('effective_from', '<=', $periodEnd->toDateString())
                    ->where(function ($query) use ($periodStart): void {
                        $query->whereNull('effective_to')
                            ->orWhereDate('effective_to', '>=', $periodStart->toDateString());
                    })
                    ->orderByDesc('effective_from')
                    ->get();

                // 4. Lock approved/disbursed advances with remaining balance eligible for recovery
                /** @var Collection<int, Collection<int, StaffAdvance>> $advancesByUser */
                $advancesByUser = StaffAdvance::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('status', [StaffAdvance::STATUS_APPROVED, StaffAdvance::STATUS_DISBURSED])
                    ->whereRaw('repaid_amount_bdt < amount_bdt')
                    ->where(function ($query) use ($periodEnd): void {
                        $query->whereNull('recovery_month')
                            ->orWhereDate('recovery_month', '<=', $periodEnd->toDateString());
                    })
                    ->orderBy('advance_date')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->groupBy('user_id');

                // 5. Sum verified/deposited cash collections per collector in this period (exact decimal string math)
                $collectionsByUser = $this->sumVerifiedCollectionsByCollector($tenantId, $periodStart, $periodEnd);

                // Create run header first (totals updated below after line items are computed)
                $runId = (string) Str::uuid();
                try {
                    $run = new PayrollRun;
                    $run->fill([
                        'run_id' => $runId,
                        'tenant_id' => $tenantId,
                        'period_year' => $year,
                        'period_month' => $month,
                        'generated_by' => (int) $actor->id,
                        'notes' => $notes,
                    ]);
                    $run->status = PayrollRun::STATUS_DRAFT;
                    $run->save();
                } catch (QueryException $e) {
                    if ($this->isUniqueViolation($e)) {
                        throw new RuntimeException(
                            sprintf('Payroll run already exists for tenant %d period %04d-%02d.', $tenantId, $year, $month),
                            0,
                            $e
                        );
                    }
                    throw $e;
                }

                $totalBase = '0.00';
                $totalAllowances = '0.00';
                $totalCommission = '0.00';
                $totalFixedDeduction = '0.00';
                $totalAdvanceDeduction = '0.00';
                $totalNetPay = '0.00';
                $staffCount = 0;

                foreach ($structures as $userId => $structure) {
                    $userId = (int) $userId;
                    $base = $this->normalizeMoney((string) $structure->base_salary_bdt);
                    $allowances = $this->sumMoney([
                        (string) $structure->house_rent_bdt,
                        (string) $structure->medical_allowance_bdt,
                        (string) $structure->conveyance_allowance_bdt,
                        (string) $structure->other_allowance_bdt,
                    ]);
                    $fixedDeduction = $this->normalizeMoney((string) $structure->fixed_deduction_bdt);

                    // Collection commission
                    $collectedAmount = $collectionsByUser[$userId]['amount'] ?? '0.00';
                    $collectedCount = $collectionsByUser[$userId]['count'] ?? 0;
                    $collectionRule = $this->resolveRule($rules, $userId, StaffCommissionRule::RULE_TYPE_COLLECTION);
                    $collectionCommission = $this->computeCommission($collectionRule, $collectedAmount, $collectedCount);

                    // New connection commission (count passed explicitly by caller; defaults to 0)
                    $newConnectionCount = max(0, (int) ($newConnectionsByUser[$userId] ?? 0));
                    $connectionFeeTotal = $this->normalizeMoney((string) ($connectionFeeByUser[$userId] ?? '0.00'));
                    $connectionRule = $this->resolveRule($rules, $userId, StaffCommissionRule::RULE_TYPE_NEW_CONNECTION);
                    $connectionCommission = $this->computeCommission($connectionRule, $connectionFeeTotal, $newConnectionCount);

                    $grossPay = $this->sumMoney([$base, $allowances, $collectionCommission, $connectionCommission]);

                    $availableBeforeAdvance = bcsub($grossPay, $fixedDeduction, 2);
                    if (bccomp($availableBeforeAdvance, '0.00', 2) < 0) {
                        $availableBeforeAdvance = '0.00';
                    }

                    // Deduct eligible approved/disbursed advances up to available pay
                    $advanceDeduction = '0.00';
                    $recoveredAdvances = [];
                    $remainingCapacity = $availableBeforeAdvance;

                    foreach ($advancesByUser->get($userId, collect()) as $advance) {
                        if (bccomp($remainingCapacity, '0.00', 2) <= 0) {
                            break;
                        }

                        $outstanding = bcsub(
                            $this->normalizeMoney((string) $advance->amount_bdt),
                            $this->normalizeMoney((string) $advance->repaid_amount_bdt),
                            2
                        );
                        if (bccomp($outstanding, '0.00', 2) <= 0) {
                            continue;
                        }

                        $deduct = bccomp($outstanding, $remainingCapacity, 2) <= 0 ? $outstanding : $remainingCapacity;
                        $newRepaid = bcadd($this->normalizeMoney((string) $advance->repaid_amount_bdt), $deduct, 2);

                        // Direct assignment — workflow fields are excluded from $fillable
                        $advance->repaid_amount_bdt = $newRepaid;
                        if (bccomp($newRepaid, $this->normalizeMoney((string) $advance->amount_bdt), 2) >= 0) {
                            $advance->status = StaffAdvance::STATUS_REPAID;
                        }
                        $advance->save();

                        $advanceDeduction = bcadd($advanceDeduction, $deduct, 2);
                        $remainingCapacity = bcsub($remainingCapacity, $deduct, 2);
                        $recoveredAdvances[] = [
                            'advance_id' => (int) $advance->id,
                            'deducted_bdt' => $deduct,
                            'new_status' => $advance->status,
                        ];
                    }

                    $netPay = bcsub(bcsub($grossPay, $fixedDeduction, 2), $advanceDeduction, 2);
                    if (bccomp($netPay, '0.00', 2) < 0) {
                        $netPay = '0.00';
                    }

                    PayrollRunItem::create([
                        'tenant_id' => $tenantId,
                        'payroll_run_id' => $run->id,
                        'user_id' => $userId,
                        'salary_structure_id' => $structure->id,
                        'base_salary_bdt' => $base,
                        'allowances_bdt' => $allowances,
                        'collection_commission_bdt' => $collectionCommission,
                        'new_connection_commission_bdt' => $connectionCommission,
                        'fixed_deduction_bdt' => $fixedDeduction,
                        'advance_deduction_bdt' => $advanceDeduction,
                        'gross_pay_bdt' => $grossPay,
                        'net_pay_bdt' => $netPay,
                        'metadata' => [
                            'collected_amount_bdt' => $collectedAmount,
                            'collected_count' => $collectedCount,
                            'new_connection_count' => $newConnectionCount,
                            'recovered_advances' => $recoveredAdvances,
                        ],
                    ]);

                    $totalBase = bcadd($totalBase, $base, 2);
                    $totalAllowances = bcadd($totalAllowances, $allowances, 2);
                    $totalCommission = bcadd($totalCommission, bcadd($collectionCommission, $connectionCommission, 2), 2);
                    $totalFixedDeduction = bcadd($totalFixedDeduction, $fixedDeduction, 2);
                    $totalAdvanceDeduction = bcadd($totalAdvanceDeduction, $advanceDeduction, 2);
                    $totalNetPay = bcadd($totalNetPay, $netPay, 2);
                    $staffCount++;
                }

                // 6. Post balanced tenant-scoped expense journal entry (DR Payroll Expense / CR Payable or Cash)
                $journalEntryId = null;
                if (bccomp($totalNetPay, '0.00', 2) > 0) {
                    $journalEntryId = $this->postBalancedExpenseJournal(
                        $tenantId,
                        $run,
                        $totalNetPay,
                        $creditAccountCode,
                        sprintf('Monthly payroll expense for %04d-%02d (%d staff)', $year, $month, $staffCount),
                    );
                }

                $run->total_base_salary_bdt = $totalBase;
                $run->total_allowances_bdt = $totalAllowances;
                $run->total_commission_bdt = $totalCommission;
                $run->total_fixed_deduction_bdt = $totalFixedDeduction;
                $run->total_advance_deduction_bdt = $totalAdvanceDeduction;
                $run->total_net_pay_bdt = $totalNetPay;
                $run->staff_count = $staffCount;
                $run->journal_entry_id = $journalEntryId;
                $run->status = PayrollRun::STATUS_POSTED;
                $run->posted_at = now();
                $run->save();

                // 7. Record tamper-evident audit event
                $this->auditService->logEvent(
                    eventType: 'payroll.run_posted',
                    entityType: 'payroll_run',
                    entityId: $run->run_id,
                    actorType: 'user',
                    actorId: (string) $actor->id,
                    prevState: null,
                    newState: [
                        'tenant_id' => $tenantId,
                        'period_year' => $year,
                        'period_month' => $month,
                        'staff_count' => $staffCount,
                        'total_base_salary_bdt' => $totalBase,
                        'total_allowances_bdt' => $totalAllowances,
                        'total_commission_bdt' => $totalCommission,
                        'total_fixed_deduction_bdt' => $totalFixedDeduction,
                        'total_advance_deduction_bdt' => $totalAdvanceDeduction,
                        'total_net_pay_bdt' => $totalNetPay,
                        'journal_entry_id' => $journalEntryId,
                        'credit_account_code' => $creditAccountCode,
                    ],
                );

                return $run->fresh(['items']) ?? $run;
            });
        } finally {
            $tenantContext->setTenantId($prevTenantId);
            $tenantContext->setSuperAdmin($prevSuperAdmin);
        }
    }

    /**
     * @return array<int, array{amount: string, count: int}>
     */
    private function sumVerifiedCollectionsByCollector(
        int $tenantId,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
    ): array {
        $rows = CashCollection::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', [CashCollection::STATUS_VERIFIED, CashCollection::STATUS_DEPOSITED])
            ->whereNotNull('collector_id')
            ->whereBetween('collected_at', [$periodStart->startOfDay(), $periodEnd->endOfDay()])
            ->select(['collector_id', 'amount_bdt'])
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $collectorId = (int) $row->collector_id;
            if (! isset($totals[$collectorId])) {
                $totals[$collectorId] = ['amount' => '0.00', 'count' => 0];
            }
            $totals[$collectorId]['amount'] = bcadd(
                $totals[$collectorId]['amount'],
                $this->normalizeMoney((string) $row->amount_bdt),
                2
            );
            $totals[$collectorId]['count']++;
        }

        return $totals;
    }

    /**
     * @param  Collection<int, StaffCommissionRule>  $rules
     */
    private function resolveRule(Collection $rules, int $userId, string $ruleType): ?StaffCommissionRule
    {
        $specific = $rules->first(
            fn (StaffCommissionRule $rule): bool => $rule->rule_type === $ruleType && (int) $rule->user_id === $userId
        );
        if ($specific !== null) {
            return $specific;
        }

        return $rules->first(
            fn (StaffCommissionRule $rule): bool => $rule->rule_type === $ruleType && $rule->user_id === null
        );
    }

    /**
     * @return numeric-string
     */
    private function computeCommission(?StaffCommissionRule $rule, string $baseAmountBdt, int $eventCount): string
    {
        if ($rule === null) {
            return '0.00';
        }

        $baseAmountBdt = $this->normalizeMoney($baseAmountBdt);
        $commission = '0.00';

        if ($rule->calculation_type === StaffCommissionRule::CALC_TYPE_FIXED) {
            if ($eventCount <= 0 || $rule->fixed_amount_bdt === null) {
                return '0.00';
            }
            $commission = bcmul($this->normalizeMoney((string) $rule->fixed_amount_bdt), (string) $eventCount, 2);
        } elseif ($rule->calculation_type === StaffCommissionRule::CALC_TYPE_PERCENTAGE) {
            if ($rule->rate_percent === null || bccomp($baseAmountBdt, '0.00', 2) <= 0) {
                return '0.00';
            }
            if ($rule->min_amount_bdt !== null && bccomp($baseAmountBdt, $this->normalizeMoney((string) $rule->min_amount_bdt), 2) < 0) {
                return '0.00';
            }
            $rate = bcdiv($this->normalizeDecimal((string) $rule->rate_percent, 6), '100', 6);
            $raw = bcmul($baseAmountBdt, $rate, 6);
            $commission = $this->roundHalfUp($raw, 2);
        }

        if ($rule->max_commission_bdt !== null) {
            $max = $this->normalizeMoney((string) $rule->max_commission_bdt);
            if (bccomp($commission, $max, 2) > 0) {
                $commission = $max;
            }
        }

        return bccomp($commission, '0.00', 2) > 0 ? $commission : '0.00';
    }

    /**
     * @param  numeric-string  $amountBdt
     */
    private function postBalancedExpenseJournal(
        int $tenantId,
        PayrollRun $run,
        string $amountBdt,
        string $creditAccountCode,
        string $description,
    ): string {
        $expenseAccount = $this->resolveOrCreateAccount(
            $tenantId,
            LedgerAccount::CODE_PAYROLL_EXPENSE,
            'Payroll & Staff Expense',
            'expense',
            'debit',
        );

        $creditMeta = self::ALLOWED_CREDIT_ACCOUNTS[$creditAccountCode];
        $creditAccount = $this->resolveOrCreateAccount(
            $tenantId,
            $creditAccountCode,
            $creditMeta['name'],
            $creditMeta['type'],
            $creditMeta['normal_balance'],
        );

        $journalId = (string) Str::uuid();
        $now = now();

        JournalEntry::create([
            'journal_entry_id' => $journalId,
            'tenant_id' => $tenantId,
            'reference_type' => 'payroll_run',
            'reference_id' => $run->run_id,
            'description' => $description,
            'posted_at' => $now,
        ]);

        // DR: Payroll Expense (exact decimal string)
        LedgerEntry::create([
            'journal_entry_id' => $journalId,
            'account_id' => $expenseAccount->id,
            'tenant_id' => $tenantId,
            'debit_bdt' => $amountBdt,
            'credit_bdt' => '0.00',
            'description' => $description,
            'posted_at' => $now,
        ]);

        // CR: Payroll Payable / Cash & MFS Clearing (exact decimal string)
        LedgerEntry::create([
            'journal_entry_id' => $journalId,
            'account_id' => $creditAccount->id,
            'tenant_id' => $tenantId,
            'debit_bdt' => '0.00',
            'credit_bdt' => $amountBdt,
            'description' => $description,
            'posted_at' => $now,
        ]);

        // Verify exact double-entry balance using bcmath
        $legs = DB::table('ledger_entries')
            ->where('tenant_id', $tenantId)
            ->where('journal_entry_id', $journalId)
            ->select(['debit_bdt', 'credit_bdt'])
            ->get();

        $totalDebit = '0.00';
        $totalCredit = '0.00';
        foreach ($legs as $leg) {
            $totalDebit = bcadd($totalDebit, $this->normalizeMoney((string) $leg->debit_bdt), 2);
            $totalCredit = bcadd($totalCredit, $this->normalizeMoney((string) $leg->credit_bdt), 2);
        }

        if (bccomp($totalDebit, $totalCredit, 2) !== 0 || bccomp($totalDebit, $amountBdt, 2) !== 0) {
            throw new RuntimeException(
                "Unbalanced payroll journal entry {$journalId}: DR {$totalDebit} != CR {$totalCredit} (expected {$amountBdt})."
            );
        }

        return $journalId;
    }

    private function resolveOrCreateAccount(
        int $tenantId,
        string $code,
        string $name,
        string $type,
        string $normalBalance,
    ): LedgerAccount {
        $existing = LedgerAccount::forTenant($tenantId)->where('code', $code)->first();
        if ($existing !== null) {
            return $existing;
        }

        return LedgerAccount::create([
            'tenant_id' => $tenantId,
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'normal_balance' => $normalBalance,
            'is_active' => true,
            'opening_balance_bdt' => '0.00',
        ]);
    }

    /**
     * @param  list<string>  $amounts
     * @return numeric-string
     */
    private function sumMoney(array $amounts): string
    {
        $total = '0.00';
        foreach ($amounts as $amount) {
            $total = bcadd($total, $this->normalizeMoney($amount), 2);
        }

        return $total;
    }

    /**
     * @return numeric-string
     */
    private function normalizeMoney(string $value): string
    {
        return $this->normalizeDecimal($value, 2);
    }

    /**
     * @param  int<0, max>  $scale
     * @return numeric-string
     */
    private function normalizeDecimal(string $value, int $scale): string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || ! is_numeric($trimmed)) {
            return bcadd('0', '0', $scale);
        }

        return bcadd($trimmed, '0', $scale);
    }

    /**
     * @param  numeric-string  $value
     * @param  int<0, max>  $scale
     * @return numeric-string
     */
    private function roundHalfUp(string $value, int $scale): string
    {
        $offset = '0.'.str_repeat('0', $scale).'5';
        if (! is_numeric($offset)) {
            return bcadd($value, '0', $scale);
        }
        $adjusted = str_starts_with($value, '-')
            ? bcsub($value, $offset, $scale + 4)
            : bcadd($value, $offset, $scale + 4);

        return bcadd($adjusted, '0', $scale);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return $e->getCode() === '23505'
            || str_contains(strtolower($e->getMessage()), 'unique constraint')
            || str_contains(strtolower($e->getMessage()), 'duplicate key');
    }
}
