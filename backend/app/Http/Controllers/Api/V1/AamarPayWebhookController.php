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
 * aamarPay IPN / callback handler with tenant-scoped PaymentGatewayConfig
 * credential/HMAC verification (fail-closed, zero hardcoded secrets),
 * authoritative DB-backed idempotency, and atomic invoice settlement.
 */
final class AamarPayWebhookController extends Controller
{
    public function __construct(
        private readonly WebhookIdempotencyService $idempotencyService,
        private readonly DoubleEntryLedgerService $ledgerService,
        private readonly TenantContext $tenantContext
    ) {}

    public function ipn(Request $request): JsonResponse
    {
        $allowedKeys = array_flip([
            'mer_txnid',
            'pg_txnid',
            'pay_status',
            'amount',
            'currency',
            'opt_a',
            'opt_b',
            'store_id',
            'signature_key',
        ]);
        $source = $request->isJson() ? $request->json()->all() : $request->post();
        $rawFields = array_intersect_key($source, $allowedKeys);

        $merTxnid = trim((string) ($rawFields['mer_txnid'] ?? ''));
        $pgTxnid = trim((string) ($rawFields['pg_txnid'] ?? $merTxnid));
        $optA = isset($rawFields['opt_a']) && is_string($rawFields['opt_a']) ? trim($rawFields['opt_a']) : '';
        $optB = isset($rawFields['opt_b']) && is_string($rawFields['opt_b']) ? trim($rawFields['opt_b']) : '';
        $headerSignature = trim((string) $request->header('X-Webhook-Signature', ''));
        $payloadSignature = isset($rawFields['signature_key']) && is_string($rawFields['signature_key'])
            ? trim($rawFields['signature_key'])
            : '';
        $signature = $headerSignature !== '' ? $headerSignature : $payloadSignature;

        // 1. Fail closed on missing signature before leaking tenant/binding state.
        if ($signature === '') {
            Log::warning('aamarPay IPN rejected: missing signature', ['mer_txnid' => $merTxnid]);

            return response()->json([
                'status' => 'rejected',
                'error' => 'Missing aamarPay signature',
            ], 401);
        }

        // 2. Resolve invoice→subscriber→tenant binding strictly via PreAuthTenantResolver.
        $binding = $this->resolveBinding($optA, $optB);
        $secrets = $this->resolveTenantSecrets($binding['tenant_id']);

        if ($secrets === []) {
            Log::warning('aamarPay IPN rejected: tenant gateway config missing or inactive', [
                'mer_txnid' => $merTxnid,
            ]);

            return response()->json([
                'status' => 'rejected',
                'error' => 'Invalid aamarPay signature',
            ], 403);
        }

        $signedJson = json_encode($this->payloadForSignature($rawFields), JSON_THROW_ON_ERROR);
        $rawBody = (string) $request->getContent();
        $signatureValid = false;
        foreach ($secrets as $secret) {
            if (hash_equals(hash_hmac('sha256', $signedJson, $secret), $signature)
                || ($rawBody !== '' && hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature))) {
                $signatureValid = true;
                break;
            }
        }

        if (! $signatureValid) {
            Log::warning('aamarPay IPN rejected: invalid signature', ['mer_txnid' => $merTxnid]);

            return response()->json([
                'status' => 'rejected',
                'error' => 'Invalid aamarPay signature',
            ], 403);
        }

        // 3. Explicit input validation (after signature verification).
        $validator = Validator::make($rawFields, [
            'mer_txnid' => ['required', 'string', 'max:128'],
            'pg_txnid' => ['nullable', 'string', 'max:128'],
            'pay_status' => ['required', 'string', 'in:Successful'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['nullable', 'string', 'max:8'],
            'opt_a' => ['required', 'uuid'],
            'opt_b' => ['required', 'uuid'],
            'store_id' => ['nullable', 'string', 'max:128'],
            'signature_key' => ['nullable', 'string', 'max:256'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'ignored',
                'message' => 'Transaction not completed or invalid payload',
                'errors' => $validator->errors(),
            ], 400);
        }

        $validated = $validator->validated();
        $exactAmount = WebhookIdempotencyService::normalizeDecimalAmount($validated['amount']);

        $tenantId = $binding['tenant_id'];
        $invoiceId = $binding['invoice_id'];
        $subscriberId = $binding['subscriber_id'];

        if ($tenantId === null || $tenantId <= 0 || $invoiceId === null || $subscriberId === null) {
            Log::error('aamarPay IPN rejected: unable to resolve valid tenant/invoice/subscriber binding', [
                'mer_txnid' => $merTxnid,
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
        $this->idempotencyService->acquireShortLock($tenantId, 'aamarpay', $merTxnid);

        try {
            $claim = $this->idempotencyService->claimTransaction(
                $tenantId,
                'aamarpay',
                $merTxnid,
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
            $this->idempotencyService->releaseShortLock($tenantId, 'aamarpay', $merTxnid);
            Log::error('aamarPay IPN idempotency claim failed', [
                'tenant_id' => $tenantId,
                'mer_txnid' => $merTxnid,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'failed',
                'error' => 'Unable to claim IPN transaction; safe to retry',
            ], 500);
        }

        $signedPayload = $this->payloadForSignature($rawFields);

        try {
            // 5. Single atomic DB transaction with row locks (lockForUpdate).
            DB::transaction(function () use ($merTxnid, $signedPayload, $subscriberId, $invoiceId, $exactAmount, $tenantId): void {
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
                    'gateway' => 'aamarpay',
                    'trx_id' => $merTxnid,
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
                    'aamarpay',
                    $merTxnid,
                    $signedPayload,
                    $subscriberId,
                    $tenantId
                );

                $this->idempotencyService->markProcessed($tenantId, 'aamarpay', $merTxnid);
            });
        } catch (\Throwable $e) {
            $this->idempotencyService->markFailed($tenantId, 'aamarpay', $merTxnid);
            Log::error('aamarPay IPN settlement failed; marked failed for safe retry', [
                'tenant_id' => $tenantId,
                'mer_txnid' => $merTxnid,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'failed',
                'error' => 'IPN processing failed; safe to retry',
            ], 500);
        } finally {
            $this->idempotencyService->releaseShortLock($tenantId, 'aamarpay', $merTxnid);
        }

        // 6. Dispatch instant (<3s SLA) subscriber unblock on critical queue.
        RestoreSubscriberOnPaymentJob::dispatch(
            $subscriberId,
            $invoiceId,
            'aamarpay',
            (float) $exactAmount,
            $tenantId
        )->onQueue('critical');

        Log::info('aamarPay IPN processed successfully', [
            'tenant_id' => $tenantId,
            'mer_txnid' => $merTxnid,
            'pg_txnid' => $pgTxnid,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'IPN processed and unblock dispatched',
            'mer_txnid' => $merTxnid,
        ]);
    }

    /**
     * Resolve and verify invoice→subscriber→tenant binding strictly.
     *
     * @return array{tenant_id: ?int, invoice_id: ?string, subscriber_id: ?string}
     */
    private function resolveBinding(string $optA, string $optB): array
    {
        if (! Str::isUuid($optA) || ! Str::isUuid($optB)) {
            return ['tenant_id' => null, 'invoice_id' => null, 'subscriber_id' => null];
        }

        $tenant = PreAuthTenantResolver::resolveByInvoiceAndSubscriber($optA, $optB);
        if ($tenant !== null) {
            return ['tenant_id' => $tenant, 'invoice_id' => $optA, 'subscriber_id' => $optB];
        }

        $tenant = PreAuthTenantResolver::resolveByInvoiceAndSubscriber($optB, $optA);
        if ($tenant !== null) {
            return ['tenant_id' => $tenant, 'invoice_id' => $optB, 'subscriber_id' => $optA];
        }

        return ['tenant_id' => null, 'invoice_id' => null, 'subscriber_id' => null];
    }

    /**
     * Strictly load tenant-scoped aamarPay credentials from PaymentGatewayConfig.
     * Never falls back to hardcoded secrets or global defaults.
     *
     * @return list<string>
     */
    private function resolveTenantSecrets(?int $tenantId): array
    {
        if ($tenantId === null || $tenantId <= 0) {
            return [];
        }

        /** @var PaymentGatewayConfig|null $config */
        $config = DB::transaction(function () use ($tenantId): ?PaymentGatewayConfig {
            PostgresTenantGuc::set($tenantId);

            return PaymentGatewayConfig::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('provider', 'aamarpay')
                ->where('is_active', true)
                ->first();
        });

        if ($config === null) {
            return [];
        }

        $secrets = [];
        $primary = trim((string) ($config->webhook_secret_encrypted ?? ''));
        if ($primary !== '') {
            $secrets[] = $primary;
        }

        $creds = is_array($config->credentials) ? $config->credentials : [];
        foreach (['webhook_secret', 'signature_key', 'previous_webhook_secret'] as $key) {
            $candidate = isset($creds[$key]) && is_string($creds[$key]) ? trim($creds[$key]) : '';
            if ($candidate !== '' && ! in_array($candidate, $secrets, true)) {
                $secrets[] = $candidate;
            }
        }

        return $secrets;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function payloadForSignature(array $payload): array
    {
        $signed = $payload;
        unset($signed['signature_key'], $signed['verify_sign'], $signed['signature']);

        return $signed;
    }
}
