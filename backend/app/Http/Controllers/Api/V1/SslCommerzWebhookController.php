<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RestoreSubscriberOnPaymentJob;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGatewayConfig;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Payments\WebhookIdempotencyService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\PreAuthTenantResolver;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * SSLCommerz IPN handler with tenant-scoped HMAC verification,
 * authoritative DB-backed idempotency, and atomic invoice settlement.
 */
class SslCommerzWebhookController extends Controller
{
    public function __construct(
        private readonly WebhookIdempotencyService $idempotencyService,
        private readonly DoubleEntryLedgerService $ledgerService,
        private readonly TenantContext $tenantContext
    ) {}

    public function ipn(Request $request): JsonResponse
    {
        $allowedKeys = array_flip([
            'tran_id',
            'val_id',
            'status',
            'amount',
            'currency',
            'value_a',
            'value_b',
            'verify_sign',
        ]);
        $source = $request->isJson() ? $request->json()->all() : $request->post();
        $rawFields = array_intersect_key($source, $allowedKeys);

        $tranId = trim((string) ($rawFields['tran_id'] ?? ''));
        $valId = trim((string) ($rawFields['val_id'] ?? $tranId));
        $status = trim((string) ($rawFields['status'] ?? ''));
        $valA = isset($rawFields['value_a']) && is_string($rawFields['value_a']) ? trim($rawFields['value_a']) : '';
        $valB = isset($rawFields['value_b']) && is_string($rawFields['value_b']) ? trim($rawFields['value_b']) : '';
        $verifySign = isset($rawFields['verify_sign']) && is_string($rawFields['verify_sign']) ? trim($rawFields['verify_sign']) : '';

        // 1. Fail closed on missing signature before any DB/validation leakage.
        if ($verifySign === '') {
            Log::warning('SSLCOMMERZ IPN rejected: missing verify_sign', ['tran_id' => $tranId]);

            return response()->json([
                'status' => 'rejected',
                'error' => 'Missing SSLCOMMERZ verify_sign signature',
            ], 401);
        }

        // 2. Pre-resolve invoice/subscriber/tenant solely from UUID fields to load
        //    tenant-scoped PaymentGatewayConfig credentials for HMAC verification.
        $binding = $this->resolveBinding($valA, $valB);
        $secrets = $this->resolveWebhookSecrets($binding['tenant_id']);

        $signedPayload = $this->payloadForSignature($rawFields);
        $signatureValid = false;
        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha256', json_encode($signedPayload, JSON_THROW_ON_ERROR), $secret);
            if (hash_equals($expected, $verifySign)) {
                $signatureValid = true;
                break;
            }
        }

        if (! $signatureValid) {
            Log::warning('SSLCOMMERZ IPN rejected: invalid verify_sign', ['tran_id' => $tranId]);

            return response()->json([
                'status' => 'rejected',
                'error' => 'Invalid SSLCOMMERZ verify_sign signature',
            ], 403);
        }

        // 3. Explicit input validation (only after signature is verified).
        $validator = Validator::make($rawFields, [
            'tran_id' => ['required', 'string', 'max:128'],
            'val_id' => ['nullable', 'string', 'max:128'],
            'status' => ['required', 'string', 'in:VALID,VALIDATED'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['nullable', 'string', 'max:8'],
            'value_a' => ['nullable', 'uuid'],
            'value_b' => ['nullable', 'uuid'],
            'verify_sign' => ['required', 'string', 'max:256'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'ignored',
                'message' => 'Transaction not completed or missing tran_id',
                'errors' => $validator->errors(),
            ], 400);
        }

        $validated = $validator->validated();
        $exactAmount = WebhookIdempotencyService::normalizeDecimalAmount($validated['amount']);

        $tenantId = $binding['tenant_id'];
        $invoiceId = $binding['invoice_id'];
        $subscriberId = $binding['subscriber_id'];

        if ($tenantId === null || $tenantId <= 0 || $invoiceId === null || $subscriberId === null) {
            Log::error('SSLCOMMERZ IPN rejected: unable to resolve valid tenant/invoice/subscriber binding', [
                'tran_id' => $tranId,
            ]);

            return response()->json([
                'status' => 'rejected',
                'error' => 'Unable to resolve tenant for transaction',
            ], 400);
        }

        // Bind tenant context for Eloquent/ledger operations within this request.
        $this->tenantContext->setTenantId($tenantId);
        $this->tenantContext->setSuperAdmin(false);

        // 4. Optional short-lived Redis lock + authoritative DB-backed claim.
        $this->idempotencyService->acquireShortLock($tenantId, 'sslcommerz', $tranId);

        try {
            $claim = $this->idempotencyService->claimTransaction(
                $tenantId,
                'sslcommerz',
                $tranId,
                $subscriberId,
                $invoiceId,
                $exactAmount
            );

            if ($claim !== WebhookIdempotencyService::CLAIM_CLAIMED) {
                return response()->json([
                    'status' => 'duplicate_ignored',
                    'message' => 'Transaction already processed or concurrent IPN received',
                ], 409);
            }
        } catch (\Throwable $e) {
            $this->idempotencyService->releaseShortLock($tenantId, 'sslcommerz', $tranId);
            Log::error('SSLCOMMERZ IPN idempotency claim failed', [
                'tenant_id' => $tenantId,
                'tran_id' => $tranId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'failed',
                'error' => 'Unable to claim IPN transaction; safe to retry',
            ], 500);
        }

        try {
            // 5. Single atomic DB transaction with row locks (lockForUpdate).
            DB::transaction(function () use ($tranId, $signedPayload, $subscriberId, $invoiceId, $exactAmount, $tenantId): void {
                PostgresTenantGuc::set($tenantId);

                $invoice = Invoice::where('invoice_id', $invoiceId)
                    ->where('subscriber_id', $subscriberId)
                    ->where('tenant_id', $tenantId)
                    ->lockForUpdate()
                    ->first();

                if ($invoice === null) {
                    throw new \RuntimeException('Invoice not found for given subscriber and tenant');
                }

                $subscriber = DB::table('subscribers')
                    ->where('subscriber_id', $subscriberId)
                    ->where('tenant_id', $tenantId)
                    ->lockForUpdate()
                    ->first();

                if ($subscriber === null) {
                    throw new \RuntimeException('Subscriber not found for given tenant');
                }

                // Ensure double-entry invoice issuance is recorded if not already posted
                $hasArEntry = DB::table('ledger_entries')
                    ->where('tenant_id', $tenantId)
                    ->where('invoice_id', $invoice->invoice_id)
                    ->where('debit_bdt', '>', 0)
                    ->exists();

                if (! $hasArEntry) {
                    $this->ledgerService->recordInvoiceIssuance($invoice);
                }

                // Single-shard Citus router update (include distribution key subscriber_id + tenant_id)
                DB::table('invoices')
                    ->where('invoice_id', $invoiceId)
                    ->where('subscriber_id', $subscriberId)
                    ->where('tenant_id', $tenantId)
                    ->update([
                        'status' => 'paid',
                        'paid_at' => now(),
                    ]);
                $invoice->status = 'paid';

                $payment = Payment::create([
                    'payment_id' => (string) Str::uuid(),
                    'invoice_id' => $invoiceId,
                    'subscriber_id' => $subscriberId,
                    'tenant_id' => $tenantId,
                    'amount_bdt' => $exactAmount,
                    'gateway' => 'sslcommerz',
                    'trx_id' => $tranId,
                    'status' => 'completed',
                    'paid_at' => now(),
                ]);

                // Post Double-Entry Payment Settlement (DR: Cash/MFS Clearing, CR: Accounts Receivable)
                $this->ledgerService->recordPaymentSettlement($invoice, $payment);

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

                $this->idempotencyService->recordSuccess(
                    'sslcommerz',
                    $tranId,
                    $signedPayload,
                    $subscriberId,
                    $tenantId
                );

                $this->idempotencyService->markProcessed($tenantId, 'sslcommerz', $tranId);
            });
        } catch (\Throwable $e) {
            $this->idempotencyService->markFailed($tenantId, 'sslcommerz', $tranId);
            Log::error('SSLCOMMERZ IPN settlement failed; marked failed for safe retry', [
                'tenant_id' => $tenantId,
                'tran_id' => $tranId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'failed',
                'error' => 'IPN processing failed; safe to retry',
            ], 500);
        } finally {
            $this->idempotencyService->releaseShortLock($tenantId, 'sslcommerz', $tranId);
        }

        // 6. Dispatch instant (<3s SLA) subscriber unblock on critical queue.
        RestoreSubscriberOnPaymentJob::dispatch(
            $subscriberId,
            $invoiceId,
            'sslcommerz',
            (float) $exactAmount,
            $tenantId
        )->onQueue('critical');

        Log::info('SSLCOMMERZ IPN processed successfully', [
            'tenant_id' => $tenantId,
            'tran_id' => $tranId,
            'val_id' => $valId,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'IPN processed and unblock dispatched',
            'tran_id' => $tranId,
        ]);
    }

    /**
     * Resolve and verify invoice→subscriber→tenant binding for both field orders:
     * (value_a=invoice, value_b=subscriber) and (value_a=subscriber, value_b=invoice).
     * Never falls back to an unbound subscriber tenant.
     *
     * @return array{tenant_id: ?int, invoice_id: ?string, subscriber_id: ?string}
     */
    private function resolveBinding(string $valA, string $valB): array
    {
        if (! Str::isUuid($valA) || ! Str::isUuid($valB)) {
            return ['tenant_id' => null, 'invoice_id' => null, 'subscriber_id' => null];
        }

        $tenant = PreAuthTenantResolver::resolveByInvoiceAndSubscriber($valA, $valB);
        if ($tenant !== null) {
            return ['tenant_id' => $tenant, 'invoice_id' => $valA, 'subscriber_id' => $valB];
        }

        $tenant = PreAuthTenantResolver::resolveByInvoiceAndSubscriber($valB, $valA);
        if ($tenant !== null) {
            return ['tenant_id' => $tenant, 'invoice_id' => $valB, 'subscriber_id' => $valA];
        }

        return ['tenant_id' => null, 'invoice_id' => null, 'subscriber_id' => null];
    }

    /**
     * Load tenant-scoped SSLCommerz webhook secret(s) from PaymentGatewayConfig.
     * When an active tenant config exists, ONLY that tenant's secret(s) are used.
     *
     * @return list<string>
     */
    private function resolveWebhookSecrets(?int $tenantId): array
    {
        if ($tenantId !== null && $tenantId > 0) {
            /** @var PaymentGatewayConfig|null $config */
            $config = DB::transaction(function () use ($tenantId): ?PaymentGatewayConfig {
                PostgresTenantGuc::set($tenantId);

                return PaymentGatewayConfig::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->where('provider', 'sslcommerz')
                    ->where('is_active', true)
                    ->first();
            });

            if ($config !== null) {
                $secrets = [];
                $primary = trim((string) ($config->webhook_secret_encrypted ?? ''));
                if ($primary !== '') {
                    $secrets[] = $primary;
                }

                $creds = is_array($config->credentials) ? $config->credentials : [];
                foreach (['webhook_secret', 'previous_webhook_secret'] as $key) {
                    $candidate = isset($creds[$key]) && is_string($creds[$key]) ? trim($creds[$key]) : '';
                    if ($candidate !== '' && ! in_array($candidate, $secrets, true)) {
                        $secrets[] = $candidate;
                    }
                }

                return $secrets;
            }
        }

        $fallback = trim((string) config('services.sslcommerz.webhook_secret', ''));

        return $fallback !== '' ? [$fallback] : [];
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
