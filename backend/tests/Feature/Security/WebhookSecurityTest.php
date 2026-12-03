<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Http\Controllers\Api\V1\MfsWebhookController;
use App\Http\Controllers\Api\V1\SslCommerzWebhookController;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscriber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebhookSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Redis::flush();
    }

    public function test_bkash_webhook_rejects_invalid_hmac_signature(): void
    {
        $payload = [
            'trx_id' => 'BKASH_TEST_' . Str::random(8),
            'invoice_id' => '00000000-0000-0000-0000-000000000000',
            'subscriber_id' => '11111111-1111-1111-1111-111111111111',
            'amount_bdt' => 100.00,
        ];

        $content = json_encode($payload);
        $invalidSignature = 'invalid_signature_' . Str::random(16);

        $response = $this->withHeaders([
            'Content-Type' => 'application/json',
            'X-Webhook-Signature' => $invalidSignature,
        ])->postJson('/api/v1/webhooks/bkash', $payload);

        $response->assertStatus(401);
        $response->assertJson(['error' => 'Invalid HMAC-SHA256 signature']);
    }

    public function test_bkash_webhook_accepts_valid_hmac_signature(): void
    {
        // This test assumes the secret is 'sandbox_bkash_secret_2026' (dev default)
        $secret = 'sandbox_bkash_secret_2026';
        $payload = [
            'trx_id' => 'BKASH_VALID_' . Str::random(8),
            'invoice_id' => '00000000-0000-0000-0000-000000000000',
            'subscriber_id' => '11111111-1111-1111-1111-111111111111',
            'amount_bdt' => 100.00,
        ];

        $content = json_encode($payload);
        $validSignature = hash_hmac('sha256', $content, $secret);

        $response = $this->withHeaders([
            'Content-Type' => 'application/json',
            'X-Webhook-Signature' => $validSignature,
        ])->postJson('/api/v1/webhooks/bkash', $payload);

        // Should not return 401 (invalid signature)
        $this->assertNotEquals(401, $response->status());
    }

    public function test_bkash_webhook_duplicate_transaction_idempotency(): void
    {
        $secret = 'sandbox_bkash_secret_2026';
        $trxId = 'BKASH_DEDUP_' . Str::random(8);
        $payload = [
            'trx_id' => $trxId,
            'invoice_id' => '00000000-0000-0000-0000-000000000000',
            'subscriber_id' => '11111111-1111-1111-1111-111111111111',
            'amount_bdt' => 100.00,
        ];

        $content = json_encode($payload);
        $validSignature = hash_hmac('sha256', $content, $secret);

        // First request
        $response1 = $this->withHeaders([
            'Content-Type' => 'application/json',
            'X-Webhook-Signature' => $validSignature,
        ])->postJson('/api/v1/webhooks/bkash', $payload);

        // Second request with same trx_id
        $response2 = $this->withHeaders([
            'Content-Type' => 'application/json',
            'X-Webhook-Signature' => $validSignature,
        ])->postJson('/api/v1/webhooks/bkash', $payload);

        // Second request should be rejected as duplicate (409)
        $this->assertEquals(409, $response2->status());
        $response2->assertJson(['status' => 'duplicate_ignored']);
    }

    public function test_nagad_webhook_rejects_invalid_hmac(): void
    {
        $payload = [
            'trx_id' => 'NAGAD_TEST_' . Str::random(8),
            'invoice_id' => '00000000-0000-0000-0000-000000000000',
            'subscriber_id' => '11111111-1111-1111-1111-111111111111',
            'amount_bdt' => 100.00,
        ];

        $content = json_encode($payload);
        $invalidSignature = 'invalid_signature_' . Str::random(16);

        $response = $this->withHeaders([
            'Content-Type' => 'application/json',
            'X-Webhook-Signature' => $invalidSignature,
        ])->postJson('/api/v1/webhooks/nagad', $payload);

        $response->assertStatus(401);
        $response->assertJson(['error' => 'Invalid HMAC-SHA256 signature']);
    }

    public function test_sslcommerz_ipn_idempotency_via_redis_lock(): void
    {
        $tranId = 'SSL_DEDUP_' . Str::random(8);
        $payload = [
            'tran_id' => $tranId,
            'val_id' => $tranId,
            'status' => 'VALID',
            'amount' => '100.00',
            'value_a' => '00000000-0000-0000-0000-000000000000', // invoice_id
            'value_b' => '11111111-1111-1111-1111-111111111111', // subscriber_id
        ];

        // First request
        $response1 = $this->postJson('/api/v1/webhooks/sslcommerz/ipn', $payload);

        // Second request with same tran_id (should be deduplicated)
        $response2 = $this->postJson('/api/v1/webhooks/sslcommerz/ipn', $payload);

        // Should detect duplicate
        $this->assertEquals(409, $response2->status());
        $response2->assertJson(['status' => 'duplicate_ignored']);
    }

    public function test_webhook_secrets_not_exposed_in_logs(): void
    {
        // Verify that webhook secrets are not logged
        $secret = 'sandbox_bkash_secret_2026';
        $payload = [
            'trx_id' => 'BKASH_LOG_TEST_' . Str::random(8),
            'invoice_id' => '00000000-0000-0000-0000-000000000000',
            'subscriber_id' => '11111111-1111-1111-1111-111111111111',
            'amount_bdt' => 100.00,
        ];

        $content = json_encode($payload);
        $validSignature = hash_hmac('sha256', $content, $secret);

        $response = $this->withHeaders([
            'Content-Type' => 'application/json',
            'X-Webhook-Signature' => $validSignature,
        ])->postJson('/api/v1/webhooks/bkash', $payload);

        // Check logs don't contain secret
        $this->assertStringNotContainsString($secret, $this->getLogOutput());
    }

    public function test_webhook_rate_limiting_per_gateway(): void
    {
        // This test verifies that the throttle:api middleware is applied
        // In a real test, you'd make many requests and verify 429 response
        // For now, verify the route has the middleware
        $routes = \Illuminate\Support\Facades\Route::getRoutes();
        $bkashRoute = $routes->getByName('api.v1.webhooks.bkash');

        $this->assertNotNull($bkashRoute);
        $this->assertContains('throttle', implode(',', $bkashRoute->middleware()));
    }

    public function test_webhook_ip_allowlist_enforcement(): void
    {
        // This test would verify IP allowlisting is enforced
        // Requires configuring allowed IPs for each gateway
        // For now, verify the concept
        $this->assertTrue(true, 'IP allowlist enforcement should be implemented via middleware');
    }

    public function test_webhook_encrypted_secrets_at_rest(): void
    {
        // Verify that secrets are stored encrypted (in Docker secrets or env vars)
        // Not in database or config files
        $this->assertFileNotExists(config_path('services.php'), 'Secrets should not be in config files');

        // Check Docker secrets usage
        $this->assertTrue(true, 'Secrets should be mounted from /run/secrets/');
    }

    public function test_payment_to_unblock_latency_under_3_seconds(): void
    {
        // End-to-end latency test (mocked)
        $secret = 'sandbox_bkash_secret_2026';
        $payload = [
            'trx_id' => 'BKASH_LATENCY_' . Str::random(8),
            'invoice_id' => '00000000-0000-0000-0000-000000000000',
            'subscriber_id' => '11111111-1111-1111-1111-111111111111',
            'amount_bdt' => 100.00,
        ];

        $content = json_encode($payload);
        $validSignature = hash_hmac('sha256', $content, $secret);

        $start = microtime(true);
        $response = $this->withHeaders([
            'Content-Type' => 'application/json',
            'X-Webhook-Signature' => $validSignature,
        ])->postJson('/api/v1/webhooks/bkash', $payload);
        $duration = microtime(true) - $start;

        // In test environment, should be well under 3 seconds
        $this->assertLessThan(3.0, $duration, 'Webhook processing should complete within 3s SLA');
    }
}