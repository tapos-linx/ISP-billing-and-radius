<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Jobs\SendCashCollectionSmsJob;
use App\Models\CashCollection;
use App\Models\CashShift;
use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\Payment;
use App\Models\Subscriber;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Radius\RadiusSyncService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * P1-5: Cashier POS Retail Cash Collections & Cash Drawer Shift Management Service
 */
class CashdeskService
{
    public function __construct(
        protected DoubleEntryLedgerService $ledgerService,
        protected ?RadiusSyncService $radiusService = null
    ) {}

    /**
     * Open a cashier workstation cash drawer shift with float balance
     */
    public function openShift(int $tenantId, int $cashierUserId, float $startingCashBdt = 0.0): CashShift
    {
        // Check if cashier already has an active open shift
        /** @var CashShift|null $existing */
        $existing = CashShift::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('cashier_user_id', $cashierUserId)
            ->where('status', 'open')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        /** @var CashShift $shift */
        $shift = CashShift::withoutGlobalScopes()->create([
            'shift_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'cashier_user_id' => $cashierUserId,
            'opened_at' => Carbon::now(),
            'starting_cash_bdt' => $startingCashBdt,
            'collected_cash_bdt' => 0.0,
            'status' => 'open',
        ]);

        return $shift;
    }

    /**
     * Collect retail cash payment from subscriber against invoice and issue thermal POS receipt
     */
    public function collectCashPayment(string $shiftId, string $subscriberId, string $invoiceId, float $amountBdt): CashCollection
    {
        $subscriberPhone = null;

        $collection = DB::transaction(function () use ($shiftId, $subscriberId, $invoiceId, $amountBdt, &$subscriberPhone): CashCollection {
            /** @var CashShift $shift */
            $shift = CashShift::withoutGlobalScopes()->lockForUpdate()->findOrFail($shiftId);

            if ($shift->status !== 'open') {
                throw new RuntimeException("Cannot collect payment on a closed cash shift ({$shiftId}).");
            }

            /** @var Invoice $invoice */
            // invoices is Citus-distributed by tenant_id: a FOR UPDATE lock must
            // constrain the distribution column, otherwise Citus rejects the
            // distributed locking query. The shift already pins the tenant.
            $invoice = Invoice::withoutGlobalScopes()
                ->where('tenant_id', $shift->tenant_id)
                ->where('subscriber_id', $subscriberId)
                ->where('invoice_id', $invoiceId)
                ->lockForUpdate()
                ->firstOrFail();

            $receiptNumber = 'RCP-'.Carbon::now()->format('ymd').'-'.strtoupper(Str::random(6));

            /** @var CashCollection $collection */
            $collection = CashCollection::withoutGlobalScopes()->create([
                'collection_id' => (string) Str::uuid(),
                'shift_id' => $shift->shift_id,
                'tenant_id' => $shift->tenant_id,
                'subscriber_id' => $subscriberId,
                'invoice_id' => $invoiceId,
                'receipt_number' => $receiptNumber,
                'amount_bdt' => $amountBdt,
                'collected_at' => Carbon::now(),
            ]);

            // Update shift total
            $shift->collected_cash_bdt += $amountBdt;
            $shift->save();

            // Mark invoice paid
            $invoice->status = 'paid';
            $invoice->paid_at = Carbon::now()->toDateTimeString();
            $invoice->save();

            // Create Payment record
            Payment::withoutGlobalScopes()->create([
                'payment_id' => (string) Str::uuid(),
                'tenant_id' => $shift->tenant_id,
                'subscriber_id' => $subscriberId,
                'invoice_id' => $invoiceId,
                'amount_bdt' => $amountBdt,
                'gateway' => 'cash',
                'trx_id' => $receiptNumber,
                'status' => 'completed',
                'paid_at' => Carbon::now(),
            ]);

            // Post double-entry journal: DR Cash in Drawer (1010) / CR Accounts Receivable (1100)
            $this->ledgerService->recordJournalEntry(
                tenantId: (int) $shift->tenant_id,
                referenceType: 'cash_collection',
                referenceId: $collection->collection_id,
                debitAccountCode: LedgerAccount::CODE_CASH_MFS_CLEARING,
                creditAccountCode: LedgerAccount::CODE_ACCOUNTS_RECEIVABLE,
                amountBdt: $amountBdt,
                description: "Cashier POS Collection Receipt #{$receiptNumber}",
                subscriberId: $subscriberId,
                invoiceId: $invoiceId
            );

            /** @var Subscriber|null $subscriber */
            $subscriber = Subscriber::withoutGlobalScopes()
                ->where('tenant_id', $shift->tenant_id)
                ->find($subscriberId);
            if ($subscriber !== null) {
                $phone = trim((string) ($subscriber->phone_number ?? ''));
                if ($phone !== '') {
                    $subscriberPhone = $phone;
                }

                if ($subscriber->status === 'suspended') {
                    $subscriber->status = 'active';
                    $subscriber->save();

                    if ($this->radiusService !== null) {
                        $this->radiusService->syncSubscriber([
                            'subscriber_id' => (string) $subscriber->subscriber_id,
                            'username' => (string) $subscriber->username,
                            'password' => (string) $subscriber->password,
                            'rate_limit' => '10M/10M',
                            'status' => 'active',
                        ]);
                    }
                }
            }

            return $collection;
        });

        // Dispatch SMS confirmation asynchronously AFTER the DB transaction commits.
        if ($subscriberPhone !== null) {
            $rawAmount = (string) $collection->getRawOriginal('amount_bdt');
            $exactAmount = preg_match('/^\d+(?:\.\d{1,2})?$/', trim($rawAmount)) === 1
                ? (function (string $raw): string {
                    [$whole, $frac] = array_pad(explode('.', trim($raw), 2), 2, '');

                    return $whole.'.'.str_pad($frac, 2, '0');
                })($rawAmount)
                : number_format((float) $amountBdt, 2, '.', '');

            SendCashCollectionSmsJob::dispatch(
                tenantId: (int) $collection->tenant_id,
                collectionId: (string) $collection->collection_id,
                receiptNumber: (string) $collection->receipt_number,
                amountBdt: $exactAmount,
                recipientMobile: $subscriberPhone,
                subscriberId: (string) $collection->subscriber_id,
            )->afterCommit();
        }

        return $collection;
    }

    /**
     * Reconcile and close the cashier shift with drawer audit count
     */
    public function closeShift(string $shiftId, float $closingCashBdt, ?string $notes = null): CashShift
    {
        /** @var CashShift $shift */
        $shift = CashShift::withoutGlobalScopes()->findOrFail($shiftId);

        $expectedCash = $shift->starting_cash_bdt + $shift->collected_cash_bdt;
        $discrepancy = round($closingCashBdt - $expectedCash, 2);

        $shift->status = 'closed';
        $shift->closed_at = Carbon::now();
        $shift->closing_cash_bdt = $closingCashBdt;
        $shift->discrepancy_bdt = $discrepancy;
        $shift->notes = $notes;
        $shift->save();

        return $shift;
    }
}
