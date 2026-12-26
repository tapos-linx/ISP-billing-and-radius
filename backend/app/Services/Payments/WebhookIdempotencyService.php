<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Payments\WebhookIdempotencyInterface;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use RuntimeException;

class WebhookIdempotencyService implements WebhookIdempotencyInterface
{
    public const STATE_RECEIVED = 'received';

    public const STATE_PROCESSING = 'processing';

    public const STATE_PROCESSED = 'processed';

    public const STATE_FAILED = 'failed';

    public const CLAIM_CLAIMED = 'claimed';

    public const CLAIM_DUPLICATE_PROCESSED = 'duplicate_processed';

    public const CLAIM_DUPLICATE_IN_PROGRESS = 'duplicate_in_progress';

    private const STALE_PROCESSING_SECONDS = 300;

    private const SHORT_LOCK_TTL_SECONDS = 30;

    /**
     * Atomically claim a transaction identity for processing.
     *
     * PostgreSQL ON CONFLICT on the unique (tenant_id, gateway, trx_id)
     * constraint is the authoritative idempotency gate. A row that is already
     * processed (or actively processing) is reported as a duplicate. A row in
     * failed state, or a stale processing claim, is safely re-claimed so a
     * legitimate gateway retry can complete.
     *
     * @return self::CLAIM_*
     */
    public function claimTransaction(
        int $tenantId,
        string $gateway,
        string $trxId,
        string $subscriberId,
        string $invoiceId,
        string|int|float $amountBdt
    ): string {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('WebhookIdempotencyService::claimTransaction requires a positive tenantId.');
        }

        $exactAmount = self::normalizeDecimalAmount($amountBdt);

        return DB::transaction(function () use ($tenantId, $gateway, $trxId, $subscriberId, $invoiceId, $exactAmount): string {
            PostgresTenantGuc::set($tenantId);

            if (DB::connection()->getDriverName() === 'pgsql') {
                $claimed = DB::selectOne(
                    "INSERT INTO payment_webhooks
                        (tenant_id, subscriber_id, invoice_id, gateway, trx_id, amount_bdt, hmac_verified, state, created_at, updated_at)
                     VALUES (?, ?::uuid, ?::uuid, ?, ?, ?::numeric(10,2), true, ?, now(), now())
                     ON CONFLICT (tenant_id, gateway, trx_id) DO UPDATE
                        SET state = EXCLUDED.state,
                            subscriber_id = EXCLUDED.subscriber_id,
                            invoice_id = EXCLUDED.invoice_id,
                            amount_bdt = EXCLUDED.amount_bdt,
                            hmac_verified = true,
                            updated_at = now()
                      WHERE payment_webhooks.state = ?
                         OR payment_webhooks.state = ?
                         OR (payment_webhooks.state = ? AND payment_webhooks.updated_at < now() - (?::int * interval '1 second'))
                     RETURNING webhook_id",
                    [
                        $tenantId,
                        $subscriberId,
                        $invoiceId,
                        $gateway,
                        $trxId,
                        $exactAmount,
                        self::STATE_PROCESSING,
                        self::STATE_FAILED,
                        self::STATE_RECEIVED,
                        self::STATE_PROCESSING,
                        self::STALE_PROCESSING_SECONDS,
                    ]
                );

                if ($claimed !== null) {
                    return self::CLAIM_CLAIMED;
                }

                $state = DB::table('payment_webhooks')
                    ->where('tenant_id', $tenantId)
                    ->where('gateway', $gateway)
                    ->where('trx_id', $trxId)
                    ->value('state');

                return $state === self::STATE_PROCESSED
                    ? self::CLAIM_DUPLICATE_PROCESSED
                    : self::CLAIM_DUPLICATE_IN_PROGRESS;
            }

            // Non-pgsql fallback (generic test drivers): select-then-write.
            $existing = DB::table('payment_webhooks')
                ->where('tenant_id', $tenantId)
                ->where('gateway', $gateway)
                ->where('trx_id', $trxId)
                ->first();

            if ($existing === null) {
                DB::table('payment_webhooks')->insert([
                    'tenant_id' => $tenantId,
                    'subscriber_id' => $subscriberId,
                    'invoice_id' => $invoiceId,
                    'gateway' => $gateway,
                    'trx_id' => $trxId,
                    'amount_bdt' => $exactAmount,
                    'hmac_verified' => true,
                    'state' => self::STATE_PROCESSING,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return self::CLAIM_CLAIMED;
            }

            $existingState = (string) ($existing->state ?? self::STATE_RECEIVED);
            if ($existingState === self::STATE_FAILED || $existingState === self::STATE_RECEIVED) {
                DB::table('payment_webhooks')
                    ->where('webhook_id', $existing->webhook_id)
                    ->update([
                        'state' => self::STATE_PROCESSING,
                        'subscriber_id' => $subscriberId,
                        'invoice_id' => $invoiceId,
                        'amount_bdt' => $exactAmount,
                        'hmac_verified' => true,
                        'updated_at' => now(),
                    ]);

                return self::CLAIM_CLAIMED;
            }

            return $existingState === self::STATE_PROCESSED
                ? self::CLAIM_DUPLICATE_PROCESSED
                : self::CLAIM_DUPLICATE_IN_PROGRESS;
        });
    }

    /**
     * Mark a claimed webhook processed. Must be called inside the same DB
     * transaction that posts the payment and balanced ledger entry.
     */
    public function markProcessed(int $tenantId, string $gateway, string $trxId): void
    {
        $updated = DB::table('payment_webhooks')
            ->where('tenant_id', $tenantId)
            ->where('gateway', $gateway)
            ->where('trx_id', $trxId)
            ->whereIn('state', [self::STATE_PROCESSING, self::STATE_RECEIVED])
            ->update([
                'state' => self::STATE_PROCESSED,
                'processed_at' => now(),
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new RuntimeException('Unable to mark webhook processed; claim state changed unexpectedly.');
        }
    }

    /**
     * Mark a claimed webhook failed so a legitimate gateway retry can succeed.
     */
    public function markFailed(int $tenantId, string $gateway, string $trxId): void
    {
        try {
            DB::transaction(function () use ($tenantId, $gateway, $trxId): void {
                PostgresTenantGuc::set($tenantId);

                DB::table('payment_webhooks')
                    ->where('tenant_id', $tenantId)
                    ->where('gateway', $gateway)
                    ->where('trx_id', $trxId)
                    ->whereIn('state', [self::STATE_PROCESSING, self::STATE_RECEIVED])
                    ->update([
                        'state' => self::STATE_FAILED,
                        'updated_at' => now(),
                    ]);
            });
        } catch (\Throwable $e) {
            Log::error('Failed to mark MFS webhook failed after processing error', [
                'tenant_id' => $tenantId,
                'gateway' => $gateway,
                'trx_id' => $trxId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Optional short-lived Redis lock. It is a performance optimization only;
     * the database unique constraint remains the financial source of truth.
     */
    public function acquireShortLock(int $tenantId, string $gateway, string $trxId): void
    {
        try {
            Redis::set($this->shortLockKey($tenantId, $gateway, $trxId), '1', 'EX', self::SHORT_LOCK_TTL_SECONDS, 'NX');
        } catch (\Throwable $e) {
            Log::warning('MFS webhook Redis lock unavailable; continuing with database idempotency', [
                'tenant_id' => $tenantId,
                'gateway' => $gateway,
                'trx_id' => $trxId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function releaseShortLock(int $tenantId, string $gateway, string $trxId): void
    {
        try {
            Redis::del($this->shortLockKey($tenantId, $gateway, $trxId));
        } catch (\Throwable $e) {
            Log::warning('MFS webhook Redis lock release skipped; Redis unavailable', [
                'tenant_id' => $tenantId,
                'gateway' => $gateway,
                'trx_id' => $trxId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function shortLockKey(int $tenantId, string $gateway, string $trxId): string
    {
        return "webhook:{$tenantId}:{$gateway}:{$trxId}";
    }

    /**
     * Normalize monetary input to an exact 2-decimal string without float math.
     */
    public static function normalizeDecimalAmount(string|int|float $value): string
    {
        if (is_int($value)) {
            return $value.'.00';
        }

        $raw = is_float($value) ? number_format($value, 2, '.', '') : trim($value);
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $raw, $matches) === 1) {
            $sign = $matches[1];
            $whole = ltrim($matches[2], '0');
            $whole = $whole === '' ? '0' : $whole;
            $fraction = substr(str_pad($matches[3] ?? '', 2, '0'), 0, 2);

            return "{$sign}{$whole}.{$fraction}";
        }

        throw new InvalidArgumentException('Invalid decimal amount supplied for webhook idempotency claim.');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifyAndLock(
        string $gateway,
        string $idempotencyKey,
        array $payload,
        ?string $signature = null
    ): bool {
        // 1. Signature validation if secret is configured and signature provided
        $secret = (string) config("services.{$gateway}.webhook_secret", config("services.{$gateway}.app_secret", ''));
        if ($secret !== '' && $signature !== null) {
            // Sign the payload minus any signature field (a signature never covers itself).
            $payloadForSignature = $payload;
            unset($payloadForSignature['verify_sign'], $payloadForSignature['signature']);
            $expected = hash_hmac('sha256', json_encode($payloadForSignature, JSON_THROW_ON_ERROR), $secret);
            if (! hash_equals($expected, $signature)) {
                return false;
            }
        }

        // 2. Atomic Redis SET lockKey 1 EX 86400 NX
        $lockKey = "webhook_idempotency:{$gateway}:{$idempotencyKey}";

        try {
            /** @var mixed $acquired */
            $acquired = Redis::set($lockKey, '1', 'EX', 86400, 'NX');

            return (bool) $acquired;
        } catch (\Throwable) {
            // Fallback to database uniqueness if Redis unavailable
            return ! DB::table('payment_webhook_logs')
                ->where('gateway', $gateway)
                ->where('idempotency_key', $idempotencyKey)
                ->exists();
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function recordSuccess(
        string $gateway,
        string $idempotencyKey,
        array $payload,
        ?string $subscriberId = null,
        int $tenantId = 1
    ): void {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('WebhookIdempotencyService::recordSuccess requires a positive tenantId.');
        }

        $encoded = json_encode($payload);
        $payloadHash = hash('sha256', $encoded !== false ? $encoded : '');

        DB::transaction(function () use ($gateway, $idempotencyKey, $subscriberId, $tenantId, $payloadHash, $encoded): void {
            PostgresTenantGuc::set($tenantId);

            DB::table('payment_webhook_logs')->updateOrInsert(
                [
                    'gateway' => $gateway,
                    'idempotency_key' => $idempotencyKey,
                ],
                [
                    'tenant_id' => $tenantId,
                    'subscriber_id' => $subscriberId,
                    'payload_hash' => $payloadHash,
                    'payload' => $encoded !== false ? $encoded : '{}',
                    'status' => 'processed',
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        });
    }

    public function verifyHmacSignature(string $payloadRaw, string $signature, string $secret): bool
    {
        $computed = hash_hmac('sha256', $payloadRaw, $secret);

        return hash_equals($computed, $signature);
    }
}
