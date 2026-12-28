<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Jobs\RestoreSubscriberOnPaymentJob;
use App\Models\LedgerAccount;
use App\Models\PaymentGatewayConfig;
use App\Services\Payments\WebhookIdempotencyService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Phase 1 Task 3: SSLCommerz & aamarPay callback handlers with tenant-scoped
 * PaymentGatewayConfig verification, authoritative DB-backed idempotency,
 * and atomic invoice settlement.
 */
class SslCommerzAndAamarPayCallbackTest extends TestCase
{
    /** @var list<int> */
    private array $createdTenantIds = [];

    /** @var list<string> */
    private array $createdSubscriberIds = [];

    /** @var list<string> */
    private array $createdInvoiceIds = [];

    /** @var list<string> */
    private array $createdRedisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        Redis::flushdb();
        Queue::fake([RestoreSubscriberOnPaymentJob::class]);
    }

    protected function tearDown(): void
    {
        foreach ($this->createdRedisKeys as $key) {
            try {
                Redis::del($key);
            } catch (\Throwable) {
                // ignore
            }
        }

        if ($this->createdTenantIds !== [] || $this->createdSubscriberIds !== []) {
            DB::transaction(function (): void {
                DB::statement("SET LOCAL citus.multi_shard_modify_mode = 'sequential'");
                PostgresTenantGuc::setSuperAdmin(true);

                if ($this->createdSubscriberIds !== []) {
                    DB::table('payment_webhooks')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
                    DB::table('payment_webhook_logs')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
                    DB::table('payments')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
                    DB::table('invoices')->whereIn('invoice_id', $this->createdInvoiceIds)->delete();
                    DB::table('subscribers')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
                }

                if ($this->createdTenantIds !== []) {
                    DB::table('payment_gateway_configs')->whereIn('tenant_id', $this->createdTenantIds)->delete();
                }
            });
            PostgresTenantGuc::clear();
        }

        parent::tearDown();
    }

    /**
     * @return array{tenant_id: int, subscriber_id: string, invoice_id: string, secret: string}
     */
    private function seedTenant(string $provider, bool $withActiveConfig = true): array
    {
        $tenantId = random_int(970000, 995000);
        $subscriberId = (string) Str::uuid();
        $invoiceId = (string) Str::uuid();
        $secret = "tenant_{$provider}_secret_".bin2hex(random_bytes(12));

        $this->createdTenantIds[] = $tenantId;
        $this->createdSubscriberIds[] = $subscriberId;
        $this->createdInvoiceIds[] = $invoiceId;

        DB::table('tenants')->insert([
            'id' => $tenantId,
            'name' => "P1T3 {$provider} Tenant {$tenantId}",
            'slug' => "p1t3-{$provider}-{$tenantId}-".Str::lower(Str::random(4)),
            'type' => 'reseller',
            'status' => 'active',
            'bandwidth_quota_mbps' => 1000,
            'timezone' => 'Asia/Dhaka',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($withActiveConfig) {
            DB::transaction(function () use ($tenantId, $provider, $secret): void {
                PostgresTenantGuc::set($tenantId);

                PaymentGatewayConfig::withoutGlobalScopes()->create([
                    'tenant_id' => $tenantId,
                    'provider' => $provider,
                    'is_active' => true,
                    'is_sandbox' => true,
                    'credentials' => ['store_id' => "store_{$tenantId}"],
                    'webhook_secret_encrypted' => $secret,
                ]);

                foreach ([
                    ['code' => LedgerAccount::CODE_CASH_MFS_CLEARING, 'name' => 'Cash & MFS Clearing', 'type' => 'asset', 'normal_balance' => 'debit'],
                    ['code' => LedgerAccount::CODE_ACCOUNTS_RECEIVABLE, 'name' => 'Accounts Receivable', 'type' => 'asset', 'normal_balance' => 'debit'],
                    ['code' => LedgerAccount::CODE_NBR_VAT_OUTPUT_TAX, 'name' => 'NBR VAT Output Tax Payable (5%)', 'type' => 'liability', 'normal_balance' => 'credit'],
                    ['code' => LedgerAccount::CODE_BROADBAND_REVENUE, 'name' => 'Broadband Internet Service Revenue', 'type' => 'revenue', 'normal_balance' => 'credit'],
                ] as $account) {
                    LedgerAccount::updateOrInsert(
                        ['tenant_id' => $tenantId, 'code' => $account['code']],
                        array_merge($account, ['tenant_id' => $tenantId, 'is_active' => true])
                    );
                }
            });
        }

        PostgresTenantGuc::set($tenantId);

        DB::table('subscribers')->insert([
            'subscriber_id' => $subscriberId,
            'tenant_id' => $tenantId,
            'username' => "p1t3_{$provider}_".substr(str_replace('-', '', $subscriberId), 0, 10),
            'status' => 'expired',
            'dunning_state' => 'expired',
            'expires_at' => now()->subDays(2),
            'created_at' => now()->subMonth(),
        ]);

        DB::table('invoices')->insert([
            'invoice_id' => $invoiceId,
            'subscriber_id' => $subscriberId,
            'tenant_id' => $tenantId,
            'subtotal_bdt' => '1000.00',
            'vat_rate_percent' => '5.00',
            'vat_amount_bdt' => '50.00',
            'total_bdt' => '1050.00',
            'amount_bdt' => '1050.00',
            'status' => 'unpaid',
            'due_date' => now()->subDays(2),
            'created_at' => now()->subDays(5),
        ]);

        return [
            'tenant_id' => $tenantId,
            'subscriber_id' => $subscriberId,
            'invoice_id' => $invoiceId,
            'secret' => $secret,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sign(array $payload, string $secret): string
    {
        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), $secret);
    }

    /**
     * @return array<string, string>
     */
    private function headers(?string $idempotencyKey = null): array
    {
        $headers = [
            'X-Webhook-Timestamp' => (string) time(),
            'X-Webhook-Nonce' => 'nonce_p1t3_'.bin2hex(random_bytes(10)),
        ];

        if ($idempotencyKey !== null) {
            $headers['X-Idempotency-Key'] = $idempotencyKey;
            $this->createdRedisKeys[] = "mfs:idempotency:{$idempotencyKey}";
        }

        return $headers;
    }

    /**
     * @param  array<string, mixed>  $base
     */
    private function postSslCommerz(array $base, string $secret, ?string $idempotencyKey = null): TestResponse
    {
        $payload = $base;
        $payload['verify_sign'] = $this->sign($base, $secret);

        return $this->postJson('/api/v1/webhooks/sslcommerz/ipn', $payload, $this->headers($idempotencyKey));
    }

    /**
     * @param  array<string, mixed>  $base
     */
    private function postAamarPay(array $base, string $secret, ?string $idempotencyKey = null): TestResponse
    {
        $payload = $base;
        $payload['signature_key'] = $this->sign($base, $secret);

        return $this->postJson('/api/v1/webhooks/aamarpay/ipn', $payload, $this->headers($idempotencyKey));
    }

    public function test_sslcommerz_valid_settlement_with_tenant_secret_and_atomic_update(): void
    {
        $seed = $this->seedTenant('sslcommerz');
        $tranId = 'SSL_P1T3_'.Str::random(10);
        $this->createdRedisKeys[] = "webhook:{$seed['tenant_id']}:sslcommerz:{$tranId}";

        $base = [
            'tran_id' => $tranId,
            'val_id' => 'VAL_'.$tranId,
            'status' => 'VALID',
            'amount' => '1050.00',
            'currency' => 'BDT',
            'value_a' => $seed['invoice_id'],
            'value_b' => $seed['subscriber_id'],
        ];

        $this->postSslCommerz($base, $seed['secret'])
            ->assertStatus(200)
            ->assertJson(['status' => 'success', 'tran_id' => $tranId]);

        $this->assertSame('paid', DB::table('invoices')->where('invoice_id', $seed['invoice_id'])->value('status'));
        $this->assertSame('active', DB::table('subscribers')->where('subscriber_id', $seed['subscriber_id'])->value('status'));

        $payments = DB::table('payments')
            ->where('tenant_id', $seed['tenant_id'])
            ->where('gateway', 'sslcommerz')
            ->where('trx_id', $tranId)
            ->get();
        $this->assertCount(1, $payments);
        $this->assertSame('1050.00', number_format((float) $payments[0]->amount_bdt, 2, '.', ''));

        Queue::assertPushedOn('critical', RestoreSubscriberOnPaymentJob::class);
    }

    public function test_sslcommerz_rejects_invalid_and_cross_tenant_signatures_and_mismatched_binding(): void
    {
        $tenantA = $this->seedTenant('sslcommerz');
        $tenantB = $this->seedTenant('sslcommerz');
        $tranId = 'SSL_BAD_'.Str::random(10);

        $base = [
            'tran_id' => $tranId,
            'val_id' => 'VAL_'.$tranId,
            'status' => 'VALID',
            'amount' => '1050.00',
            'currency' => 'BDT',
            'value_a' => $tenantA['invoice_id'],
            'value_b' => $tenantA['subscriber_id'],
        ];

        // Cross-tenant secret must fail closed
        $this->postSslCommerz($base, $tenantB['secret'])->assertStatus(403);

        // Mismatched invoice/subscriber binding across tenants must fail closed
        $mismatched = $base;
        $mismatched['value_b'] = $tenantB['subscriber_id'];
        $this->postSslCommerz($mismatched, $tenantA['secret'])->assertStatus(403);

        $this->assertSame(0, DB::table('payments')->where('trx_id', $tranId)->count());
    }

    public function test_sslcommerz_duplicate_replay_and_retry_after_db_failure(): void
    {
        $seed = $this->seedTenant('sslcommerz');
        $tranId = 'SSL_RETRY_'.Str::random(10);
        $idemKey = 'idem_ssl_'.bin2hex(random_bytes(6));
        $this->createdRedisKeys[] = "webhook:{$seed['tenant_id']}:sslcommerz:{$tranId}";

        $base = [
            'tran_id' => $tranId,
            'val_id' => 'VAL_'.$tranId,
            'status' => 'VALID',
            'amount' => '1050.00',
            'currency' => 'BDT',
            'value_a' => $seed['invoice_id'],
            'value_b' => $seed['subscriber_id'],
        ];

        $flag = new \stdClass;
        $flag->fail = true;
        $this->app->instance(WebhookIdempotencyService::class, new class($flag) extends WebhookIdempotencyService
        {
            public function __construct(private readonly \stdClass $flag) {}

            public function recordSuccess(
                string $gateway,
                string $idempotencyKey,
                array $payload,
                ?string $subscriberId = null,
                int $tenantId = 1
            ): void {
                if ($this->flag->fail === true) {
                    $this->flag->fail = false;

                    throw new \RuntimeException('Simulated SSLCommerz DB failure');
                }

                parent::recordSuccess($gateway, $idempotencyKey, $payload, $subscriberId, $tenantId);
            }
        });

        // Initial failure rolls back transaction and releases Redis idempotency key
        $this->postSslCommerz($base, $seed['secret'], $idemKey)
            ->assertStatus(500)
            ->assertJson(['status' => 'failed']);

        $this->assertSame(0, DB::table('payments')->where('trx_id', $tranId)->count());
        $this->assertSame(
            WebhookIdempotencyService::STATE_FAILED,
            DB::table('payment_webhooks')
                ->where('tenant_id', $seed['tenant_id'])
                ->where('gateway', 'sslcommerz')
                ->where('trx_id', $tranId)
                ->value('state')
        );

        // Retry with same idempotency key succeeds once
        $this->postSslCommerz($base, $seed['secret'], $idemKey)
            ->assertStatus(200)
            ->assertJson(['status' => 'success']);

        // Subsequent duplicate IPN replay (fresh nonce) returns 409
        $this->postSslCommerz($base, $seed['secret'])
            ->assertStatus(409)
            ->assertJson(['status' => 'duplicate_ignored']);

        $this->assertSame(
            1,
            DB::table('payments')
                ->where('tenant_id', $seed['tenant_id'])
                ->where('gateway', 'sslcommerz')
                ->where('trx_id', $tranId)
                ->count()
        );
    }

    public function test_aamarpay_valid_settlement_with_tenant_secret_and_atomic_update(): void
    {
        $seed = $this->seedTenant('aamarpay');
        $merTxnid = 'AP_P1T3_'.Str::random(10);
        $this->createdRedisKeys[] = "webhook:{$seed['tenant_id']}:aamarpay:{$merTxnid}";

        $base = [
            'mer_txnid' => $merTxnid,
            'pg_txnid' => 'PG_'.$merTxnid,
            'pay_status' => 'Successful',
            'amount' => '1050.00',
            'currency' => 'BDT',
            'opt_a' => $seed['invoice_id'],
            'opt_b' => $seed['subscriber_id'],
            'store_id' => "store_{$seed['tenant_id']}",
        ];

        $this->postAamarPay($base, $seed['secret'])
            ->assertStatus(200)
            ->assertJson(['status' => 'success', 'mer_txnid' => $merTxnid]);

        $this->assertSame('paid', DB::table('invoices')->where('invoice_id', $seed['invoice_id'])->value('status'));
        $this->assertSame('active', DB::table('subscribers')->where('subscriber_id', $seed['subscriber_id'])->value('status'));

        $payments = DB::table('payments')
            ->where('tenant_id', $seed['tenant_id'])
            ->where('gateway', 'aamarpay')
            ->where('trx_id', $merTxnid)
            ->get();
        $this->assertCount(1, $payments);
        $this->assertSame('1050.00', number_format((float) $payments[0]->amount_bdt, 2, '.', ''));

        Queue::assertPushedOn('critical', RestoreSubscriberOnPaymentJob::class);
    }

    public function test_aamarpay_rejects_missing_config_invalid_signature_and_mismatched_tenant(): void
    {
        $tenantA = $this->seedTenant('aamarpay');
        $tenantB = $this->seedTenant('aamarpay');
        $unconfigured = $this->seedTenant('aamarpay', withActiveConfig: false);
        $merTxnid = 'AP_BAD_'.Str::random(10);

        $base = [
            'mer_txnid' => $merTxnid,
            'pg_txnid' => 'PG_'.$merTxnid,
            'pay_status' => 'Successful',
            'amount' => '1050.00',
            'currency' => 'BDT',
            'opt_a' => $tenantA['invoice_id'],
            'opt_b' => $tenantA['subscriber_id'],
        ];

        // Missing signature rejected (401)
        $this->postJson('/api/v1/webhooks/aamarpay/ipn', $base, $this->headers())->assertStatus(401);

        // Cross-tenant secret rejected (403)
        $this->postAamarPay($base, $tenantB['secret'])->assertStatus(403);

        // Mismatched invoice/subscriber binding rejected (403)
        $mismatched = $base;
        $mismatched['opt_b'] = $tenantB['subscriber_id'];
        $this->postAamarPay($mismatched, $tenantA['secret'])->assertStatus(403);

        // Unconfigured tenant fails closed (403 — no hardcoded fallback)
        $unconfBase = $base;
        $unconfBase['opt_a'] = $unconfigured['invoice_id'];
        $unconfBase['opt_b'] = $unconfigured['subscriber_id'];
        $this->postAamarPay($unconfBase, 'any_secret_value')->assertStatus(403);

        $this->assertSame(0, DB::table('payments')->where('trx_id', $merTxnid)->count());
    }

    public function test_aamarpay_duplicate_replay_and_retry_after_db_failure(): void
    {
        $seed = $this->seedTenant('aamarpay');
        $merTxnid = 'AP_RETRY_'.Str::random(10);
        $idemKey = 'idem_ap_'.bin2hex(random_bytes(6));
        $this->createdRedisKeys[] = "webhook:{$seed['tenant_id']}:aamarpay:{$merTxnid}";

        $base = [
            'mer_txnid' => $merTxnid,
            'pg_txnid' => 'PG_'.$merTxnid,
            'pay_status' => 'Successful',
            'amount' => '1050.00',
            'currency' => 'BDT',
            'opt_a' => $seed['invoice_id'],
            'opt_b' => $seed['subscriber_id'],
        ];

        $flag = new \stdClass;
        $flag->fail = true;
        $this->app->instance(WebhookIdempotencyService::class, new class($flag) extends WebhookIdempotencyService
        {
            public function __construct(private readonly \stdClass $flag) {}

            public function recordSuccess(
                string $gateway,
                string $idempotencyKey,
                array $payload,
                ?string $subscriberId = null,
                int $tenantId = 1
            ): void {
                if ($this->flag->fail === true) {
                    $this->flag->fail = false;

                    throw new \RuntimeException('Simulated aamarPay DB failure');
                }

                parent::recordSuccess($gateway, $idempotencyKey, $payload, $subscriberId, $tenantId);
            }
        });

        // Initial failure rolls back transaction and releases Redis idempotency key
        $this->postAamarPay($base, $seed['secret'], $idemKey)
            ->assertStatus(500)
            ->assertJson(['status' => 'failed']);

        $this->assertSame(0, DB::table('payments')->where('trx_id', $merTxnid)->count());

        // Retry with same idempotency key succeeds once
        $this->postAamarPay($base, $seed['secret'], $idemKey)
            ->assertStatus(200)
            ->assertJson(['status' => 'success']);

        // Subsequent duplicate IPN replay (fresh nonce) returns 409
        $this->postAamarPay($base, $seed['secret'])
            ->assertStatus(409)
            ->assertJson(['status' => 'duplicate_ignored']);

        $this->assertSame(
            1,
            DB::table('payments')
                ->where('tenant_id', $seed['tenant_id'])
                ->where('gateway', 'aamarpay')
                ->where('trx_id', $merTxnid)
                ->count()
        );
    }
}
