<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Contracts\Payments\WebhookIdempotencyInterface;
use App\Http\Controllers\Controller;
use App\Jobs\RestoreSubscriberOnPaymentJob;
use App\Models\Subscriber;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\PreAuthTenantResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SslCommerzWebhookController extends Controller
{
    public function __construct(
        private readonly WebhookIdempotencyInterface $idempotencyService
    ) {}

    public function ipn(Request $request): JsonResponse
    {
        $payload = $request->all();
        $tranId = (string) ($payload['tran_id'] ?? '');
        $valId = (string) ($payload['val_id'] ?? $tranId);
        $status = (string) ($payload['status'] ?? '');
        $amount = (float) ($payload['amount'] ?? 0.0);
        $valA = ! empty($payload['value_a']) ? (string) $payload['value_a'] : null;
        $valB = ! empty($payload['value_b']) ? (string) $payload['value_b'] : null;
        $verifySign = ! empty($payload['verify_sign']) ? (string) $payload['verify_sign'] : null;
        $sslcommerzSecret = (string) config('services.sslcommerz.webhook_secret', '');

        // P0-05: Mandatory verify_sign signature verification — fail closed on unsigned IPNs.
        if (empty($verifySign)) {
            Log::warning('SSLCOMMERZ IPN rejected: missing verify_sign', ['tran_id' => $tranId]);

            return response()->json([
                'status' => 'rejected',
                'error' => 'Missing SSLCOMMERZ verify_sign signature',
            ], 401);
        }
        if ($sslcommerzSecret === '' || ! hash_equals(
            hash_hmac('sha256', json_encode($this->payloadForSignature($payload), JSON_THROW_ON_ERROR), $sslcommerzSecret),
            $verifySign
        )) {
            Log::warning('SSLCOMMERZ IPN rejected: invalid verify_sign', ['tran_id' => $tranId]);

            return response()->json([
                'status' => 'rejected',
                'error' => 'Invalid SSLCOMMERZ verify_sign signature',
            ], 403);
        }

        if ($tranId === '' || ! in_array($status, ['VALID', 'VALIDATED'], true)) {
            return response()->json([
                'status' => 'ignored',
                'message' => 'Transaction not completed or missing tran_id',
            ], 400);
        }

        // 1. Acquire Redis Idempotency Lock
        $locked = $this->idempotencyService->verifyAndLock('sslcommerz', $tranId, $payload, $verifySign);
        if (! $locked) {
            return response()->json([
                'status' => 'duplicate_ignored',
                'message' => 'Transaction already processed or concurrent IPN received',
            ], 409);
        }

        // 2. Resolve invoice_id, subscriber_id, and tenant_id via SECURITY DEFINER pre-auth resolvers
        $invoiceId = null;
        $subscriberId = null;
        $tenantId = null;

        if ($valA) {
            $invTenant = PreAuthTenantResolver::resolveByInvoice($valA);
            if ($invTenant !== null) {
                $invoiceId = $valA;
                $tenantId = $invTenant;
                $subscriberId = $valB ?: DB::transaction(function () use ($valA, $invTenant): string {
                    PostgresTenantGuc::set($invTenant);

                    return (string) (DB::table('invoices')
                        ->where('invoice_id', $valA)
                        ->where('tenant_id', $invTenant)
                        ->value('subscriber_id') ?? '');
                });
            } else {
                $subscriberId = $valA;
                $invoiceId = $valB;
            }
        } elseif ($valB) {
            $invTenant = PreAuthTenantResolver::resolveByInvoice($valB);
            if ($invTenant !== null) {
                $invoiceId = $valB;
                $tenantId = $invTenant;
                $subscriberId = DB::transaction(function () use ($valB, $invTenant): string {
                    PostgresTenantGuc::set($invTenant);

                    return (string) (DB::table('invoices')
                        ->where('invoice_id', $valB)
                        ->where('tenant_id', $invTenant)
                        ->value('subscriber_id') ?? '');
                });
            }
        }

        // 3. Fallback tenant resolution if not resolved above
        if ($tenantId === null && $invoiceId) {
            $tenantId = PreAuthTenantResolver::resolveByInvoice($invoiceId);
        }
        if ($tenantId === null && $subscriberId) {
            $tenantId = PreAuthTenantResolver::resolveBySubscriber($subscriberId);
        }

        if ($tenantId === null || $tenantId <= 0) {
            Log::error('SSLCOMMERZ IPN rejected: unable to resolve tenant', ['tran_id' => $tranId]);

            return response()->json([
                'status' => 'rejected',
                'error' => 'Unable to resolve tenant for transaction',
            ], 400);
        }

        // 4. Database transaction to record log, payment, and immediate settlement
        DB::transaction(function () use ($tranId, $payload, $subscriberId, $invoiceId, $amount, $tenantId): void {
            PostgresTenantGuc::set($tenantId);

            $this->idempotencyService->recordSuccess(
                'sslcommerz',
                $tranId,
                $payload,
                $subscriberId,
                $tenantId
            );

            if ($subscriberId && $invoiceId) {
                DB::table('payments')->insert([
                    'tenant_id' => $tenantId,
                    'subscriber_id' => $subscriberId,
                    'invoice_id' => $invoiceId,
                    'amount_bdt' => $amount,
                    'gateway' => 'sslcommerz',
                    'trx_id' => $tranId,
                    'status' => 'completed',
                    'paid_at' => now(),
                    'created_at' => now(),
                ]);

                DB::table('invoices')
                    ->where('invoice_id', $invoiceId)
                    ->where('tenant_id', $tenantId)
                    ->update([
                        'status' => 'paid',
                        'paid_at' => now(),
                    ]);

                DB::table('subscribers')
                    ->where('subscriber_id', $subscriberId)
                    ->where('tenant_id', $tenantId)
                    ->update([
                        'status' => 'active',
                        'dunning_state' => 'active',
                        'expires_at' => now()->addDays(30),
                        'grace_until' => null,
                        'suspended_at' => null,
                    ]);
            }
        });

        // 5. Dispatch instant (<3s SLA) subscriber unblock on critical queue
        if ($subscriberId && $invoiceId) {
            RestoreSubscriberOnPaymentJob::dispatch(
                $subscriberId,
                $invoiceId,
                'sslcommerz',
                $amount,
                $tenantId
            )->onQueue('critical');
        }

        Log::info("SSLCOMMERZ IPN processed successfully for tran_id: {$tranId}, val_id: {$valId}");

        return response()->json([
            'status' => 'success',
            'message' => 'IPN processed and unblock dispatched',
            'tran_id' => $tranId,
        ]);
    }

    /**
     * Return the payload minus the signature field so the HMAC covers only the
     * signed data (a signature must never cover itself).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function payloadForSignature(array $payload): array
    {
        $signed = $payload;
        unset($signed['verify_sign'], $signed['signature']);

        return $signed;
    }
}
