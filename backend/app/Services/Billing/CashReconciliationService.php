<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\CashCollection;
use App\Models\User;
use App\Services\Audit\BillingAuditService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Daily field cash collection reconciliation workflow.
 *
 * Strict state machine: pending -> verified -> deposited.
 * Every transition runs inside DB::transaction() with lockForUpdate(),
 * tenant GUC binding, fail-closed policy authorization (no self-approval),
 * exact decimal string math, and tamper-evident BillingAuditService logging.
 */
class CashReconciliationService
{
    public const EVENT_VERIFIED = 'cash_collection.verified';

    public const EVENT_DEPOSITED = 'cash_collection.deposited';

    /** @var array<string, list<string>> */
    public const ALLOWED_TRANSITIONS = [
        CashCollection::STATUS_PENDING => [CashCollection::STATUS_VERIFIED],
        CashCollection::STATUS_VERIFIED => [CashCollection::STATUS_DEPOSITED],
        CashCollection::STATUS_DEPOSITED => [],
    ];

    public function __construct(
        private readonly BillingAuditService $auditService,
        private readonly RbacService $rbacService,
    ) {}

    /**
     * Transition a pending cash collection to verified.
     *
     * @throws ModelNotFoundException
     * @throws AuthorizationException
     * @throws DomainException
     */
    public function verify(
        string $collectionId,
        User $actor,
        ?string $notes = null,
        ?string $ipAddress = null,
    ): CashCollection {
        return $this->transition(
            collectionId: $collectionId,
            actor: $actor,
            targetStatus: CashCollection::STATUS_VERIFIED,
            ability: 'verify',
            eventType: self::EVENT_VERIFIED,
            depositReference: null,
            notes: $notes,
            ipAddress: $ipAddress,
        );
    }

    /**
     * Transition a verified cash collection to deposited.
     *
     * @throws InvalidArgumentException
     * @throws ModelNotFoundException
     * @throws AuthorizationException
     * @throws DomainException
     */
    public function deposit(
        string $collectionId,
        User $actor,
        string $depositReference,
        ?string $notes = null,
        ?string $ipAddress = null,
    ): CashCollection {
        $trimmedRef = trim($depositReference);
        if ($trimmedRef === '') {
            throw new InvalidArgumentException('Deposit reference is required when marking a cash collection as deposited.');
        }

        if (mb_strlen($trimmedRef) > 128) {
            throw new InvalidArgumentException('Deposit reference must not exceed 128 characters.');
        }

        return $this->transition(
            collectionId: $collectionId,
            actor: $actor,
            targetStatus: CashCollection::STATUS_DEPOSITED,
            ability: 'deposit',
            eventType: self::EVENT_DEPOSITED,
            depositReference: $trimmedRef,
            notes: $notes,
            ipAddress: $ipAddress,
        );
    }

    /**
     * Check whether a status transition is permitted by the strict state machine.
     */
    public function canTransition(string $fromStatus, string $toStatus): bool
    {
        return in_array($toStatus, self::ALLOWED_TRANSITIONS[$fromStatus] ?? [], true);
    }

    private function transition(
        string $collectionId,
        User $actor,
        string $targetStatus,
        string $ability,
        string $eventType,
        ?string $depositReference,
        ?string $notes,
        ?string $ipAddress,
    ): CashCollection {
        $normalizedRole = $this->rbacService->normalizeRole((string) $actor->role);
        $isSuperAdmin = $normalizedRole === RbacService::ROLE_SUPER_ADMIN;

        if (! $isSuperAdmin && ((int) $actor->tenant_id) <= 0) {
            throw new InvalidArgumentException('Actor must belong to a valid tenant.');
        }

        $sanitizedNotes = $this->sanitizeNotes($notes);

        return DB::transaction(function () use (
            $collectionId,
            $actor,
            $targetStatus,
            $ability,
            $eventType,
            $depositReference,
            $sanitizedNotes,
            $ipAddress,
            $normalizedRole,
            $isSuperAdmin,
        ): CashCollection {
            if ($isSuperAdmin) {
                PostgresTenantGuc::setSuperAdmin(true);
            } else {
                PostgresTenantGuc::set((int) $actor->tenant_id);
            }

            $query = CashCollection::withoutGlobalScopes()
                ->where('collection_id', $collectionId);

            if (! $isSuperAdmin) {
                $query->where('tenant_id', (int) $actor->tenant_id);
            }

            /** @var CashCollection|null $collection */
            $collection = $query->lockForUpdate()->first();

            if ($collection === null) {
                throw (new ModelNotFoundException)->setModel(CashCollection::class, [$collectionId]);
            }

            Gate::forUser($actor)->authorize($ability, $collection);

            $fromStatus = (string) $collection->status;
            if (! $this->canTransition($fromStatus, $targetStatus)) {
                throw new DomainException(
                    "Invalid cash collection transition from '{$fromStatus}' to '{$targetStatus}' for collection {$collection->collection_id}."
                );
            }

            $amountBdt = $this->normalizeAmountBdt((string) $collection->getRawOriginal('amount_bdt'));
            $now = now();

            $prevState = [
                'tenant_id' => (int) $collection->tenant_id,
                'status' => $fromStatus,
                'amount_bdt' => $amountBdt,
                'collector_id' => $collection->collector_id !== null ? (int) $collection->collector_id : null,
                'receipt_number' => (string) $collection->receipt_number,
                'verified_by' => $collection->verified_by !== null ? (int) $collection->verified_by : null,
                'verified_at' => $collection->verified_at?->toIso8601String(),
                'deposited_by' => $collection->deposited_by !== null ? (int) $collection->deposited_by : null,
                'deposited_at' => $collection->deposited_at?->toIso8601String(),
                'deposit_reference' => $collection->deposit_reference,
            ];

            $updates = [
                'status' => $targetStatus,
            ];

            if ($targetStatus === CashCollection::STATUS_VERIFIED) {
                $updates['verified_by'] = (int) $actor->id;
                $updates['verified_at'] = $now;
            } elseif ($targetStatus === CashCollection::STATUS_DEPOSITED) {
                $updates['deposited_by'] = (int) $actor->id;
                $updates['deposited_at'] = $now;
                $updates['deposit_reference'] = $depositReference;
            }

            if ($sanitizedNotes !== null) {
                $existingNotes = trim((string) ($collection->notes ?? ''));
                $updates['notes'] = $existingNotes === ''
                    ? $sanitizedNotes
                    : $existingNotes."\n".$sanitizedNotes;
            }

            $collection->forceFill($updates)->save();

            $newState = [
                'tenant_id' => (int) $collection->tenant_id,
                'from_status' => $fromStatus,
                'to_status' => $targetStatus,
                'status' => $targetStatus,
                'amount_bdt' => $amountBdt,
                'collector_id' => $collection->collector_id !== null ? (int) $collection->collector_id : null,
                'receipt_number' => (string) $collection->receipt_number,
                'actor_id' => (int) $actor->id,
                'actor_role' => $normalizedRole,
                'verified_by' => $collection->verified_by !== null ? (int) $collection->verified_by : null,
                'verified_at' => $collection->verified_at?->toIso8601String(),
                'deposited_by' => $collection->deposited_by !== null ? (int) $collection->deposited_by : null,
                'deposited_at' => $collection->deposited_at?->toIso8601String(),
                'deposit_reference' => $collection->deposit_reference,
                'notes' => $sanitizedNotes,
                'transitioned_at' => $now->toIso8601String(),
            ];

            $this->auditService->logEvent(
                eventType: $eventType,
                entityType: 'cash_collection',
                entityId: (string) $collection->collection_id,
                actorType: $normalizedRole,
                actorId: (string) $actor->id,
                prevState: $prevState,
                newState: $newState,
                ipAddress: $ipAddress,
            );

            return $collection->fresh() ?? $collection;
        });
    }

    /**
     * Normalize exact decimal string amount without floating-point math.
     */
    private function normalizeAmountBdt(string $raw): string
    {
        $trimmed = trim($raw);
        if (preg_match('/^\d+(?:\.\d{1,2})?$/', $trimmed) !== 1) {
            throw new InvalidArgumentException("Invalid exact decimal BDT amount: {$trimmed}");
        }

        [$whole, $frac] = array_pad(explode('.', $trimmed, 2), 2, '');

        return $whole.'.'.str_pad($frac, 2, '0');
    }

    private function sanitizeNotes(?string $notes): ?string
    {
        if ($notes === null) {
            return null;
        }

        $trimmed = trim($notes);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 1000);
    }
}
