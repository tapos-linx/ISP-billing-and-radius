<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BillingAuditLog;
use App\Models\LedgerAccount;
use App\Models\PaymentGatewayConfig;
use App\Services\Audit\BillingAuditService;
use App\Services\Payments\WebhookIdempotencyService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * P0-1: Database-backed MFS payment webhook idempotency hardening.
 *
 * Covers:
 *  - Retry after a simulated DB failure posts exactly one payment/ledger entry.
 *  - 100 duplicate callbacks produce exactly one payment and one balanced ledger posting.
 *  - Same (gateway, trx_id) across two tenants does not collide or leak.
 *  - Redis outage falls back to DB-backed idempotency with no duplicate posting.
 */
class MfsWebhookIdempotencyHardeningTest extends TestCase
{
    /**
     * Pre-auth webhook tests reset TenantContext and invoke SECURITY DEFINER
     * resolver functions owned by isp_admin. On multi-node Citus 12.1, fixture
     * writes must be committed before the SECURITY DEFINER read to avoid
     * SQLSTATE[25001] (placement modified by a different user in same tx).
     */
    protected function connectionsToTransact(): array
    {
        return [];
    }

    /** @var list<string> */
    private array $createdSubscriberIds = [];

    /** @var list<string> */
    private array $createdInvoiceIds = [];

    /** @var list<string> */
    private array $createdTrxKeys = [];

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('tenants')->insertOrIgnore([
            [
                'id' => 1,
                'name' => 'Primary Carrier Headquarters',
                'slug' => 'primary-carrier-hq',
                'type' => 'reseller',
                'status' => 'active',
                'bandwidth_quota_mbps' => 1000,
                'timezone' => 'Asia/Dhaka',
            ],
            [
                'id' => 2,
                'name' => 'P0-1 Tenant Two',
                'slug' => 'p0-1-tenant-two',
                'type' => 'reseller',
                'status' => 'active',
                'bandwidth_quota_mbps' => 1000,
                'timezone' => 'Asia/Dhaka',
            ],
        ]);

        $this->secret = 'p01_tenant_bkash_secret_'.bin2hex(random_bytes(8));

        foreach ([1, 2] as $tenantId) {
            DB::transaction(function () use ($tenantId): void {
                PostgresTenantGuc::set($tenantId);
                PaymentGatewayConfig::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenantId, 'provider' => 'bkash'],
                    [
                        'is_active' => true,
                        'is_sandbox' => true,
                        'credentials' => ['store_id' => "p01_bkash_{$tenantId}"],
                        'webhook_secret_encrypted' => $this->secret,
                    ],
                );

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
    }

    protected function tearDown(): void
    {
        foreach ($this->createdTrxKeys as $key) {
            try {
                Redis::del($key);
            } catch (\Throwable) {
                // Redis may be intentionally mocked to throw in outage tests.
            }
        }

        DB::transaction(function (): void {
            DB::statement("SET LOCAL citus.multi_shard_modify_mode = 'sequential'");
            PostgresTenantGuc::setSuperAdmin(true);

            DB::table('payment_webhooks')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            DB::table('btrc_audit_logs')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            DB::table('failed_coa_jobs')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            DB::table('radcheck')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            DB::table('radreply')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            DB::table('payments')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            DB::table('invoices')->whereIn('invoice_id', $this->createdInvoiceIds)->delete();
            DB::table('subscribers')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
        });
        PostgresTenantGuc::clear();

        foreach ($this->createdSubscriberIds as $subscriberId) {
            try {
                Redis::del("radius:auth:1:{$subscriberId}");
            } catch (\Throwable) {
                // Ignore Redis outage simulation during cleanup.
            }
        }

        parent::tearDown();
    }

    private function seedTenantBillingData(int $tenantId): array
    {
        $subscriberId = (string) Str::uuid();
        $invoiceId = (string) Str::uuid();
        $username = 'p01_sub_'.substr(str_replace('-', '', $subscriberId), 0, 12);

        $this->createdSubscriberIds[] = $subscriberId;
        $this->createdInvoiceIds[] = $invoiceId;

        DB::transaction(function () use ($tenantId, $subscriberId, $invoiceId, $username): void {
            PostgresTenantGuc::set($tenantId);

            DB::table('subscribers')->insert([
                'subscriber_id' => $subscriberId,
                'tenant_id' => $tenantId,
                'username' => $username,
                'status' => 'expired',
                'bandwidth_profile' => '20M/20M',
                'expires_at' => now()->subDays(2),
                'created_at' => now()->subMonths(1),
            ]);

            DB::table('radcheck')->insert([
                'subscriber_id' => $subscriberId,
                'username' => $username,
                'attribute' => 'SSHA-Password',
                'op' => ':=',
                'value' => '{SSHA}'.base64_encode(sha1('P01Pass@2026', true)),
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

            $bin = 'BIN-P01-'.substr(str_replace('-', '', (string) Str::uuid()), 0, 16);

            DB::table('invoices')->insert([
                'invoice_id' => $invoiceId,
                'subscriber_id' => $subscriberId,
                'tenant_id' => $tenantId,
                'subtotal_bdt' => 1000.00,
                'vat_rate_percent' => 5.00,
                'vat_amount_bdt' => 50.00,
                'total_bdt' => 1050.00,
                'amount_bdt' => 1050.00,
                'status' => 'unpaid',
                'isp_bin_number' => $bin,
                'mushak_6_3_number' => 'MUSHAK-P01-'.substr($bin, -8),
                'customer_bin_nid' => 'NID-19901234567890',
                'due_date' => now()->subDays(2),
                'paid_at' => null,
                'created_at' => now()->subDays(5),
            ]);
        });

        return [
            'tenant_id' => $tenantId,
            'subscriber_id' => $subscriberId,
            'invoice_id' => $invoiceId,
            'username' => $username,
        ];
    }

    private function signedPost(array $payload, ?string $nonce = null): TestResponse
    {
        app(TenantContext::class)->reset();

        $rawJson = (string) json_encode($payload);
        $nonce = $nonce ?? 'nonce_p01_'.bin2hex(random_bytes(12));

        return $this->call(
            'POST',
            '/api/v1/webhooks/bkash',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_WEBHOOK_TIMESTAMP' => (string) time(),
                'HTTP_X_WEBHOOK_NONCE' => $nonce,
                'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $rawJson, $this->secret),
            ],
            $rawJson
        );
    }

    public function test_retry_after_simulated_db_failure_posts_payment_and_ledger_once(): void
    {
        $seed = $this->seedTenantBillingData(1);
        $trxId = 'TRX_P01_RETRY_'.bin2hex(random_bytes(6));
        $this->createdTrxKeys[] = "webhook:1:bkash:{$trxId}";

        $payload = [
            'trx_id' => $trxId,
            'subscriber_id' => $seed['subscriber_id'],
            'invoice_id' => $seed['invoice_id'],
            'amount_bdt' => 1050.00,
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

                    throw new \RuntimeException('Simulated DB failure');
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

        // First attempt fails inside the financial transaction and rolls back.
        $failed = $this->signedPost($payload);
        $failed->assertStatus(500);
        $this->assertSame('failed', $failed->json('status'));

        DB::transaction(function () use ($trxId, $seed): void {
            PostgresTenantGuc::set(1);
            $webhook = DB::table('payment_webhooks')
                ->where('tenant_id', 1)
                ->where('gateway', 'bkash')
                ->where('trx_id', $trxId)
                ->first();
            $this->assertNotNull($webhook);
            $this->assertSame(WebhookIdempotencyService::STATE_FAILED, $webhook->state);

            $this->assertSame(0, DB::table('payments')->where('trx_id', $trxId)->count());
            $this->assertSame(
                'unpaid',
                DB::table('invoices')->where('invoice_id', $seed['invoice_id'])->value('status')
            );
        });

        // Gateway retries the exact same legitimate callback.
        $retried = $this->signedPost($payload);
        $retried->assertStatus(202);
        $this->assertSame('accepted', $retried->json('status'));

        DB::transaction(function () use ($trxId): void {
            PostgresTenantGuc::set(1);
            $payments = DB::table('payments')
                ->where('tenant_id', 1)
                ->where('trx_id', $trxId)
                ->get();
            $this->assertCount(1, $payments);

            $paymentId = (string) $payments[0]->payment_id;
            $entries = DB::table('ledger_entries')->where('payment_id', $paymentId)->get();
            $this->assertCount(2, $entries);
            $totalDebit = $entries->sum('debit_bdt');
            $totalCredit = $entries->sum('credit_bdt');
            $this->assertEquals(1050.00, (float) $totalDebit);
            $this->assertEquals(1050.00, (float) $totalCredit);

            $webhooks = DB::table('payment_webhooks')
                ->where('tenant_id', 1)
                ->where('gateway', 'bkash')
                ->where('trx_id', $trxId)
                ->get();
            $this->assertCount(1, $webhooks);
            $this->assertSame(WebhookIdempotencyService::STATE_PROCESSED, $webhooks[0]->state);
            $this->assertNotNull($webhooks[0]->processed_at);
        });
    }

    public function test_one_hundred_duplicate_callbacks_post_exactly_once(): void
    {
        $seed = $this->seedTenantBillingData(1);
        $trxId = 'TRX_P01_DUP100_'.bin2hex(random_bytes(6));
        $this->createdTrxKeys[] = "webhook:1:bkash:{$trxId}";

        $payload = [
            'trx_id' => $trxId,
            'subscriber_id' => $seed['subscriber_id'],
            'invoice_id' => $seed['invoice_id'],
            'amount_bdt' => 1050.00,
        ];

        $accepted = 0;
        $duplicates = 0;

        for ($i = 0; $i < 100; $i++) {
            $response = $this->signedPost($payload);
            $status = $response->getStatusCode();

            if ($status === 202) {
                $accepted++;
            } elseif ($status === 409) {
                $duplicates++;
                $this->assertSame('duplicate_ignored', $response->json('status'));
            } else {
                $this->fail("Unexpected status {$status} on duplicate callback #{$i}: ".$response->getContent());
            }
        }

        $this->assertSame(1, $accepted);
        $this->assertSame(99, $duplicates);

        DB::transaction(function () use ($trxId): void {
            PostgresTenantGuc::set(1);
            $payments = DB::table('payments')
                ->where('tenant_id', 1)
                ->where('gateway', 'bkash')
                ->where('trx_id', $trxId)
                ->get();
            $this->assertCount(1, $payments);

            $entries = DB::table('ledger_entries')
                ->where('payment_id', (string) $payments[0]->payment_id)
                ->get();
            $this->assertCount(2, $entries);
            $this->assertEquals(1050.00, (float) $entries->sum('debit_bdt'));
            $this->assertEquals(1050.00, (float) $entries->sum('credit_bdt'));

            $webhooks = DB::table('payment_webhooks')
                ->where('tenant_id', 1)
                ->where('gateway', 'bkash')
                ->where('trx_id', $trxId)
                ->get();
            $this->assertCount(1, $webhooks);
            $this->assertSame(WebhookIdempotencyService::STATE_PROCESSED, $webhooks[0]->state);
        });
    }

    public function test_same_gateway_and_trx_id_are_isolated_per_tenant(): void
    {
        $tenantOne = $this->seedTenantBillingData(1);
        $tenantTwo = $this->seedTenantBillingData(2);

        $trxId = 'TRX_P01_TENANT_'.bin2hex(random_bytes(6));
        $this->createdTrxKeys[] = "webhook:1:bkash:{$trxId}";
        $this->createdTrxKeys[] = "webhook:2:bkash:{$trxId}";

        $payloadOne = [
            'trx_id' => $trxId,
            'subscriber_id' => $tenantOne['subscriber_id'],
            'invoice_id' => $tenantOne['invoice_id'],
            'amount_bdt' => 1050.00,
        ];
        $payloadTwo = [
            'trx_id' => $trxId,
            'subscriber_id' => $tenantTwo['subscriber_id'],
            'invoice_id' => $tenantTwo['invoice_id'],
            'amount_bdt' => 1050.00,
        ];

        $this->signedPost($payloadOne)->assertStatus(202);
        $this->signedPost($payloadTwo)->assertStatus(202);

        // Duplicate for either tenant is still rejected independently.
        $this->signedPost($payloadOne)->assertStatus(409)->assertJsonPath('status', 'duplicate_ignored');
        $this->signedPost($payloadTwo)->assertStatus(409)->assertJsonPath('status', 'duplicate_ignored');

        PostgresTenantGuc::setSuperAdmin(true);
        try {
            $webhooks = DB::table('payment_webhooks')
                ->where('gateway', 'bkash')
                ->where('trx_id', $trxId)
                ->orderBy('tenant_id')
                ->get();
            $this->assertCount(2, $webhooks);
            $this->assertSame([1, 2], [$webhooks[0]->tenant_id, $webhooks[1]->tenant_id]);
            $this->assertSame($tenantOne['subscriber_id'], (string) $webhooks[0]->subscriber_id);
            $this->assertSame($tenantTwo['subscriber_id'], (string) $webhooks[1]->subscriber_id);
            $this->assertSame(WebhookIdempotencyService::STATE_PROCESSED, $webhooks[0]->state);
            $this->assertSame(WebhookIdempotencyService::STATE_PROCESSED, $webhooks[1]->state);
        } finally {
            PostgresTenantGuc::clear();
        }

        foreach ([1, 2] as $tenantId) {
            DB::transaction(function () use ($tenantId, $trxId, $tenantOne, $tenantTwo): void {
                PostgresTenantGuc::set($tenantId);
                $payments = DB::table('payments')
                    ->where('tenant_id', $tenantId)
                    ->where('trx_id', $trxId)
                    ->get();
                $this->assertCount(1, $payments);

                $entries = DB::table('ledger_entries')
                    ->where('tenant_id', $tenantId)
                    ->where('payment_id', (string) $payments[0]->payment_id)
                    ->get();
                $this->assertCount(2, $entries);
                $this->assertEquals(1050.00, (float) $entries->sum('debit_bdt'));
                $this->assertEquals(1050.00, (float) $entries->sum('credit_bdt'));

                $invoiceId = $tenantId === 1 ? $tenantOne['invoice_id'] : $tenantTwo['invoice_id'];
                $this->assertSame(
                    'paid',
                    DB::table('invoices')->where('invoice_id', $invoiceId)->value('status')
                );
            });
        }
    }

    public function test_redis_outage_falls_back_to_database_idempotency(): void
    {
        $seed = $this->seedTenantBillingData(1);
        $trxId = 'TRX_P01_REDIS_DOWN_'.bin2hex(random_bytes(6));

        $payload = [
            'trx_id' => $trxId,
            'subscriber_id' => $seed['subscriber_id'],
            'invoice_id' => $seed['invoice_id'],
            'amount_bdt' => 1050.00,
        ];

        Redis::shouldReceive('set')->andThrow(new \RuntimeException('Redis unavailable'));
        Redis::shouldReceive('del')->andThrow(new \RuntimeException('Redis unavailable'));
        Redis::shouldReceive('setex')->andThrow(new \RuntimeException('Redis unavailable'));

        $first = $this->signedPost($payload);
        $first->assertStatus(202);
        $this->assertSame('accepted', $first->json('status'));

        $second = $this->signedPost($payload);
        $second->assertStatus(409);
        $this->assertSame('duplicate_ignored', $second->json('status'));

        DB::transaction(function () use ($trxId): void {
            PostgresTenantGuc::set(1);
            $payments = DB::table('payments')
                ->where('tenant_id', 1)
                ->where('gateway', 'bkash')
                ->where('trx_id', $trxId)
                ->get();
            $this->assertCount(1, $payments);

            $entries = DB::table('ledger_entries')
                ->where('payment_id', (string) $payments[0]->payment_id)
                ->get();
            $this->assertCount(2, $entries);
            $this->assertEquals(1050.00, (float) $entries->sum('debit_bdt'));
            $this->assertEquals(1050.00, (float) $entries->sum('credit_bdt'));

            $webhooks = DB::table('payment_webhooks')
                ->where('tenant_id', 1)
                ->where('gateway', 'bkash')
                ->where('trx_id', $trxId)
                ->get();
            $this->assertCount(1, $webhooks);
            $this->assertSame(WebhookIdempotencyService::STATE_PROCESSED, $webhooks[0]->state);
        });
    }
}
