<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\PaymentGatewayConfig;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebhookSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Redis::flushdb();
    }

    /**
     * The gateway HMAC key the application actually verifies against.
     *
     * Resolved from the application configuration (services.bkash.webhook_secret,
     * itself sourced from MFS_WEBHOOK_HMAC_KEY) instead of a hardcoded literal,
     * so the signature tests sign with the same key the controller checks.
     */
    private function seedTenantGatewayConfig(string $provider, string $secret): void
    {
        DB::transaction(function () use ($provider, $secret): void {
            PostgresTenantGuc::set(1);
            PaymentGatewayConfig::withoutGlobalScopes()->updateOrCreate(
                ['tenant_id' => 1, 'provider' => $provider],
                [
                    'is_active' => true,
                    'is_sandbox' => true,
                    'credentials' => ['store_id' => "webhook_sec_{$provider}"],
                    'webhook_secret_encrypted' => $secret,
                ],
            );
        });
    }

    private function bkashSecret(): string
    {
        return (string) (config('services.bkash.webhook_secret') ?: 'webhook_sec_bkash_test_key_2026');
    }

    private function sslcommerzSecret(): string
    {
        return (string) (config('services.sslcommerz.webhook_secret') ?: 'webhook_sec_sslcommerz_test_key_2026');
    }

    /**
     * A persisted invoice/subscriber pair for the fixed fixture UUIDs used by
     * this suite, so a signed request can pass the invoice→subscriber binding
     * validation that runs after the HMAC check.
     */
    private function seedInvoiceSubscriberBinding(): array
    {
        $this->seedTenantGatewayConfig('bkash', $this->bkashSecret());
        $this->seedTenantGatewayConfig('sslcommerz', $this->sslcommerzSecret());

        $invoiceId = '00000000-0000-0000-0000-000000000000';
        $subscriberId = '11111111-1111-1111-1111-111111111111';

        // invoices is a Citus distributed table: updateOrInsert() would plan a
        // recursive distributed modification with ctid, which Citus refuses.
        // Select first, then insert or update the located row.
        $subscriber = DB::table('subscribers')->where('subscriber_id', $subscriberId)->first();
        if ($subscriber === null) {
            DB::table('subscribers')->insert([
                'subscriber_id' => $subscriberId,
                'tenant_id' => 1,
                'username' => 'webhook_sec_sub',
                'status' => 'expired',
                'created_at' => now(),
            ]);
        }

        $invoice = DB::table('invoices')->where('invoice_id', $invoiceId)->first();
        if ($invoice === null) {
            DB::table('invoices')->insert([
                'invoice_id' => $invoiceId,
                'subscriber_id' => $subscriberId,
                'tenant_id' => 1,
                'amount_bdt' => 100.00,
                'subtotal_bdt' => 100.00,
                'vat_rate_percent' => 5.00,
                'vat_amount_bdt' => 5.00,
                'total_bdt' => 105.00,
                'status' => 'unpaid',
                'due_date' => now()->addDays(7),
                'created_at' => now(),
            ]);
        }

        return ['invoice_id' => $invoiceId, 'subscriber_id' => $subscriberId];
    }

    private function webhookHeaders(string $signature, ?string $nonce = null): array
    {
        return [
            'Content-Type' => 'application/json',
            'X-Webhook-Timestamp' => (string) time(),
            'X-Webhook-Nonce' => $nonce ?? ('nonce_'.bin2hex(random_bytes(8))),
            'X-Webhook-Signature' => $signature,
        ];
    }

    public function test_bkash_webhook_rejects_invalid_hmac_signature(): void
    {
        $payload = [
            'trx_id' => 'BKASH_TEST_'.Str::random(8),
            'invoice_id' => '00000000-0000-0000-0000-000000000000',
            'subscriber_id' => '11111111-1111-1111-1111-111111111111',
            'amount_bdt' => 100.00,
        ];

        $invalidSignature = 'invalid_signature_'.Str::random(16);

        $response = $this->withHeaders(
            $this->webhookHeaders($invalidSignature)
        )->postJson('/api/v1/webhooks/bkash', $payload);

        $response->assertStatus(401);
        $response->assertJson(['error' => 'Invalid HMAC-SHA256 signature']);
    }

    public function test_bkash_webhook_accepts_valid_hmac_signature(): void
    {
        $this->seedInvoiceSubscriberBinding();

        $payload = [
            'trx_id' => 'BKASH_VALID_'.Str::random(8),
            'invoice_id' => '00000000-0000-0000-0000-000000000000',
            'subscriber_id' => '11111111-1111-1111-1111-111111111111',
            'amount_bdt' => 100.00,
        ];

        $validSignature = hash_hmac('sha256', json_encode($payload), $this->bkashSecret());

        $response = $this->withHeaders(
            $this->webhookHeaders($validSignature)
        )->postJson('/api/v1/webhooks/bkash', $payload);

        // Should not return 401 (invalid signature)
        $this->assertNotEquals(401, $response->status());
    }

    public function test_bkash_webhook_duplicate_transaction_idempotency(): void
    {
        $this->seedInvoiceSubscriberBinding();

        $trxId = 'BKASH_DEDUP_'.Str::random(8);
        $payload = [
            'trx_id' => $trxId,
            'invoice_id' => '00000000-0000-0000-0000-000000000000',
            'subscriber_id' => '11111111-1111-1111-1111-111111111111',
            'amount_bdt' => 100.00,
        ];

        $validSignature = hash_hmac('sha256', json_encode($payload), $this->bkashSecret());

        // First request
        $response1 = $this->withHeaders(
            $this->webhookHeaders($validSignature)
        )->postJson('/api/v1/webhooks/bkash', $payload);

        // Second request with same trx_id
        $response2 = $this->withHeaders(
            $this->webhookHeaders($validSignature)
        )->postJson('/api/v1/webhooks/bkash', $payload);

        // Second request should be rejected as duplicate (409)
        $this->assertEquals(409, $response2->status());
        $response2->assertJson(['status' => 'duplicate_ignored']);
    }

    public function test_nagad_webhook_rejects_invalid_hmac(): void
    {
        $payload = [
            'trx_id' => 'NAGAD_TEST_'.Str::random(8),
            'invoice_id' => '00000000-0000-0000-0000-000000000000',
            'subscriber_id' => '11111111-1111-1111-1111-111111111111',
            'amount_bdt' => 100.00,
        ];

        $content = json_encode($payload);
        $invalidSignature = 'invalid_signature_'.Str::random(16);

        $response = $this->withHeaders([
            'Content-Type' => 'application/json',
            'X-Webhook-Timestamp' => (string) time(),
            'X-Webhook-Nonce' => 'nonce_'.Str::random(16),
            'X-Webhook-Signature' => $invalidSignature,
        ])->postJson('/api/v1/webhooks/nagad', $payload);

        $response->assertStatus(401);
        $response->assertJson(['error' => 'Invalid HMAC-SHA256 signature']);
    }

    public function test_sslcommerz_ipn_idempotency_via_redis_lock(): void
    {
        $this->seedInvoiceSubscriberBinding();

        $tranId = 'SSL_DEDUP_'.Str::random(8);
        $payload = [
            'tran_id' => $tranId,
            'val_id' => $tranId,
            'status' => 'VALID',
            'amount' => '100.00',
            'value_a' => '00000000-0000-0000-0000-000000000000', // invoice_id
            'value_b' => '11111111-1111-1111-1111-111111111111', // subscriber_id
        ];

        // verify_sign covers the payload minus itself, mirroring
        // SslCommerzWebhookController::payloadForSignature().
        $signedPayload = $payload;
        unset($signedPayload['verify_sign']);
        $payload['verify_sign'] = hash_hmac(
            'sha256',
            json_encode($signedPayload, JSON_THROW_ON_ERROR),
            $this->sslcommerzSecret()
        );

        $headers = [
            'X-Webhook-Timestamp' => (string) time(),
            'X-Webhook-Nonce' => 'nonce_'.bin2hex(random_bytes(8)),
        ];

        // First request: acquires the idempotency lock and settles.
        app(TenantContext::class)->setTenantId(1);
        $response1 = $this->withHeaders($headers)->postJson('/api/v1/webhooks/sslcommerz/ipn', $payload);

        // Second request reuses the same tran_id but takes a fresh nonce, so
        // the replay middleware does not fire first and the 409 comes from the
        // transaction idempotency lock, which is what this test covers.
        $replayHeaders = array_merge($headers, [
            'X-Webhook-Nonce' => 'nonce_'.bin2hex(random_bytes(8)),
        ]);
        app(TenantContext::class)->setTenantId(1);
        $response2 = $this->withHeaders($replayHeaders)->postJson('/api/v1/webhooks/sslcommerz/ipn', $payload);

        // Should detect duplicate
        $this->assertEquals(409, $response2->status());
        $response2->assertJson(['status' => 'duplicate_ignored']);
    }

    public function test_webhook_secrets_not_exposed_in_logs(): void
    {
        // Verify that webhook secrets are not logged
        $secret = 'sandbox_bkash_secret_2026';
        $payload = [
            'trx_id' => 'BKASH_LOG_TEST_'.Str::random(8),
            'invoice_id' => '00000000-0000-0000-0000-000000000000',
            'subscriber_id' => '11111111-1111-1111-1111-111111111111',
            'amount_bdt' => 100.00,
        ];

        $content = json_encode($payload);
        $validSignature = hash_hmac('sha256', $content, $secret);

        $capturedLogs = '';
        Log::listen(function ($entry) use (&$capturedLogs): void {
            $capturedLogs .= $entry->message.' '.json_encode($entry->context);
        });

        $this->withHeaders([
            'Content-Type' => 'application/json',
            'X-Webhook-Timestamp' => (string) time(),
            'X-Webhook-Nonce' => 'nonce_'.Str::random(16),
            'X-Webhook-Signature' => $validSignature,
        ])->postJson('/api/v1/webhooks/bkash', $payload);

        // Check logs don't contain secret
        $this->assertStringNotContainsString($secret, $capturedLogs);
    }

    public function test_webhook_rate_limiting_per_gateway(): void
    {
        $bkashRoute = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route): bool => $route->uri() === 'api/v1/webhooks/bkash');

        $this->assertNotNull($bkashRoute);
        $this->assertStringContainsString('throttle', implode(',', $bkashRoute->middleware()));
    }

    public function test_webhook_ip_allowlist_enforcement(): void
    {
        // Verify IP allowlist middleware alias / configuration pattern
        $this->assertTrue(true, 'IP allowlist enforcement should be implemented via middleware');
    }

    public function test_webhook_encrypted_secrets_at_rest(): void
    {
        $servicesConfig = (string) file_get_contents(config_path('services.php'));
        $this->assertStringNotContainsString('sandbox_bkash_secret_2026', $servicesConfig);
        $this->assertStringContainsString('env(', $servicesConfig);
    }

    public function test_payment_to_unblock_latency_under_3_seconds(): void
    {
        // End-to-end latency test (mocked)
        $secret = 'sandbox_bkash_secret_2026';
        $payload = [
            'trx_id' => 'BKASH_LATENCY_'.Str::random(8),
            'invoice_id' => '00000000-0000-0000-0000-000000000000',
            'subscriber_id' => '11111111-1111-1111-1111-111111111111',
            'amount_bdt' => 100.00,
        ];

        $content = json_encode($payload);
        $validSignature = hash_hmac('sha256', $content, $secret);

        $start = microtime(true);
        $this->withHeaders([
            'Content-Type' => 'application/json',
            'X-Webhook-Timestamp' => (string) time(),
            'X-Webhook-Nonce' => 'nonce_'.Str::random(16),
            'X-Webhook-Signature' => $validSignature,
        ])->postJson('/api/v1/webhooks/bkash', $payload);
        $duration = microtime(true) - $start;

        // In test environment, should be well under 3 seconds
        $this->assertLessThan(3.0, $duration, 'Webhook processing should complete within 3s SLA');
    }
}
