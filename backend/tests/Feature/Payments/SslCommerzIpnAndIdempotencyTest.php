<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Jobs\RestoreSubscriberOnPaymentJob;
use App\Models\PaymentGatewayConfig;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P0-05: SSLCOMMERZ IPN processing with replay protection + mandatory verify_sign.
 *
 * Updated to send the replay-protection headers (X-Webhook-Timestamp /
 * X-Webhook-Nonce) and a valid verify_sign HMAC, since the IPN route is now
 * guarded by VerifyMfsReplayProtection and mandatory signature verification.
 * Runs in MIKROTIK_MOCK_MODE with a mocked payment gateway.
 */
class SslCommerzIpnAndIdempotencyTest extends TestCase
{
    private string $secret = 'sslcommerz_test_secret_2026';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.testing' => true]);
        DB::transaction(function (): void {
            PostgresTenantGuc::set(1);
            PaymentGatewayConfig::withoutGlobalScopes()->updateOrCreate(
                ['tenant_id' => 1, 'provider' => 'sslcommerz'],
                [
                    'is_active' => true,
                    'is_sandbox' => true,
                    'credentials' => ['store_id' => 'ssl_idem_store'],
                    'webhook_secret_encrypted' => $this->secret,
                ],
            );
        });
        Redis::flushdb();
    }

    private function sign(array $payload): string
    {
        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), $this->secret);
    }

    private function validHeaders(): array
    {
        return [
            'X-Webhook-Timestamp' => (string) time(),
            'X-Webhook-Nonce' => 'nonce_'.bin2hex(random_bytes(8)),
        ];
    }

    public function test_sslcommerz_ipn_processes_payment_and_dispatches_instant_unblock(): void
    {
        Queue::fake([RestoreSubscriberOnPaymentJob::class]);

        $subscriberId = (string) Str::uuid();
        $invoiceId = (string) Str::uuid();
        $tranId = 'SSL_TX_'.Str::random(12);

        // 1. Seed subscriber & unpaid invoice
        DB::table('subscribers')->insert([
            'subscriber_id' => $subscriberId,
            'tenant_id' => 1,
            'username' => 'ssl_sub_'.Str::random(6),
            'status' => 'expired',
            'dunning_state' => 'expired',
            'expires_at' => now()->subDays(2),
            'created_at' => now(),
        ]);

        DB::table('invoices')->insert([
            'invoice_id' => $invoiceId,
            'subscriber_id' => $subscriberId,
            'tenant_id' => 1,
            'subtotal_bdt' => 1000.00,
            'vat_rate_percent' => 5.00,
            'vat_amount_bdt' => 50.00,
            'total_bdt' => 1050.00,
            'amount_bdt' => 1050.00,
            'status' => 'unpaid',
            'due_date' => now(),
            'created_at' => now(),
        ]);

        $payload = [
            'tran_id' => $tranId,
            'val_id' => 'VAL_'.$tranId,
            'amount' => 1050.00,
            'currency' => 'BDT',
            'status' => 'VALID',
            'value_a' => $subscriberId,
            'value_b' => $invoiceId,
            'verify_sign' => $this->sign([
                'tran_id' => $tranId,
                'val_id' => 'VAL_'.$tranId,
                'amount' => 1050.00,
                'currency' => 'BDT',
                'status' => 'VALID',
                'value_a' => $subscriberId,
                'value_b' => $invoiceId,
            ]),
        ];

        // 2. Submit IPN Webhook (with replay-protection headers + valid signature)
        $response = $this->postJson('/api/v1/sslcommerz/ipn', $payload, $this->validHeaders());
        $response->assertStatus(200);
        $response->assertJson([
            'status' => 'success',
            'tran_id' => $tranId,
        ]);

        // 3. Verify payment_webhook_logs record
        $log = DB::table('payment_webhook_logs')
            ->where('gateway', 'sslcommerz')
            ->where('idempotency_key', $tranId)
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('processed', $log->status);

        // 4. Verify payment row created
        $payment = DB::table('payments')->where('trx_id', $tranId)->first();
        $this->assertNotNull($payment);
        $this->assertEquals(1050.00, (float) $payment->amount_bdt);

        // 5. Verify RestoreSubscriberOnPaymentJob pushed on 'critical' queue (<3s SLA)
        Queue::assertPushedOn('critical', RestoreSubscriberOnPaymentJob::class, function ($job) use ($subscriberId, $invoiceId) {
            return $job->subscriberId === $subscriberId && $job->invoiceId === $invoiceId;
        });

        // 6. Replay of the same nonce is rejected by VerifyMfsReplayProtection.
        $replayResponse = $this->postJson('/api/v1/sslcommerz/ipn', $payload, $this->validHeaders());
        $replayResponse->assertStatus(409);
    }

    public function test_sslcommerz_ipn_replay_same_tran_id_new_nonce_is_duplicate_ignored(): void
    {
        Queue::fake([RestoreSubscriberOnPaymentJob::class]);

        $subscriberId = (string) Str::uuid();
        $invoiceId = (string) Str::uuid();
        $tranId = 'SSL_IDEM_'.Str::random(12);

        DB::table('subscribers')->insert([
            'subscriber_id' => $subscriberId,
            'tenant_id' => 1,
            'username' => 'ssl_idem_'.Str::random(6),
            'status' => 'expired',
            'dunning_state' => 'expired',
            'expires_at' => now()->subDays(2),
            'created_at' => now(),
        ]);
        DB::table('invoices')->insert([
            'invoice_id' => $invoiceId,
            'subscriber_id' => $subscriberId,
            'tenant_id' => 1,
            'total_bdt' => 1050.00,
            'amount_bdt' => 1050.00,
            'status' => 'unpaid',
            'due_date' => now(),
            'created_at' => now(),
        ]);

        $base = [
            'tran_id' => $tranId,
            'val_id' => 'VAL_'.$tranId,
            'amount' => 1050.00,
            'currency' => 'BDT',
            'status' => 'VALID',
            'value_a' => $subscriberId,
            'value_b' => $invoiceId,
        ];
        $base['verify_sign'] = $this->sign($base);

        // First attempt (new nonce) → processed.
        $this->postJson('/api/v1/sslcommerz/ipn', $base, $this->validHeaders())->assertStatus(200);

        // Same tran_id, brand-new nonce → controller-level idempotency replay.
        $replay = $this->postJson('/api/v1/sslcommerz/ipn', $base, $this->validHeaders());
        $replay->assertStatus(409);
        $replay->assertJson(['status' => 'duplicate_ignored']);
    }
}
