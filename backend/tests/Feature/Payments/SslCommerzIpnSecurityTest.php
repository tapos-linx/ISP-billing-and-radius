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
 * P0-05: SSLCOMMERZ IPN security — mandatory verify_sign and replay protection.
 *
 * Verifies unsigned/replayed SSLCOMMERZ IPN payloads are rejected (401/403/409)
 * by VerifyMfsReplayProtection middleware + mandatory signature verification.
 * Runs in MIKROTIK_MOCK_MODE with a mocked payment gateway (no live API calls).
 */
class SslCommerzIpnSecurityTest extends TestCase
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
                    'credentials' => ['store_id' => 'ssl_sec_store'],
                    'webhook_secret_encrypted' => $this->secret,
                ],
            );
        });
        Redis::flushdb();
    }

    private function basePayload(string $tranId): array
    {
        return [
            'tran_id' => $tranId,
            'val_id' => 'VAL_'.$tranId,
            'amount' => 1050.00,
            'currency' => 'BDT',
            'status' => 'VALID',
        ];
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

    public function test_rejects_missing_verify_sign_returns_401(): void
    {
        $payload = $this->basePayload('SSL_MISS_'.Str::random(8));
        unset($payload['verify_sign']);

        $res = $this->postJson('/api/v1/sslcommerz/ipn', $payload, $this->validHeaders());

        $res->assertStatus(401);
        $res->assertJsonFragment(['error' => 'Missing SSLCOMMERZ verify_sign signature']);
    }

    public function test_rejects_invalid_verify_sign_returns_403(): void
    {
        $payload = $this->basePayload('SSL_BAD_'.Str::random(8));
        $payload['verify_sign'] = 'forged_signature_'.Str::random(24);

        $res = $this->postJson('/api/v1/sslcommerz/ipn', $payload, $this->validHeaders());

        $res->assertStatus(403);
        $res->assertJsonFragment(['error' => 'Invalid SSLCOMMERZ verify_sign signature']);
    }

    public function test_rejects_expired_timestamp_returns_401(): void
    {
        $payload = $this->basePayload('SSL_TS_'.Str::random(8));
        $payload['verify_sign'] = $this->sign($payload);

        $res = $this->postJson('/api/v1/sslcommerz/ipn', $payload, array_merge($this->validHeaders(), [
            'X-Webhook-Timestamp' => (string) (time() - 900), // 15 min old
        ]));

        $res->assertStatus(401);
    }

    public function test_rejects_replayed_nonce_returns_409(): void
    {
        // Same fixture shape as test_valid_ipn_with_signature_and_nonce_is_accepted:
        // the controller resolves the tenant from value_a/value_b before it can
        // answer 200, so the first request needs a real invoice/subscriber pair.
        $subscriberId = (string) Str::uuid();
        $invoiceId = (string) Str::uuid();
        $tranId = 'SSL_REPLAY_'.Str::random(8);

        DB::table('subscribers')->insert([
            'subscriber_id' => $subscriberId,
            'tenant_id' => 1,
            'username' => 'ssl_replay_sub_'.Str::random(6),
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

        $payload = array_merge($this->basePayload($tranId), [
            'verify_sign' => $this->sign(array_merge($this->basePayload($tranId), [
                'value_a' => $subscriberId,
                'value_b' => $invoiceId,
            ])),
            'value_a' => $subscriberId,
            'value_b' => $invoiceId,
        ]);
        $headers = $this->validHeaders();

        // First use of the nonce is accepted (signature valid).
        $this->postJson('/api/v1/sslcommerz/ipn', $payload, $headers)->assertStatus(200);

        // Replay of the same nonce must be rejected by the middleware.
        $res = $this->postJson('/api/v1/sslcommerz/ipn', $payload, $headers);
        $res->assertStatus(409);
        $res->assertJsonFragment(['error' => 'Replay detected: nonce already used']);
    }

    public function test_valid_ipn_with_signature_and_nonce_is_accepted(): void
    {
        Queue::fake([RestoreSubscriberOnPaymentJob::class]);

        $subscriberId = (string) Str::uuid();
        $invoiceId = (string) Str::uuid();
        $tranId = 'SSL_OK_'.Str::random(12);

        DB::table('subscribers')->insert([
            'subscriber_id' => $subscriberId,
            'tenant_id' => 1,
            'username' => 'ssl_sec_sub_'.Str::random(6),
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

        $payload = array_merge($this->basePayload($tranId), [
            'verify_sign' => $this->sign(array_merge($this->basePayload($tranId), ['value_a' => $subscriberId, 'value_b' => $invoiceId])),
            'value_a' => $subscriberId,
            'value_b' => $invoiceId,
        ]);

        $res = $this->postJson('/api/v1/sslcommerz/ipn', $payload, $this->validHeaders());

        $res->assertStatus(200);
        $res->assertJsonFragment(['status' => 'success', 'tran_id' => $tranId]);
        Queue::assertPushedOn('critical', RestoreSubscriberOnPaymentJob::class);
    }
}
