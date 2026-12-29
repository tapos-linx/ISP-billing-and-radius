<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\Subscriber;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * SPEC-02: Exact NUMERIC(14,2) bcmath multi-invoice FIFO payment allocator.
 *
 * Allocates an incoming payment across a subscriber's oldest unpaid/partial
 * invoices first inside a tenant-scoped transaction with DB-level idempotency
 * via UNIQUE (tenant_id, payment_reference, invoice_id). Never uses float math.
 */
final class FifoPaymentAllocationService
{
    public function __construct(
        private readonly DoubleEntryLedgerService $ledgerService,
    ) {}

    /**
     * @return array{
     *   tenant_id: int,
     *   subscriber_id: string,
     *   payment_reference: string,
     *   received_bdt: numeric-string,
     *   allocated_bdt: numeric-string,
     *   overpayment_credit_bdt: numeric-string,
     *   credit_balance_bdt: numeric-string,
     *   idempotent_replay: bool,
     *   allocations: list<array{invoice_id: string, allocated_bdt: numeric-string, invoice_status: string, invoice_paid_bdt: numeric-string}>
     * }
     */
    public function allocatePayment(
        int $tenantId,
        string $subscriberId,
        string $amountBdt,
        string $paymentReference,
        string $method = 'manual'
    ): array {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('FIFO allocation requires a valid positive tenant_id.');
        }

        $subscriberId = trim($subscriberId);
        if ($subscriberId === '') {
            throw new InvalidArgumentException('FIFO allocation requires a non-empty subscriber_id.');
        }

        $paymentReference = trim($paymentReference);
        if ($paymentReference === '') {
            throw new InvalidArgumentException('FIFO allocation requires a non-empty payment_reference.');
        }

        $received = self::normalizePositiveDecimal($amountBdt);
        $now = Carbon::now();

        return DB::transaction(function () use ($tenantId, $subscriberId, $received, $paymentReference, $method, $now): array {
            PostgresTenantGuc::set($tenantId);

            /** @var Subscriber|null $subscriber */
            $subscriber = Subscriber::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $subscriberId)
                ->lockForUpdate()
                ->first();

            if ($subscriber === null) {
                throw new InvalidArgumentException("Subscriber {$subscriberId} not found in tenant {$tenantId}.");
            }

            // Idempotent replay: return previously committed allocations without double posting.
            $existing = DB::table('invoice_payment_allocations')
                ->where('tenant_id', $tenantId)
                ->where('payment_reference', $paymentReference)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            if ($existing->isNotEmpty()) {
                $replayedAllocated = '0.00';
                $replayedOverpayment = '0.00';
                $replayedRows = [];

                foreach ($existing as $row) {
                    $alloc = self::normalizeDecimal((string) $row->allocated_bdt);
                    $over = self::normalizeDecimal((string) $row->overpayment_credit_bdt);
                    $replayedAllocated = bcadd($replayedAllocated, $alloc, 2);
                    if (bccomp($over, $replayedOverpayment, 2) > 0) {
                        $replayedOverpayment = $over;
                    }

                    $inv = DB::table('invoices')
                        ->where('tenant_id', $tenantId)
                        ->where('invoice_id', (string) $row->invoice_id)
                        ->first(['status', 'paid_amount_bdt']);

                    $replayedRows[] = [
                        'invoice_id' => (string) $row->invoice_id,
                        'allocated_bdt' => $alloc,
                        'invoice_status' => (string) ($inv->status ?? 'unknown'),
                        'invoice_paid_bdt' => self::normalizeDecimal((string) ($inv->paid_amount_bdt ?? '0.00')),
                    ];
                }

                return [
                    'tenant_id' => $tenantId,
                    'subscriber_id' => $subscriberId,
                    'payment_reference' => $paymentReference,
                    'received_bdt' => $received,
                    'allocated_bdt' => $replayedAllocated,
                    'overpayment_credit_bdt' => $replayedOverpayment,
                    'credit_balance_bdt' => self::normalizeDecimal((string) ($subscriber->getRawOriginal('credit_balance_bdt') ?? '0.00')),
                    'idempotent_replay' => true,
                    'allocations' => $replayedRows,
                ];
            }

            $invoices = Invoice::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $subscriberId)
                ->whereIn('status', ['unpaid', 'partial'])
                ->orderBy('due_date', 'asc')
                ->orderBy('created_at', 'asc')
                ->orderBy('invoice_id', 'asc')
                ->lockForUpdate()
                ->get();

            $remaining = $received;
            $totalAllocated = '0.00';
            $allocations = [];

            foreach ($invoices as $invoice) {
                if (bccomp($remaining, '0.00', 2) <= 0) {
                    break;
                }

                $invoiceTotal = self::normalizeDecimal((string) $invoice->getRawOriginal('total_bdt'));
                $currentPaid = self::normalizeDecimal((string) ($invoice->getRawOriginal('paid_amount_bdt') ?? '0.00'));
                $outstanding = bcsub($invoiceTotal, $currentPaid, 2);

                if (bccomp($outstanding, '0.00', 2) <= 0) {
                    continue;
                }

                $apply = bccomp($remaining, $outstanding, 2) >= 0 ? $outstanding : $remaining;
                $newPaid = bcadd($currentPaid, $apply, 2);
                $newStatus = bccomp($newPaid, $invoiceTotal, 2) >= 0 ? 'paid' : 'partial';

                $update = [
                    'paid_amount_bdt' => $newPaid,
                    'status' => $newStatus,
                ];
                if ($newStatus === 'paid') {
                    $update['paid_at'] = $now;
                }

                DB::table('invoices')
                    ->where('tenant_id', $tenantId)
                    ->where('invoice_id', (string) $invoice->invoice_id)
                    ->update($update);

                DB::table('invoice_payment_allocations')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'subscriber_id' => $subscriberId,
                    'invoice_id' => (string) $invoice->invoice_id,
                    'payment_reference' => $paymentReference,
                    'method' => $method,
                    'allocated_bdt' => $apply,
                    'overpayment_credit_bdt' => '0.00',
                    'created_at' => $now,
                ]);

                $this->ledgerService->recordJournalEntry(
                    tenantId: $tenantId,
                    referenceType: 'fifo_payment_allocation',
                    referenceId: $paymentReference.':'.$invoice->invoice_id,
                    debitAccountCode: LedgerAccount::CODE_CASH_MFS_CLEARING,
                    creditAccountCode: LedgerAccount::CODE_ACCOUNTS_RECEIVABLE,
                    amountBdt: $apply,
                    description: sprintf('FIFO %s allocation %s -> invoice %s', $method, $paymentReference, $invoice->invoice_id),
                    invoiceId: (string) $invoice->invoice_id
                );

                $totalAllocated = bcadd($totalAllocated, $apply, 2);
                $remaining = bcsub($remaining, $apply, 2);

                $allocations[] = [
                    'invoice_id' => (string) $invoice->invoice_id,
                    'allocated_bdt' => $apply,
                    'invoice_status' => $newStatus,
                    'invoice_paid_bdt' => $newPaid,
                ];
            }

            $currentCredit = self::normalizeDecimal((string) ($subscriber->getRawOriginal('credit_balance_bdt') ?? '0.00'));
            $newCredit = $currentCredit;

            if (bccomp($remaining, '0.00', 2) > 0) {
                $newCredit = bcadd($currentCredit, $remaining, 2);
                DB::table('subscribers')
                    ->where('tenant_id', $tenantId)
                    ->where('subscriber_id', $subscriberId)
                    ->update(['credit_balance_bdt' => $newCredit]);

                if ($allocations !== []) {
                    $lastIdx = count($allocations) - 1;
                    DB::table('invoice_payment_allocations')
                        ->where('tenant_id', $tenantId)
                        ->where('payment_reference', $paymentReference)
                        ->where('invoice_id', $allocations[$lastIdx]['invoice_id'])
                        ->update(['overpayment_credit_bdt' => $remaining]);
                }
            }

            return [
                'tenant_id' => $tenantId,
                'subscriber_id' => $subscriberId,
                'payment_reference' => $paymentReference,
                'received_bdt' => $received,
                'allocated_bdt' => $totalAllocated,
                'overpayment_credit_bdt' => $remaining,
                'credit_balance_bdt' => $newCredit,
                'idempotent_replay' => false,
                'allocations' => $allocations,
            ];
        });
    }

    /**
     * @return numeric-string
     */
    public static function normalizePositiveDecimal(string $amount): string
    {
        $normalized = self::normalizeDecimal($amount);
        if (bccomp($normalized, '0.00', 2) <= 0) {
            throw new InvalidArgumentException("Payment amount must be strictly positive, got '{$amount}'.");
        }

        return $normalized;
    }

    /**
     * @return numeric-string
     */
    public static function normalizeDecimal(string $amount): string
    {
        $trimmed = trim($amount);
        if ($trimmed === '' || ! is_numeric($trimmed) || ! preg_match('/^\d+(?:\.\d{1,2})?$/', $trimmed)) {
            throw new InvalidArgumentException("Amount must be a non-negative decimal with at most 2 decimal places, got '{$amount}'.");
        }

        return bcadd($trimmed, '0', 2);
    }
}
