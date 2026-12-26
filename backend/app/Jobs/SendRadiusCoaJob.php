<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Nas;
use App\Models\Subscriber;
use App\Services\Network\NasCircuitBreaker;
use App\Services\Radius\RadiusCoaService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Traits\InteractsWithTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Throwable;

/**
 * Phase 3 Task 3: Idempotent, storm-protected FreeRADIUS CoA / Disconnect job.
 *
 * Guarantees:
 * - Runs exclusively on the dedicated `radius-coa` queue (never inline in HTTP transactions).
 * - Deduplicated via ShouldBeUnique scoped by (tenant_id, subscriber_id, action, version).
 * - Retries with exponential backoff + jitter.
 * - Per-NAS rate limiting and NasCircuitBreaker guard prevent bulk expiry storms.
 * - Strict tenant_id verification between subscriber and NAS before sending CoA/PoD.
 * - Structured audit/failure logs strictly exclude RADIUS shared secrets and subscriber passwords.
 * - Subscriber authentication state (radcheck/radreply) is never mutated on job failure.
 */
class SendRadiusCoaJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, InteractsWithTenant, Queueable, SerializesModels;

    public const QUEUE_NAME = 'radius-coa';

    public const ACTION_COA_RATE_CHANGE = 'coa_rate_change';

    public const ACTION_DISCONNECT = 'disconnect';

    /** @var list<string> */
    public const VALID_ACTIONS = [
        self::ACTION_COA_RATE_CHANGE,
        self::ACTION_DISCONNECT,
    ];

    /**
     * Maximum retry attempts before moving to failed_jobs.
     */
    public int $tries = 4;

    /**
     * Per-attempt execution timeout in seconds.
     */
    public int $timeout = 10;

    /**
     * Uniqueness lock TTL in seconds.
     */
    public int $uniqueFor = 120;

    /**
     * Maximum CoA/PoD packets dispatched per NAS per decay window.
     */
    public int $maxPerNasPerWindow = 20;

    /**
     * Per-NAS rate-limit decay window in seconds.
     */
    public int $rateLimitDecaySeconds = 1;

    public function __construct(
        public int $tenantId,
        public string $subscriberId,
        public string $username,
        public string $action,
        public ?int $nasId = null,
        public ?string $rateLimit = null,
        public ?string $acctSessionId = null,
        public ?string $reason = null,
        public string $version = 'v1',
        public string $idempotencyKey = '',
    ) {
        if ($this->tenantId <= 0) {
            throw new InvalidArgumentException('SendRadiusCoaJob requires a positive tenantId.');
        }

        if (! in_array($this->action, self::VALID_ACTIONS, true)) {
            throw new InvalidArgumentException("Unsupported CoA action: {$this->action}");
        }

        if (trim($this->subscriberId) === '' || trim($this->username) === '') {
            throw new InvalidArgumentException('SendRadiusCoaJob requires non-empty subscriberId and username.');
        }

        if ($this->idempotencyKey === '') {
            $this->idempotencyKey = self::buildIdempotencyKey(
                tenantId: $this->tenantId,
                subscriberId: $this->subscriberId,
                action: $this->action,
                version: $this->version,
            );
        }

        $this->onQueue(self::QUEUE_NAME);
    }

    /**
     * Deterministic uniqueness key scoped by tenant + subscriber + action + version/window.
     */
    public function uniqueId(): string
    {
        return $this->idempotencyKey;
    }

    /**
     * Exponential backoff with jitter (seconds) to avoid thundering-herd retries.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        $bases = [5, 15, 45, 120];
        $delays = [];

        foreach ($bases as $base) {
            $jitter = random_int(1, max(2, intdiv($base, 3)));
            $delays[] = $base + $jitter;
        }

        return $delays;
    }

    public static function buildIdempotencyKey(
        int $tenantId,
        string $subscriberId,
        string $action,
        string $version,
    ): string {
        return "radius_coa:t{$tenantId}:s{$subscriberId}:a{$action}:v{$version}";
    }

    public function handle(RadiusCoaService $coaService, NasCircuitBreaker $circuitBreaker): void
    {
        $this->withTenantContext(function () use ($coaService, $circuitBreaker): void {
            PostgresTenantGuc::set($this->tenantId);

            // 1. Verify subscriber belongs to this tenant.
            /** @var Subscriber|null $subscriber */
            $subscriber = Subscriber::withoutGlobalScopes()
                ->where('subscriber_id', $this->subscriberId)
                ->where('tenant_id', $this->tenantId)
                ->first();

            if ($subscriber === null) {
                Log::warning('SendRadiusCoaJob rejected: subscriber not found in tenant', [
                    'tenant_id' => $this->tenantId,
                    'subscriber_id' => $this->subscriberId,
                    'action' => $this->action,
                    'idempotency_key' => $this->idempotencyKey,
                ]);

                throw new InvalidArgumentException(
                    "Subscriber {$this->subscriberId} does not belong to tenant {$this->tenantId}."
                );
            }

            // 2. Resolve and verify NAS belongs to the SAME tenant.
            $nas = $this->resolveTenantNas($subscriber);
            if ($this->nasId !== null && $nas === null) {
                Log::warning('SendRadiusCoaJob rejected: NAS tenant mismatch or not found', [
                    'tenant_id' => $this->tenantId,
                    'subscriber_id' => $this->subscriberId,
                    'nas_id' => $this->nasId,
                    'action' => $this->action,
                    'idempotency_key' => $this->idempotencyKey,
                ]);

                throw new InvalidArgumentException(
                    "NAS {$this->nasId} does not belong to tenant {$this->tenantId}."
                );
            }

            $nasIdentifier = $nas !== null ? (string) $nas->nasname : 'default';
            $rateKey = "radius-coa:nas:{$this->tenantId}:".($nas !== null ? (int) $nas->id : 'default');

            // 3. Circuit breaker storm protection.
            if ($nas !== null && $circuitBreaker->isOpen((string) $nas->nasname)) {
                $delay = 30 + random_int(5, 20);
                Log::warning('SendRadiusCoaJob deferred: NAS circuit breaker open', [
                    'tenant_id' => $this->tenantId,
                    'subscriber_id' => $this->subscriberId,
                    'username' => $this->username,
                    'nas_id' => (int) $nas->id,
                    'nas_ip' => (string) $nas->nasname,
                    'action' => $this->action,
                    'retry_delay_seconds' => $delay,
                    'idempotency_key' => $this->idempotencyKey,
                ]);

                $this->release($delay);

                return;
            }

            // 4. Per-NAS rate limit storm protection.
            $allowed = RateLimiter::attempt(
                $rateKey,
                $this->maxPerNasPerWindow,
                static function (): bool {
                    return true;
                },
                $this->rateLimitDecaySeconds,
            );

            if (! $allowed) {
                $retryAfter = max(1, RateLimiter::availableIn($rateKey));
                $delay = $retryAfter + random_int(1, 5);
                Log::warning('SendRadiusCoaJob deferred: per-NAS rate limit reached', [
                    'tenant_id' => $this->tenantId,
                    'subscriber_id' => $this->subscriberId,
                    'username' => $this->username,
                    'nas_id' => $nas !== null ? (int) $nas->id : null,
                    'nas_ip' => $nasIdentifier,
                    'action' => $this->action,
                    'retry_delay_seconds' => $delay,
                    'idempotency_key' => $this->idempotencyKey,
                ]);

                $this->release($delay);

                return;
            }

            // 5. Execute CoA / PoD strictly outside any DB transaction.
            try {
                $success = $this->executeCoa($coaService, $nas);

                Log::info('SendRadiusCoaJob completed', [
                    'tenant_id' => $this->tenantId,
                    'subscriber_id' => $this->subscriberId,
                    'username' => $this->username,
                    'nas_id' => $nas !== null ? (int) $nas->id : null,
                    'nas_ip' => $nasIdentifier,
                    'action' => $this->action,
                    'reason' => $this->reason,
                    'success' => $success,
                    'idempotency_key' => $this->idempotencyKey,
                ]);

                if (! $success) {
                    $coaService->recordDeadLetter(
                        subscriberId: $this->subscriberId,
                        username: $this->username,
                        nasIp: $nasIdentifier,
                        action: $this->action,
                        reason: "CoA {$this->action} returned false (attempt {$this->attempts()})",
                    );
                }
            } catch (Throwable $e) {
                // Never log shared secrets or subscriber passwords; sanitize message.
                $safeMessage = $this->sanitizeError($e->getMessage(), $nas !== null ? (string) ($nas->secret ?? '') : '');

                Log::error('SendRadiusCoaJob failed; subscriber auth state left intact', [
                    'tenant_id' => $this->tenantId,
                    'subscriber_id' => $this->subscriberId,
                    'username' => $this->username,
                    'nas_id' => $nas !== null ? (int) $nas->id : null,
                    'nas_ip' => $nasIdentifier,
                    'action' => $this->action,
                    'error' => $safeMessage,
                    'attempt' => $this->attempts(),
                    'idempotency_key' => $this->idempotencyKey,
                ]);

                $coaService->recordDeadLetter(
                    subscriberId: $this->subscriberId,
                    username: $this->username,
                    nasIp: $nasIdentifier,
                    action: $this->action,
                    reason: $safeMessage,
                );

                throw $e;
            }
        });
    }

    private function resolveTenantNas(Subscriber $subscriber): ?Nas
    {
        $targetNasId = $this->nasId ?? (isset($subscriber->nas_id) ? (int) $subscriber->nas_id : null);

        if ($targetNasId !== null && $targetNasId > 0) {
            /** @var Nas|null $nas */
            $nas = Nas::withoutGlobalScopes()
                ->where('id', $targetNasId)
                ->where('tenant_id', $this->tenantId)
                ->first();

            return $nas;
        }

        if (! empty($subscriber->nas_ip)) {
            /** @var Nas|null $nas */
            $nas = Nas::withoutGlobalScopes()
                ->where('nasname', (string) $subscriber->nas_ip)
                ->where('tenant_id', $this->tenantId)
                ->first();

            return $nas;
        }

        /** @var Nas|null $nas */
        $nas = Nas::withoutGlobalScopes()
            ->where('tenant_id', $this->tenantId)
            ->first();

        return $nas;
    }

    private function executeCoa(RadiusCoaService $coaService, ?Nas $nas): bool
    {
        if ($nas !== null) {
            $nasIp = (string) $nas->nasname;
            $coaPort = (int) ($nas->coa_port ?: 3799);
            $secret = config('mikrotik.mock', true)
                ? 'mock_mode_no_radius_secret'
                : (string) ($nas->secret ?? '');

            if ($this->action === self::ACTION_DISCONNECT) {
                return $coaService->disconnectSession(
                    username: $this->username,
                    nasIp: $nasIp,
                    secret: $secret,
                    acctSessionId: $this->acctSessionId,
                    coaPort: $coaPort,
                    subscriberId: $this->subscriberId,
                );
            }

            return $coaService->changeBandwidth(
                username: $this->username,
                nasIp: $nasIp,
                secret: $secret,
                rateLimit: (string) ($this->rateLimit ?? ''),
                acctSessionId: $this->acctSessionId,
                coaPort: $coaPort,
                subscriberId: $this->subscriberId,
            );
        }

        if ($this->action === self::ACTION_DISCONNECT) {
            return $coaService->disconnect($this->username, $this->subscriberId);
        }

        return $coaService->changeBandwidthForUser(
            $this->username,
            (string) ($this->rateLimit ?? ''),
            $this->subscriberId,
        );
    }

    private function sanitizeError(string $message, string $secret): string
    {
        $sanitized = $message;
        if ($secret !== '') {
            $sanitized = str_replace($secret, '[REDACTED]', $sanitized);
        }

        return substr($sanitized, 0, 500);
    }
}
