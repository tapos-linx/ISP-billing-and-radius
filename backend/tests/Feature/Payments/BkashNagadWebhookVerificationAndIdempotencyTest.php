<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\BillingAuditLog;
use App\Models\LedgerAccount;
use App\Models\PaymentGatewayConfig;
use App\Services\Audit\BillingAuditService;
use App\Services\Payments\WebhookIdempotencyService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase 1 Task 2 (P0-1): Tenant-scoped HMAC signature verification and
 * authoritative DB-backed idempotency for bKash and Nagad webhooks.
 */
class BkashNagadWebhookVerificationAndIdempotencyTest extends TestCase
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
                    DB::table('btrc_audit_logs')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
                    DB::table('failed_coa_jobs')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
                    DB::table('radcheck')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
                    DB::table('radreply')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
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
     * @return array<string, array{0: string}>
     */
    public static function gatewayProvider(): array
    {
        return [
            'bkash' => ['bkash'],
            'nagad' => ['nagad'],
        ];
    }

    /**
     * @return array{tenant_id: int, subscriber_id: string, invoice_id: string, secret: string}
     */
    private function seedTenantWithGatewayConfig(string $gateway): array
    {
        $tenantId = random_int(930000, 969999);
        $subscriberId = (string) Str::uuid();
        $invoiceId = (string) Str::uuid();
        $username = 'p1t2_'.$gateway.'_'.substr(str_replace('-', '', $subscriberId), 0, 10);
        $secret = 'tenant_secret_'.$gateway.'_'.bin2hex(random_bytes(12));

        $this->createdTenantIds[] = $tenantId;
        $this->createdSubscriberIds[] = $subscriberId;
        $this->createdInvoiceIds[] = $invoiceId;

        DB::table('tenants')->insert([
            'id' => $tenantId,
            'name' => "P1T2 {$gateway} Tenant {$tenantId}",
            'slug' => "p1t2-{$gateway}-{$tenantId}-".Str::lower(Str::random(4)),
            'type' => 'reseller',
            'status' => 'active',
            'bandwidth_quota_mbps' => 1000,
            'timezone' => 'Asia/Dhaka',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::transaction(function () use ($tenantId, $gateway, $secret): void {
            PostgresTenantGuc::set($tenantId);

            PaymentGatewayConfig::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'provider' => $gateway,
                'is_active' => true,
                'is_sandbox' => true,
                'credentials' => ['app_key' => 'test_app_key'],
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

        DB::table('subscribers')->insert([
            'subscriber_id' => $subscriberId,
            'tenant_id' => $tenantId,
            'username' => $username,
            'status' => 'expired',
            'bandwidth_profile' => '20M/20M',
            'expires_at' => now()->subDays(2),
            'created_at' => now()->subMonth(),
        ]);

        DB::table('radcheck')->insert([
            'subscriber_id' => $subscriberId,
            'username' => $username,
            'attribute' => 'SSHA-Password',
            'op' => ':=',
            'value' => '{SSHA}'.base64_encode(sha1('P1t2Pass@2026', true)),
            'tenant_id' => $tenantId,
        ]);

        DB::table('radreply')->insert([
            [
                'subscriber_id' => $subscriberId,
                'username' => $username,
                'attribute' => 'Mikrotik-Rate-Limit',
                'op' => ':=',
                'value' => '128k/128k',
                'tenant_id' => $tenantId,
            ],
            [
                'subscriber_id' => $subscriberId,
                'username' => $username,
                'attribute' => 'Framed-Pool',
                'op' => ':=',
                'value' => 'walled_garden_pool',
                'tenant_id' => $tenantId,
            ],
        ]);

        $bin = 'BIN-P1T2-'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);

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
            'isp_bin_number' => $bin,
            'mushak_6_3_number' => 'MUSHAK-P1T2-'.substr($bin, -8),
            'customer_bin_nid' => 'NID-19901234567890',
            'due_date' => now()->subDays(2),
            'paid_at' => null,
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
    private function postSigned(
        string $gateway,
        array $payload,
        string $secret,
        ?string $idempotencyKey = null,
        ?string $nonce = null
    ): TestResponse {
        $rawJson = json_encode($payload, JSON_THROW_ON_ERROR);
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) time(),
            'HTTP_X_WEBHOOK_NONCE' => $nonce ?? ('nonce_p1t2_'.bin2hex(random_bytes(10))),
            'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $rawJson, $secret),
        ];

        if ($idempotencyKey !== null) {
            $server['HTTP_X_IDEMPOTENCY_KEY'] = $idempotencyKey;
            $this->createdRedisKeys[] = "mfs:idempotency:{$idempotencyKey}";
        }

        return $this->call('POST', "/api/v1/webhooks/{$gateway}", [], [], [], $server, $rawJson);
    }

    #[DataProvider('gatewayProvider')]
    public function test_rejects_invalid_and_cross_tenant_signature(string $gateway): void
    {
        $tenantA = $this->seedTenantWithGatewayConfig($gateway);
        $tenantB = $this->seedTenantWithGatewayConfig($gateway);

        $trxId = 'TRX_BADSIG_'.strtoupper($gateway).'_'.bin2hex(random_bytes(5));
        $payload = [
            'trx_id' => $trxId,
            'subscriber_id' => $tenantA['subscriber_id'],
            'invoice_id' => $tenantA['invoice_id'],
            'amount_bdt' => '1050.00',
        ];

        // 1. Forged secret rejected
        $this->postSigned($gateway, $payload, 'forged_secret_value')
            ->assertStatus(401)
            ->assertJson(['error' => 'Invalid HMAC-SHA256 signature']);

        // 2. Tenant B's valid secret MUST NOT authenticate Tenant A's callback
        $this->postSigned($gateway, $payload, $tenantB['secret'])
            ->assertStatus(401)
            ->assertJson(['error' => 'Invalid HMAC-SHA256 signature']);

        // 3. Global sandbox secret MUST NOT bypass tenant-scoped PaymentGatewayConfig
        $this->postSigned($gateway, $payload, "sandbox_{$gateway}_secret_2026")
            ->assertStatus(401)
            ->assertJson(['error' => 'Invalid HMAC-SHA256 signature']);

        $this->assertSame(0, DB::table('payments')->where('trx_id', $trxId)->count());
    }

    #[DataProvider('gatewayProvider')]
    public function test_valid_callback_settles_with_tenant_secret_and_balanced_ledger(string $gateway): void
    {
        $seed = $this->seedTenantWithGatewayConfig($gateway);
        $trxId = 'TRX_OK_'.strtoupper($gateway).'_'.bin2hex(random_bytes(5));
        $this->createdRedisKeys[] = "webhook:{$seed['tenant_id']}:{$gateway}:{$trxId}";

        $payload = [
            'trx_id' => $trxId,
            'subscriber_id' => $seed['subscriber_id'],
            'invoice_id' => $seed['invoice_id'],
            'amount_bdt' => '1050.00',
        ];

        $this->postSigned($gateway, $payload, $seed['secret'])
            ->assertStatus(202)
            ->assertJson(['status' => 'accepted', 'trx_id' => $trxId]);

        $this->assertSame(
            'paid',
            DB::table('invoices')->where('invoice_id', $seed['invoice_id'])->value('status')
        );

        $payments = DB::table('payments')
            ->where('tenant_id', $seed['tenant_id'])
            ->where('gateway', $gateway)
            ->where('trx_id', $trxId)
            ->get();
        $this->assertCount(1, $payments);
        $this->assertSame('1050.00', number_format((float) $payments[0]->amount_bdt, 2, '.', ''));

        $entries = DB::table('ledger_entries')
            ->where('payment_id', (string) $payments[0]->payment_id)
            ->get();
        $this->assertCount(2, $entries);
        $this->assertSame('1050.00', number_format((float) $entries->sum('debit_bdt'), 2, '.', ''));
        $this->assertSame('1050.00', number_format((float) $entries->sum('credit_bdt'), 2, '.', ''));
    }

    #[DataProvider('gatewayProvider')]
    public function test_retry_after_simulated_db_failure_with_same_idempotency_key_posts_once(string $gateway): void
    {
        $seed = $this->seedTenantWithGatewayConfig($gateway);
        $trxId = 'TRX_RETRY_'.strtoupper($gateway).'_'.bin2hex(random_bytes(5));
        $idemKey = 'idem_retry_'.strtoupper($gateway).'_'.bin2hex(random_bytes(6));
        $this->createdRedisKeys[] = "webhook:{$seed['tenant_id']}:{$gateway}:{$trxId}";

        $payload = [
            'trx_id' => $trxId,
            'subscriber_id' => $seed['subscriber_id'],
            'invoice_id' => $seed['invoice_id'],
            'amount_bdt' => '1050.00',
        ];

        $flag = new \stdClass;
        $flag->fail = true;

        $failingAudit = new class($flag) extends BillingAuditService
        {
            public function __construct(private readonly \stdClass $flag) {}

            public function logEvent(
                string $eventType,
                string $entityType,
                string $entityId,
                string $actorType = 'system',
                ?string $actorId = null,
                ?array $prevState = null,
                ?array $newState = null,
                ?string $ipAddress = null
            ): BillingAuditLog {
                if ($this->flag->fail === true) {
                    $this->flag->fail = false;

                    throw new \RuntimeException('Simulated DB failure inside settlement transaction');
                }

                return parent::logEvent(
                    $eventType,
                    $entityType,
                    $entityId,
                    $actorType,
                    $actorId,
                    $prevState,
                    $newState,
                    $ipAddress
                );
            }
        };

        $this->app->instance(BillingAuditService::class, $failingAudit);

        // First attempt rolls back DB transaction and frees Redis idempotency key on 500
        $this->postSigned($gateway, $payload, $seed['secret'], $idemKey)
            ->assertStatus(500)
            ->assertJson(['status' => 'failed']);

        $webhookRow = DB::table('payment_webhooks')
            ->where('tenant_id', $seed['tenant_id'])
            ->where('gateway', $gateway)
            ->where('trx_id', $trxId)
            ->first();
        $this->assertNotNull($webhookRow);
        $this->assertSame(WebhookIdempotencyService::STATE_FAILED, $webhookRow->state);
        $this->assertSame(0, DB::table('payments')->where('trx_id', $trxId)->count());

        // Legitimate retry with the SAME X-Idempotency-Key (fresh nonce) MUST succeed once
        $this->postSigned($gateway, $payload, $seed['secret'], $idemKey)
            ->assertStatus(202)
            ->assertJson(['status' => 'accepted']);

        $payments = DB::table('payments')
            ->where('tenant_id', $seed['tenant_id'])
            ->where('gateway', $gateway)
            ->where('trx_id', $trxId)
            ->get();
        $this->assertCount(1, $payments);

        $entries = DB::table('ledger_entries')
            ->where('payment_id', (string) $payments[0]->payment_id)
            ->get();
        $this->assertCount(2, $entries);
        $this->assertSame('1050.00', number_format((float) $entries->sum('debit_bdt'), 2, '.', ''));
        $this->assertSame('1050.00', number_format((float) $entries->sum('credit_bdt'), 2, '.', ''));
    }

    #[DataProvider('gatewayProvider')]
    public function test_duplicate_ipn_replay_posts_exactly_one_payment_and_one_balanced_ledger(string $gateway): void
    {
        $seed = $this->seedTenantWithGatewayConfig($gateway);
        $trxId = 'TRX_DUP_'.strtoupper($gateway).'_'.bin2hex(random_bytes(5));
        $this->createdRedisKeys[] = "webhook:{$seed['tenant_id']}:{$gateway}:{$trxId}";

        $payload = [
            'trx_id' => $trxId,
            'subscriber_id' => $seed['subscriber_id'],
            'invoice_id' => $seed['invoice_id'],
            'amount_bdt' => '1050.00',
        ];

        $this->postSigned($gateway, $payload, $seed['secret'])
            ->assertStatus(202)
            ->assertJson(['status' => 'accepted']);

        for ($i = 0; $i < 5; $i++) {
            $this->postSigned($gateway, $payload, $seed['secret'])
                ->assertStatus(409)
                ->assertJson(['status' => 'duplicate_ignored']);
        }

        $payments = DB::table('payments')
            ->where('tenant_id', $seed['tenant_id'])
            ->where('gateway', $gateway)
            ->where('trx_id', $trxId)
            ->get();
        $this->assertCount(1, $payments);

        $entries = DB::table('ledger_entries')
            ->where('payment_id', (string) $payments[0]->payment_id)
            ->get();
        $this->assertCount(2, $entries);
        $this->assertSame('1050.00', number_format((float) $entries->sum('debit_bdt'), 2, '.', ''));
        $this->assertSame('1050.00', number_format((float) $entries->sum('credit_bdt'), 2, '.', ''));
    }
}
