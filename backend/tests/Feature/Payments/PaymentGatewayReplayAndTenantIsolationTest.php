<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Jobs\RestoreSubscriberOnPaymentJob;
use App\Models\BillingAuditLog;
use App\Models\LedgerAccount;
use App\Models\PaymentGatewayConfig;
use App\Services\Audit\BillingAuditService;
use App\Services\Payments\WebhookIdempotencyService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase 1 Task 4 (P0-1): Cross-gateway replay, concurrency, DB-failure retry,
 * and cross-tenant mismatch test suite covering all 4 Bangladesh gateways:
 * bKash, Nagad, SSLCommerz, and aamarPay.
 *
 * Runs against live PostgreSQL/Citus (p0_2_citus_test) and Redis (p0_2_redis_test).
 */
class PaymentGatewayReplayAndTenantIsolationTest extends TestCase
{
    /**
     * Concurrent burst test spawns child PHP processes that need to see
     * committed fixtures on their own PostgreSQL connections.
     */
    protected function connectionsToTransact(): array
    {
        return [];
    }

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
                // ignore Redis cleanup errors
            }
        }

        if ($this->createdTenantIds !== [] || $this->createdSubscriberIds !== []) {
            DB::transaction(function (): void {
                DB::statement("SET LOCAL citus.multi_shard_modify_mode = 'sequential'");
                PostgresTenantGuc::setSuperAdmin(true);

                if ($this->createdSubscriberIds !== []) {
                    DB::table('payment_webhooks')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
                    DB::table('payment_webhook_logs')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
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
    public static function allGatewaysProvider(): array
    {
        return [
            'bkash' => ['bkash'],
            'nagad' => ['nagad'],
            'sslcommerz' => ['sslcommerz'],
            'aamarpay' => ['aamarpay'],
        ];
    }

    /**
     * @return array{tenant_id: int, subscriber_id: string, invoice_id: string, secret: string}
     */
    private function seedTenant(string $gateway): array
    {
        $tenantId = random_int(810000, 899999);
        $subscriberId = (string) Str::uuid();
        $invoiceId = (string) Str::uuid();
        $username = 'p1t4_'.$gateway.'_'.substr(str_replace('-', '', $subscriberId), 0, 10);
        $secret = "tenant_{$gateway}_p1t4_".bin2hex(random_bytes(12));

        $this->createdTenantIds[] = $tenantId;
        $this->createdSubscriberIds[] = $subscriberId;
        $this->createdInvoiceIds[] = $invoiceId;

        DB::table('tenants')->insert([
            'id' => $tenantId,
            'name' => "P1T4 {$gateway} Tenant {$tenantId}",
            'slug' => "p1t4-{$gateway}-{$tenantId}-".Str::lower(Str::random(4)),
            'type' => 'reseller',
            'status' => 'active',
            'bandwidth_quota_mbps' => 1000,
            'timezone' => 'Asia/Dhaka',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::transaction(function () use ($tenantId, $gateway, $secret, $subscriberId, $invoiceId, $username): void {
            PostgresTenantGuc::set($tenantId);

            PaymentGatewayConfig::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'provider' => $gateway,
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

            DB::table('subscribers')->insert([
                'subscriber_id' => $subscriberId,
                'tenant_id' => $tenantId,
                'username' => $username,
                'status' => 'expired',
                'dunning_state' => 'expired',
                'bandwidth_profile' => '20M/20M',
                'expires_at' => now()->subDays(2),
                'created_at' => now()->subMonth(),
            ]);

            if (in_array($gateway, ['bkash', 'nagad'], true)) {
                DB::table('radcheck')->insert([
                    'subscriber_id' => $subscriberId,
                    'username' => $username,
                    'attribute' => 'SSHA-Password',
                    'op' => ':=',
                    'value' => '{SSHA}'.base64_encode(sha1('P1t4Pass@2026', true)),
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
            }

            $bin = 'BIN-P1T4-'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);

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
                'mushak_6_3_number' => 'MUSHAK-P1T4-'.substr($bin, -8),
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
            'secret' => $secret,
        ];
    }

    private function endpointFor(string $gateway): string
    {
        return match ($gateway) {
            'bkash' => '/api/v1/webhooks/bkash',
            'nagad' => '/api/v1/webhooks/nagad',
            'sslcommerz' => '/api/v1/webhooks/sslcommerz/ipn',
            'aamarpay' => '/api/v1/webhooks/aamarpay/ipn',
            default => throw new \InvalidArgumentException("Unsupported gateway: {$gateway}"),
        };
    }

    private function expectedAcceptedStatus(string $gateway): int
    {
        return in_array($gateway, ['bkash', 'nagad'], true) ? 202 : 200;
    }

    private function expectedRejectedStatus(string $gateway): int
    {
        return in_array($gateway, ['bkash', 'nagad'], true) ? 401 : 403;
    }

    /**
     * Build the exact signed JSON body and headers for any of the 4 gateways.
     *
     * @return array{raw_json: string, headers: array<string, string>}
     */
    private function buildSignedRequest(
        string $gateway,
        string $trxId,
        string $invoiceId,
        string $subscriberId,
        string $secret,
        ?string $idempotencyKey = null,
        ?string $nonce = null
    ): array {
        $nonceValue = $nonce ?? ('nonce_p1t4_'.bin2hex(random_bytes(10)));
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) time(),
            'HTTP_X_WEBHOOK_NONCE' => $nonceValue,
        ];

        if ($idempotencyKey !== null) {
            $headers['HTTP_X_IDEMPOTENCY_KEY'] = $idempotencyKey;
            $this->createdRedisKeys[] = "mfs:idempotency:{$idempotencyKey}";
        }

        if (in_array($gateway, ['bkash', 'nagad'], true)) {
            $payload = [
                'trx_id' => $trxId,
                'subscriber_id' => $subscriberId,
                'invoice_id' => $invoiceId,
                'amount_bdt' => '1050.00',
            ];
            $rawJson = json_encode($payload, JSON_THROW_ON_ERROR);
            $headers['HTTP_X_WEBHOOK_SIGNATURE'] = hash_hmac('sha256', $rawJson, $secret);
        } elseif ($gateway === 'sslcommerz') {
            $base = [
                'tran_id' => $trxId,
                'val_id' => 'VAL_'.$trxId,
                'status' => 'VALID',
                'amount' => '1050.00',
                'currency' => 'BDT',
                'value_a' => $invoiceId,
                'value_b' => $subscriberId,
            ];
            $base['verify_sign'] = hash_hmac('sha256', json_encode($base, JSON_THROW_ON_ERROR), $secret);
            $rawJson = json_encode($base, JSON_THROW_ON_ERROR);
        } else {
            $base = [
                'mer_txnid' => $trxId,
                'pg_txnid' => 'PG_'.$trxId,
                'pay_status' => 'Successful',
                'amount' => '1050.00',
                'currency' => 'BDT',
                'opt_a' => $invoiceId,
                'opt_b' => $subscriberId,
            ];
            $base['signature_key'] = hash_hmac('sha256', json_encode($base, JSON_THROW_ON_ERROR), $secret);
            $rawJson = json_encode($base, JSON_THROW_ON_ERROR);
        }

        return [
            'raw_json' => $rawJson,
            'headers' => $headers,
        ];
    }

    private function sendSigned(
        string $gateway,
        string $trxId,
        string $invoiceId,
        string $subscriberId,
        string $secret,
        ?string $idempotencyKey = null,
        ?string $nonce = null,
        ?string $remoteAddr = null
    ): TestResponse {
        app(TenantContext::class)->reset();

        $req = $this->buildSignedRequest($gateway, $trxId, $invoiceId, $subscriberId, $secret, $idempotencyKey, $nonce);
        if ($remoteAddr !== null) {
            $req['headers']['REMOTE_ADDR'] = $remoteAddr;
        }

        return $this->call('POST', $this->endpointFor($gateway), [], [], [], $req['headers'], $req['raw_json']);
    }

    private function assertBalancedSettlementLedger(int $tenantId, string $paymentId, string $expectedAmount): void
    {
        $journals = DB::table('journal_entries')
            ->where('tenant_id', $tenantId)
            ->where('reference_type', 'payment_settlement')
            ->where('reference_id', $paymentId)
            ->get();
        $this->assertCount(1, $journals);

        $entries = DB::table('ledger_entries')
            ->join('ledger_accounts', 'ledger_entries.account_id', '=', 'ledger_accounts.id')
            ->where('ledger_entries.tenant_id', $tenantId)
            ->where('ledger_entries.payment_id', $paymentId)
            ->select('ledger_accounts.code', 'ledger_entries.debit_bdt', 'ledger_entries.credit_bdt')
            ->get();

        $this->assertCount(2, $entries);
        $this->assertSame($expectedAmount, number_format((float) $entries->sum('debit_bdt'), 2, '.', ''));
        $this->assertSame($expectedAmount, number_format((float) $entries->sum('credit_bdt'), 2, '.', ''));

        $debitLeg = $entries->firstWhere('debit_bdt', '>', 0);
        $creditLeg = $entries->firstWhere('credit_bdt', '>', 0);
        $this->assertNotNull($debitLeg);
        $this->assertNotNull($creditLeg);
        $this->assertSame(LedgerAccount::CODE_CASH_MFS_CLEARING, (string) $debitLeg->code);
        $this->assertSame(LedgerAccount::CODE_ACCOUNTS_RECEIVABLE, (string) $creditLeg->code);
        $this->assertSame($expectedAmount, number_format((float) $debitLeg->debit_bdt, 2, '.', ''));
        $this->assertSame($expectedAmount, number_format((float) $creditLeg->credit_bdt, 2, '.', ''));
    }

    #[DataProvider('allGatewaysProvider')]
    public function test_sequential_one_hundred_duplicate_ipn_replay_posts_once(string $gateway): void
    {
        $seed = $this->seedTenant($gateway);
        $trxId = 'TRX_P1T4_DUP100_'.strtoupper($gateway).'_'.bin2hex(random_bytes(5));
        $this->createdRedisKeys[] = "webhook:{$seed['tenant_id']}:{$gateway}:{$trxId}";

        $accepted = 0;
        $duplicates = 0;
        $expectedOk = $this->expectedAcceptedStatus($gateway);

        for ($i = 0; $i < 100; $i++) {
            // Distinct synthetic source IP per callback ensures all 100 hit the
            // authoritative idempotency layer rather than stopping at throttle:public-webhook (30/min).
            $remoteIp = '10.201.'.intdiv($i, 250).'.'.(($i % 250) + 1);
            $response = $this->sendSigned(
                $gateway,
                $trxId,
                $seed['invoice_id'],
                $seed['subscriber_id'],
                $seed['secret'],
                remoteAddr: $remoteIp
            );

            $status = $response->getStatusCode();
            if ($status === $expectedOk) {
                $accepted++;
            } elseif ($status === 409) {
                $duplicates++;
                $this->assertSame('duplicate_ignored', $response->json('status'));
            } else {
                $this->fail("Unexpected status {$status} for {$gateway} replay #{$i}: ".$response->getContent());
            }
        }

        $this->assertSame(1, $accepted, "Expected exactly 1 accepted callback for {$gateway}");
        $this->assertSame(99, $duplicates, "Expected exactly 99 duplicate_ignored callbacks for {$gateway}");

        DB::transaction(function () use ($seed, $gateway, $trxId): void {
            PostgresTenantGuc::set($seed['tenant_id']);
            $this->assertSame('paid', DB::table('invoices')->where('invoice_id', $seed['invoice_id'])->value('status'));
            $this->assertSame('active', DB::table('subscribers')->where('subscriber_id', $seed['subscriber_id'])->value('status'));

            DB::transaction(function () use ($seed, $gateway, $trxId): void {
                $payments = DB::table('payments')
                    ->where('tenant_id', $seed['tenant_id'])
                    ->where('gateway', $gateway)
                    ->where('trx_id', $trxId)
                    ->get();
                $this->assertCount(1, $payments);
                $this->assertSame('1050.00', number_format((float) $payments[0]->amount_bdt, 2, '.', ''));

                $webhooks = DB::table('payment_webhooks')
                    ->where('tenant_id', $seed['tenant_id'])
                    ->where('gateway', $gateway)
                    ->where('trx_id', $trxId)
                    ->get();
                $this->assertCount(1, $webhooks);
                $this->assertSame(WebhookIdempotencyService::STATE_PROCESSED, $webhooks[0]->state);

                $this->assertBalancedSettlementLedger($seed['tenant_id'], (string) $payments[0]->payment_id, '1050.00');
            });
        });
    }

    #[DataProvider('allGatewaysProvider')]
    public function test_concurrent_burst_duplicate_ipn_posts_once(string $gateway): void
    {
        $seed = $this->seedTenant($gateway);
        $trxId = 'TRX_P1T4_BURST_'.strtoupper($gateway).'_'.bin2hex(random_bytes(5));
        $this->createdRedisKeys[] = "webhook:{$seed['tenant_id']}:{$gateway}:{$trxId}";

        $workers = 12;
        $startAt = microtime(true) + 0.6;
        $endpoint = $this->endpointFor($gateway);
        $backendRoot = base_path();
        $workerScript = $backendRoot.'/storage/framework/testing_p1t4_worker.php';

        $code = <<<'PHP'
<?php
declare(strict_types=1);
$input = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
require $input['backend_root'].'/vendor/autoload.php';
$app = require $input['backend_root'].'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\Queue::fake([App\Jobs\RestoreSubscriberOnPaymentJob::class]);

$waitUs = (int) (($input['start_at'] - microtime(true)) * 1_000_000);
if ($waitUs > 0) {
    usleep($waitUs);
}

$server = $input['headers'];
$request = Illuminate\Http\Request::create(
    $input['endpoint'],
    'POST',
    [],
    [],
    [],
    $server,
    $input['raw_json']
);
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'body' => $response->getContent()]);
$kernel->terminate($request, $response);
PHP;

        file_put_contents($workerScript, $code);

        $procs = [];
        try {
            for ($i = 0; $i < $workers; $i++) {
                $signed = $this->buildSignedRequest(
                    $gateway,
                    $trxId,
                    $seed['invoice_id'],
                    $seed['subscriber_id'],
                    $seed['secret']
                );
                $signed['headers']['REMOTE_ADDR'] = '10.202.0.'.($i + 1);

                $payload = json_encode([
                    'backend_root' => $backendRoot,
                    'endpoint' => $endpoint,
                    'raw_json' => $signed['raw_json'],
                    'headers' => $signed['headers'],
                    'start_at' => $startAt,
                ], JSON_THROW_ON_ERROR);

                $descriptors = [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ];

                $env = array_merge(getenv() ?: [], [
                    'APP_ENV' => 'testing',
                    'PATH' => (string) getenv('PATH'),
                ]);

                $proc = proc_open([PHP_BINARY, $workerScript], $descriptors, $pipes, $backendRoot, $env);
                $this->assertIsResource($proc, "Failed to spawn concurrent worker #{$i} for {$gateway}");

                fwrite($pipes[0], $payload);
                fclose($pipes[0]);
                $procs[] = ['proc' => $proc, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
            }

            $accepted = 0;
            $duplicates = 0;
            $other = [];
            $expectedOk = $this->expectedAcceptedStatus($gateway);

            foreach ($procs as $idx => $entry) {
                $stdout = (string) stream_get_contents($entry['stdout']);
                $stderr = (string) stream_get_contents($entry['stderr']);
                fclose($entry['stdout']);
                fclose($entry['stderr']);
                $exitCode = proc_close($entry['proc']);

                $decoded = json_decode(trim($stdout), true);
                if ($exitCode !== 0 || ! is_array($decoded) || ! isset($decoded['status'])) {
                    $other[] = "worker#{$idx} exit={$exitCode} stdout={$stdout} stderr={$stderr}";

                    continue;
                }

                if ((int) $decoded['status'] === $expectedOk) {
                    $accepted++;
                } elseif ((int) $decoded['status'] === 409) {
                    $duplicates++;
                } else {
                    $other[] = "worker#{$idx} status={$decoded['status']} body={$decoded['body']}";
                }
            }

            $this->assertSame([], $other, "Unexpected concurrent responses for {$gateway}: ".implode('; ', $other));
            $this->assertSame(1, $accepted, "Expected exactly 1 accepted concurrent callback for {$gateway}");
            $this->assertSame($workers - 1, $duplicates, "Expected remaining concurrent callbacks to return 409 for {$gateway}");

            DB::transaction(function () use ($seed, $gateway, $trxId): void {
                PostgresTenantGuc::set($seed['tenant_id']);
                $payments = DB::table('payments')
                    ->where('tenant_id', $seed['tenant_id'])
                    ->where('gateway', $gateway)
                    ->where('trx_id', $trxId)
                    ->get();
                $this->assertCount(1, $payments);
                $this->assertSame('1050.00', number_format((float) $payments[0]->amount_bdt, 2, '.', ''));

                $webhooks = DB::table('payment_webhooks')
                    ->where('tenant_id', $seed['tenant_id'])
                    ->where('gateway', $gateway)
                    ->where('trx_id', $trxId)
                    ->get();
                $this->assertCount(1, $webhooks);
                $this->assertSame(WebhookIdempotencyService::STATE_PROCESSED, $webhooks[0]->state);

                $this->assertBalancedSettlementLedger($seed['tenant_id'], (string) $payments[0]->payment_id, '1050.00');
            });
        } finally {
            @unlink($workerScript);
        }
    }

    #[DataProvider('allGatewaysProvider')]
    public function test_mismatched_tenant_callbacks_hard_rejected_with_zero_cross_tenant_state_change(string $gateway): void
    {
        $tenantA = $this->seedTenant($gateway);
        $tenantB = $this->seedTenant($gateway);
        $trxId = 'TRX_P1T4_XTEN_'.strtoupper($gateway).'_'.bin2hex(random_bytes(5));
        $rejected = $this->expectedRejectedStatus($gateway);

        // 1. Valid signature for Tenant A targeting Tenant B's invoice + Tenant B's subscriber
        $this->sendSigned($gateway, $trxId.'_1', $tenantB['invoice_id'], $tenantB['subscriber_id'], $tenantA['secret'])
            ->assertStatus($rejected);

        // 2. Valid signature for Tenant A targeting Tenant A's invoice + Tenant B's subscriber
        $this->sendSigned($gateway, $trxId.'_2', $tenantA['invoice_id'], $tenantB['subscriber_id'], $tenantA['secret'])
            ->assertStatus($rejected);

        // 3. Valid signature for Tenant A targeting Tenant B's invoice + Tenant A's subscriber
        $this->sendSigned($gateway, $trxId.'_3', $tenantB['invoice_id'], $tenantA['subscriber_id'], $tenantA['secret'])
            ->assertStatus($rejected);

        // Assert zero state mutation across both tenants
        foreach ([$tenantA, $tenantB] as $tenant) {
            DB::transaction(function () use ($tenant): void {
                PostgresTenantGuc::set($tenant['tenant_id']);
                $this->assertSame(
                    0,
                    DB::table('payments')->where('tenant_id', $tenant['tenant_id'])->count()
                );
                $this->assertSame(
                    0,
                    DB::table('payment_webhooks')->where('tenant_id', $tenant['tenant_id'])->count()
                );
                $this->assertSame(
                    0,
                    DB::table('ledger_entries')->where('tenant_id', $tenant['tenant_id'])->count()
                );
                $this->assertSame(
                    'unpaid',
                    DB::table('invoices')->where('invoice_id', $tenant['invoice_id'])->value('status')
                );
                $this->assertSame(
                    'expired',
                    DB::table('subscribers')->where('subscriber_id', $tenant['subscriber_id'])->value('status')
                );
            });
        }
    }

    #[DataProvider('allGatewaysProvider')]
    public function test_simulated_db_failure_followed_by_legitimate_retry_posts_once(string $gateway): void
    {
        $seed = $this->seedTenant($gateway);
        $trxId = 'TRX_P1T4_RETRY_'.strtoupper($gateway).'_'.bin2hex(random_bytes(5));
        $idemKey = 'idem_p1t4_'.strtoupper($gateway).'_'.bin2hex(random_bytes(6));
        $this->createdRedisKeys[] = "webhook:{$seed['tenant_id']}:{$gateway}:{$trxId}";

        $flag = new \stdClass;
        $flag->fail = true;

        if (in_array($gateway, ['bkash', 'nagad'], true)) {
            $this->app->instance(BillingAuditService::class, new class($flag) extends BillingAuditService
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

                        throw new \RuntimeException('Simulated DB failure during MFS settlement');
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
            });
        } else {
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

                        throw new \RuntimeException('Simulated DB failure during IPN settlement');
                    }

                    parent::recordSuccess($gateway, $idempotencyKey, $payload, $subscriberId, $tenantId);
                }
            });
        }

        // First attempt fails (500), rolls back DB, marks webhook failed, frees Redis key
        $this->sendSigned($gateway, $trxId, $seed['invoice_id'], $seed['subscriber_id'], $seed['secret'], $idemKey)
            ->assertStatus(500)
            ->assertJson(['status' => 'failed']);

        DB::transaction(function () use ($seed, $gateway, $trxId): void {
            PostgresTenantGuc::set($seed['tenant_id']);
            $this->assertSame(0, DB::table('payments')->where('trx_id', $trxId)->count());
            $this->assertSame(0, DB::table('ledger_entries')->where('tenant_id', $seed['tenant_id'])->count());
            $this->assertSame('unpaid', DB::table('invoices')->where('invoice_id', $seed['invoice_id'])->value('status'));
            $this->assertSame('expired', DB::table('subscribers')->where('subscriber_id', $seed['subscriber_id'])->value('status'));
            $this->assertSame(
                WebhookIdempotencyService::STATE_FAILED,
                DB::table('payment_webhooks')
                    ->where('tenant_id', $seed['tenant_id'])
                    ->where('gateway', $gateway)
                    ->where('trx_id', $trxId)
                    ->value('state')
            );
        });

        // Retry with SAME X-Idempotency-Key (fresh nonce) posts exactly once
        $this->sendSigned($gateway, $trxId, $seed['invoice_id'], $seed['subscriber_id'], $seed['secret'], $idemKey)
            ->assertStatus($this->expectedAcceptedStatus($gateway));

        // Subsequent replay (fresh nonce) is rejected as duplicate
        $this->sendSigned($gateway, $trxId, $seed['invoice_id'], $seed['subscriber_id'], $seed['secret'])
            ->assertStatus(409)
            ->assertJson(['status' => 'duplicate_ignored']);

        DB::transaction(function () use ($seed, $gateway, $trxId): void {
            PostgresTenantGuc::set($seed['tenant_id']);
            $payments = DB::table('payments')
                ->where('tenant_id', $seed['tenant_id'])
                ->where('gateway', $gateway)
                ->where('trx_id', $trxId)
                ->get();
            $this->assertCount(1, $payments);
            $this->assertSame('1050.00', number_format((float) $payments[0]->amount_bdt, 2, '.', ''));

            $this->assertSame(
                WebhookIdempotencyService::STATE_PROCESSED,
                DB::table('payment_webhooks')
                    ->where('tenant_id', $seed['tenant_id'])
                    ->where('gateway', $gateway)
                    ->where('trx_id', $trxId)
                    ->value('state')
            );

            $this->assertBalancedSettlementLedger($seed['tenant_id'], (string) $payments[0]->payment_id, '1050.00');
        });
    }

    #[DataProvider('allGatewaysProvider')]
    public function test_same_gateway_and_trx_id_isolated_across_tenants(string $gateway): void
    {
        $tenantA = $this->seedTenant($gateway);
        $tenantB = $this->seedTenant($gateway);
        $trxId = 'TRX_P1T4_SAME_'.strtoupper($gateway).'_'.bin2hex(random_bytes(5));
        $this->createdRedisKeys[] = "webhook:{$tenantA['tenant_id']}:{$gateway}:{$trxId}";
        $this->createdRedisKeys[] = "webhook:{$tenantB['tenant_id']}:{$gateway}:{$trxId}";

        $expectedOk = $this->expectedAcceptedStatus($gateway);

        $this->sendSigned($gateway, $trxId, $tenantA['invoice_id'], $tenantA['subscriber_id'], $tenantA['secret'])
            ->assertStatus($expectedOk);
        $this->sendSigned($gateway, $trxId, $tenantB['invoice_id'], $tenantB['subscriber_id'], $tenantB['secret'])
            ->assertStatus($expectedOk);

        // Replays for each tenant are independently rejected
        $this->sendSigned($gateway, $trxId, $tenantA['invoice_id'], $tenantA['subscriber_id'], $tenantA['secret'])
            ->assertStatus(409)
            ->assertJson(['status' => 'duplicate_ignored']);
        $this->sendSigned($gateway, $trxId, $tenantB['invoice_id'], $tenantB['subscriber_id'], $tenantB['secret'])
            ->assertStatus(409)
            ->assertJson(['status' => 'duplicate_ignored']);

        foreach ([$tenantA, $tenantB] as $tenant) {
            DB::transaction(function () use ($tenant, $gateway, $trxId): void {
                PostgresTenantGuc::set($tenant['tenant_id']);
                $payments = DB::table('payments')
                    ->where('tenant_id', $tenant['tenant_id'])
                    ->where('gateway', $gateway)
                    ->where('trx_id', $trxId)
                    ->get();
                $this->assertCount(1, $payments);
                $this->assertBalancedSettlementLedger($tenant['tenant_id'], (string) $payments[0]->payment_id, '1050.00');
                $this->assertSame(
                    WebhookIdempotencyService::STATE_PROCESSED,
                    DB::table('payment_webhooks')
                        ->where('tenant_id', $tenant['tenant_id'])
                        ->where('gateway', $gateway)
                        ->where('trx_id', $trxId)
                        ->value('state')
                );
            });
        }
    }
}
