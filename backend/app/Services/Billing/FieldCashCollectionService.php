<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\CashCollection;
use App\Models\LedgerAccount;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * SPEC-01: Field cash collection submission & two-step admin approval/rejection.
 *
 * - Submit creates a pending CashCollection (idempotent per tenant+idempotency_key)
 *   and does NOT mutate the general ledger.
 * - Approve enforces separation of duties (approver != collector), posts balanced
 *   journal entries via DoubleEntryLedgerService, and optionally runs FIFO invoice
 *   allocation via FifoPaymentAllocationService.
 * - Reject enforces separation of duties, records rejection_reason, and posts nothing.
 * - Strictly exact NUMERIC(14,2) string/bcmath math — zero float.
 */
final class FieldCashCollectionService
{
    public function __construct(
        private readonly DoubleEntryLedgerService $ledgerService,
        private readonly FifoPaymentAllocationService $fifoAllocator,
    ) {}

    /**
     * @return array{
     *   collection_id: string,
     *   tenant_id: int,
     *   receipt_number: string,
     *   status: string,
     *   amount_bdt: numeric-string,
     *   collector_id: int,
     *   subscriber_id: string,
     *   idempotency_key: string,
     *   idempotent_replay: bool
     * }
     */
    public function submit(
        int $tenantId,
        int $collectorId,
        string $subscriberId,
        string $amountBdt,
        string $idempotencyKey,
        ?string $invoiceId = null,
        ?string $notes = null,
    ): array {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Cash collection submit requires a valid positive tenant_id.');
        }
        if ($collectorId <= 0) {
            throw new InvalidArgumentException('Cash collection submit requires a valid positive collector_id.');
        }

        $subscriberId = trim($subscriberId);
        if ($subscriberId === '') {
            throw new InvalidArgumentException('Cash collection submit requires a non-empty subscriber_id.');
        }

        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('Cash collection submit requires a non-empty idempotency_key.');
        }

        $normalizedAmount = FifoPaymentAllocationService::normalizePositiveDecimal($amountBdt);
        $now = Carbon::now();

        return DB::transaction(function () use ($tenantId, $collectorId, $subscriberId, $normalizedAmount, $idempotencyKey, $invoiceId, $notes, $now): array {
            PostgresTenantGuc::set($tenantId);

            $subscriberExists = DB::table('subscribers')
                ->where('tenant_id', $tenantId)
                ->where('subscriber_id', $subscriberId)
                ->exists();

            if (! $subscriberExists) {
                throw new ModelNotFoundException("Subscriber '{$subscriberId}' not found for tenant {$tenantId}.");
            }

            /** @var CashCollection|null $existing */
            $existing = CashCollection::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return [
                    'collection_id' => (string) $existing->collection_id,
                    'tenant_id' => (int) $existing->tenant_id,
                    'receipt_number' => (string) $existing->receipt_number,
                    'status' => (string) $existing->status,
                    'amount_bdt' => FifoPaymentAllocationService::normalizeDecimal((string) $existing->getRawOriginal('amount_bdt')),
                    'collector_id' => (int) $existing->collector_id,
                    'subscriber_id' => (string) $existing->subscriber_id,
                    'idempotency_key' => $idempotencyKey,
                    'idempotent_replay' => true,
                ];
            }

            $collectionId = (string) Str::uuid();
            $receiptNumber = 'RCP-'.$now->format('Ymd').'-'.strtoupper(Str::random(6));

            DB::table('cash_collections')->insert([
                'collection_id' => $collectionId,
                'tenant_id' => $tenantId,
                'collector_id' => $collectorId,
                'subscriber_id' => $subscriberId,
                'invoice_id' => $invoiceId,
                'receipt_number' => $receiptNumber,
                'amount_bdt' => $normalizedAmount,
                'status' => CashCollection::STATUS_PENDING,
                'idempotency_key' => $idempotencyKey,
                'notes' => $notes !== null ? substr(trim($notes), 0, 500) : null,
                'collected_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return [
                'collection_id' => $collectionId,
                'tenant_id' => $tenantId,
                'receipt_number' => $receiptNumber,
                'status' => CashCollection::STATUS_PENDING,
                'amount_bdt' => $normalizedAmount,
                'collector_id' => $collectorId,
                'subscriber_id' => $subscriberId,
                'idempotency_key' => $idempotencyKey,
                'idempotent_replay' => false,
            ];
        });
    }

    /**
     * @return array{
     *   collection_id: string,
     *   tenant_id: int,
     *   status: string,
     *   amount_bdt: numeric-string,
     *   approved_by: int,
     *   journal_entry_id: string|null,
     *   payment_reference: string|null,
     *   idempotent_replay: bool
     * }
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException
     * @throws InvalidArgumentException
     */
    public function approve(
        int $tenantId,
        string $collectionId,
        int $approverId,
        bool $allocateFifo = false,
    ): array {
        if ($tenantId <= 0 || $approverId <= 0 || trim($collectionId) === '') {
            throw new InvalidArgumentException('Valid tenant_id, collection_id, and approver_id are required.');
        }

        $now = Carbon::now();

        return DB::transaction(function () use ($tenantId, $collectionId, $approverId, $allocateFifo, $now): array {
            PostgresTenantGuc::set($tenantId);

            /** @var CashCollection|null $collection */
            $collection = CashCollection::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('collection_id', $collectionId)
                ->lockForUpdate()
                ->first();

            if ($collection === null) {
                throw new ModelNotFoundException("Cash collection '{$collectionId}' not found for tenant {$tenantId}.");
            }

            if ($collection->status === CashCollection::STATUS_APPROVED) {
                return [
                    'collection_id' => (string) $collection->collection_id,
                    'tenant_id' => $tenantId,
                    'status' => CashCollection::STATUS_APPROVED,
                    'amount_bdt' => FifoPaymentAllocationService::normalizeDecimal((string) $collection->getRawOriginal('amount_bdt')),
                    'approved_by' => (int) $collection->getAttribute('approved_by'),
                    'journal_entry_id' => $collection->getAttribute('journal_entry_id') !== null ? (string) $collection->getAttribute('journal_entry_id') : null,
                    'payment_reference' => $collection->getAttribute('payment_reference') !== null ? (string) $collection->getAttribute('payment_reference') : null,
                    'idempotent_replay' => true,
                ];
            }

            if ($collection->status !== CashCollection::STATUS_PENDING) {
                throw new InvalidArgumentException(
                    "Cash collection '{$collectionId}' cannot be approved from status '{$collection->status}'."
                );
            }

            if ((int) $collection->collector_id === $approverId) {
                throw new AuthorizationException('Collectors cannot self-approve their own cash collections.');
            }

            $amountBdt = FifoPaymentAllocationService::normalizePositiveDecimal((string) $collection->getRawOriginal('amount_bdt'));
            // Keep reference <= 23 chars so FIFO's "<ref>:<invoice_uuid>" fits journal_entries.reference_id (varchar 64).
            $paymentRef = 'FC-'.substr(hash('sha256', $collectionId), 0, 20);

            if ($allocateFifo) {
                $this->fifoAllocator->allocatePayment(
                    tenantId: $tenantId,
                    subscriberId: (string) $collection->subscriber_id,
                    amountBdt: $amountBdt,
                    paymentReference: $paymentRef,
                    method: 'cash_field',
                );
                $journalEntryId = null;
            } else {
                $journalEntryId = $this->ledgerService->recordJournalEntry(
                    tenantId: $tenantId,
                    referenceType: 'field_cash_approval',
                    referenceId: $collectionId,
                    debitAccountCode: LedgerAccount::CODE_CASH_MFS_CLEARING,
                    creditAccountCode: LedgerAccount::CODE_ACCOUNTS_RECEIVABLE,
                    amountBdt: $amountBdt,
                    description: sprintf('Approved field cash collection %s', (string) $collection->receipt_number),
                    invoiceId: $collection->invoice_id !== null ? (string) $collection->invoice_id : null,
                );
            }

            DB::table('cash_collections')
                ->where('tenant_id', $tenantId)
                ->where('collection_id', $collectionId)
                ->update([
                    'status' => CashCollection::STATUS_APPROVED,
                    'approved_by' => $approverId,
                    'approved_at' => $now,
                    'journal_entry_id' => $journalEntryId,
                    'payment_reference' => $paymentRef,
                    'updated_at' => $now,
                ]);

            return [
                'collection_id' => $collectionId,
                'tenant_id' => $tenantId,
                'status' => CashCollection::STATUS_APPROVED,
                'amount_bdt' => $amountBdt,
                'approved_by' => $approverId,
                'journal_entry_id' => $journalEntryId,
                'payment_reference' => $paymentRef,
                'idempotent_replay' => false,
            ];
        });
    }

    /**
     * @return array{
     *   collection_id: string,
     *   tenant_id: int,
     *   status: string,
     *   rejected_by: int,
     *   rejection_reason: string,
     *   idempotent_replay: bool
     * }
     *
     * @throws AuthorizationException
     */
    public function reject(
        int $tenantId,
        string $collectionId,
        int $approverId,
        string $reason,
    ): array {
        $trimmedReason = trim($reason);
        if ($tenantId <= 0 || $approverId <= 0 || trim($collectionId) === '' || $trimmedReason === '') {
            throw new InvalidArgumentException('Valid tenant_id, collection_id, approver_id, and rejection reason are required.');
        }

        $now = Carbon::now();

        return DB::transaction(function () use ($tenantId, $collectionId, $approverId, $trimmedReason, $now): array {
            PostgresTenantGuc::set($tenantId);

            /** @var CashCollection|null $collection */
            $collection = CashCollection::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('collection_id', $collectionId)
                ->lockForUpdate()
                ->first();

            if ($collection === null) {
                throw new ModelNotFoundException("Cash collection '{$collectionId}' not found for tenant {$tenantId}.");
            }

            if ($collection->status === CashCollection::STATUS_REJECTED) {
                return [
                    'collection_id' => (string) $collection->collection_id,
                    'tenant_id' => $tenantId,
                    'status' => CashCollection::STATUS_REJECTED,
                    'rejected_by' => (int) $collection->getAttribute('rejected_by'),
                    'rejection_reason' => (string) ($collection->getAttribute('rejection_reason') ?? ''),
                    'idempotent_replay' => true,
                ];
            }

            if ($collection->status !== CashCollection::STATUS_PENDING) {
                throw new InvalidArgumentException(
                    "Cash collection '{$collectionId}' cannot be rejected from status '{$collection->status}'."
                );
            }

            if ((int) $collection->collector_id === $approverId) {
                throw new AuthorizationException('Collectors cannot self-reject their own cash collections.');
            }

            $storedReason = substr($trimmedReason, 0, 255);

            DB::table('cash_collections')
                ->where('tenant_id', $tenantId)
                ->where('collection_id', $collectionId)
                ->update([
                    'status' => CashCollection::STATUS_REJECTED,
                    'rejected_by' => $approverId,
                    'rejected_at' => $now,
                    'rejection_reason' => $storedReason,
                    'updated_at' => $now,
                ]);

            return [
                'collection_id' => $collectionId,
                'tenant_id' => $tenantId,
                'status' => CashCollection::STATUS_REJECTED,
                'rejected_by' => $approverId,
                'rejection_reason' => $storedReason,
                'idempotent_replay' => false,
            ];
        });
    }
}
