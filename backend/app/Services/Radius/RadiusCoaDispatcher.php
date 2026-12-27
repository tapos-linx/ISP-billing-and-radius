<?php

declare(strict_types=1);

namespace App\Services\Radius;

use App\Jobs\SendRadiusCoaJob;
use App\Models\Nas;
use App\Models\Subscriber;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Phase 3 Task 3: Idempotent, tenant-validated dispatcher for queued RADIUS CoA/Disconnect jobs.
 *
 * - Never sends synchronous UDP CoA/PoD packets inside HTTP requests or DB transactions.
 * - Verifies subscriber and NAS belong to the exact same tenant_id before dispatching.
 * - Deduplicates repeated triggers for the same (tenant_id, subscriber_id, action, version) window.
 * - Dispatches strictly onto the dedicated `radius-coa` queue (with optional stagger delay for bulk runs).
 */
class RadiusCoaDispatcher
{
    public const DEFAULT_DEDUPE_TTL_SECONDS = 120;

    /**
     * Dispatch an idempotent CoA bandwidth-change job for a subscriber plan change.
     */
    public function dispatchPlanChange(
        Subscriber $subscriber,
        string $newRateLimit,
        ?int $nasId = null,
        ?string $version = null,
        int $delaySeconds = 0,
        ?string $reason = 'plan_change',
    ): bool {
        $resolvedVersion = $version ?? $this->buildTimeWindowVersion("rate:{$newRateLimit}");

        return $this->dispatchValidated(
            subscriber: $subscriber,
            action: SendRadiusCoaJob::ACTION_COA_RATE_CHANGE,
            nasId: $nasId,
            rateLimit: $newRateLimit,
            version: $resolvedVersion,
            delaySeconds: $delaySeconds,
            reason: $reason,
        );
    }

    /**
     * Dispatch an idempotent Disconnect (PoD) job for subscriber expiry or suspension.
     */
    public function dispatchExpiryDisconnect(
        Subscriber $subscriber,
        ?int $nasId = null,
        ?string $version = null,
        int $delaySeconds = 0,
        ?string $reason = 'subscription_expired',
        ?RadiusSessionTarget $target = null,
    ): bool {
        if ($target !== null && ($target->tenantId !== (int) $subscriber->tenant_id
            || $target->subscriberId !== (string) $subscriber->subscriber_id
            || ($nasId !== null && $target->nasId !== $nasId))) {
            throw new InvalidArgumentException('Session target does not match subscriber or NAS.');
        }

        $resolvedVersion = $version ?? $this->buildTimeWindowVersion('expiry');

        return $this->dispatchValidated(
            subscriber: $subscriber,
            action: SendRadiusCoaJob::ACTION_DISCONNECT,
            nasId: $target?->nasId ?? $nasId,
            acctSessionId: $target?->acctSessionId,
            rateLimit: null,
            version: $resolvedVersion,
            delaySeconds: $delaySeconds,
            reason: $reason,
        );
    }

    /**
     * Validate tenant ownership of both subscriber and NAS, deduplicate, and enqueue SendRadiusCoaJob.
     */
    private function dispatchValidated(
        Subscriber $subscriber,
        string $action,
        ?int $nasId,
        ?string $rateLimit,
        string $version,
        int $delaySeconds,
        ?string $reason,
        ?string $acctSessionId = null,
    ): bool {
        $tenantId = (int) $subscriber->tenant_id;
        $subscriberId = (string) $subscriber->subscriber_id;
        $username = trim((string) $subscriber->username);

        if ($tenantId <= 0) {
            throw new InvalidArgumentException("Subscriber {$subscriberId} is missing a valid positive tenant_id.");
        }

        if ($subscriberId === '' || $username === '') {
            throw new InvalidArgumentException('Subscriber must have a non-empty subscriber_id and username.');
        }

        PostgresTenantGuc::set($tenantId);

        // Re-verify subscriber belongs to the declared tenant_id.
        $subExists = Subscriber::withoutGlobalScopes()
            ->where('subscriber_id', $subscriberId)
            ->where('tenant_id', $tenantId)
            ->exists();

        if (! $subExists) {
            throw new InvalidArgumentException(
                "Cross-tenant rejection: subscriber {$subscriberId} does not belong to tenant {$tenantId}."
            );
        }

        // Verify NAS belongs to the EXACT SAME tenant_id when specified.
        $targetNasId = $nasId;
        if ($targetNasId !== null && $targetNasId > 0) {
            $nasMatchesTenant = Nas::withoutGlobalScopes()
                ->where('id', $targetNasId)
                ->where('tenant_id', $tenantId)
                ->exists();

            if (! $nasMatchesTenant) {
                Log::warning('RadiusCoaDispatcher rejected cross-tenant NAS mismatch', [
                    'tenant_id' => $tenantId,
                    'subscriber_id' => $subscriberId,
                    'nas_id' => $targetNasId,
                    'action' => $action,
                ]);

                throw new InvalidArgumentException(
                    "Cross-tenant rejection: NAS {$targetNasId} does not belong to tenant {$tenantId}."
                );
            }
        } elseif ($targetNasId !== null) {
            $targetNasId = null;
        }

        $idempotencyKey = SendRadiusCoaJob::buildIdempotencyKey(
            tenantId: $tenantId,
            subscriberId: $subscriberId,
            action: $action,
            version: $version,
        );

        // Atomic deduplication guard so repeated triggers within the same window/version only enqueue once.
        $dedupeKey = "dedupe:{$idempotencyKey}";
        if (! Cache::add($dedupeKey, 1, now()->addSeconds(self::DEFAULT_DEDUPE_TTL_SECONDS))) {
            Log::info('RadiusCoaDispatcher skipped duplicate CoA trigger', [
                'tenant_id' => $tenantId,
                'subscriber_id' => $subscriberId,
                'username' => $username,
                'action' => $action,
                'idempotency_key' => $idempotencyKey,
            ]);

            return false;
        }

        $pending = SendRadiusCoaJob::dispatch(
            tenantId: $tenantId,
            subscriberId: $subscriberId,
            username: $username,
            action: $action,
            nasId: $targetNasId,
            rateLimit: $rateLimit,
            acctSessionId: $acctSessionId,
            reason: $reason,
            version: $version,
            idempotencyKey: $idempotencyKey,
        )->onQueue(SendRadiusCoaJob::QUEUE_NAME)->afterCommit();

        if ($delaySeconds > 0) {
            $pending->delay(now()->addSeconds($delaySeconds));
        }

        Log::info('RadiusCoaDispatcher enqueued CoA job', [
            'tenant_id' => $tenantId,
            'subscriber_id' => $subscriberId,
            'username' => $username,
            'nas_id' => $targetNasId,
            'action' => $action,
            'delay_seconds' => $delaySeconds,
            'idempotency_key' => $idempotencyKey,
        ]);

        return true;
    }

    /**
     * Build a deterministic 2-minute window version key when caller omits an explicit version.
     */
    private function buildTimeWindowVersion(string $prefix): string
    {
        $bucket = intdiv((int) now()->timestamp, self::DEFAULT_DEDUPE_TTL_SECONDS);

        return "{$prefix}:{$bucket}";
    }
}
