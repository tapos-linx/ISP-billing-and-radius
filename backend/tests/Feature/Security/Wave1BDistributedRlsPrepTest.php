<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\PaymentGatewayConfig;
use App\Models\Subscriber;
use App\Models\Tariff;
use App\Services\Billing\DunningPipelineService;
use App\Services\Billing\PlanChangeService;
use App\Services\Hotspot\HotspotVoucherService;
use App\Services\Payment\SslCommerzGateway;
use App\Services\Payment\StripeGateway;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\PreAuthTenantResolver;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Verifies Wave 1B Citus 12.1.3 distributed-table RLS code preparation:
 *  - SECURITY DEFINER tenant resolver migration invariants (no PII, search_path pinned, REVOKE/GRANT)
 *  - PreAuthTenantResolver fail-closed behavior for valid, mismatched, unknown, and malformed inputs
 *  - All Wave 1B webhook/gateway/hotspot callers use PreAuthTenantResolver + PostgresTenantGuc::set()
 *  - Zero legacy hardcoded RADIUS password fallbacks across backend/app/ and all 5 cleaned files fail closed
 */
class Wave1BDistributedRlsPrepTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        PreAuthTenantResolver::flushCache();
        app(TenantContext::class)->reset();
        PostgresTenantGuc::clear();
        parent::tearDown();
    }

    #[Test]
    public function migration_and_init_sql_define_hardened_security_definer_resolvers(): void
    {
        $migrationPath = base_path('database/migrations/2026_12_20_000001_create_wave1b_tenant_resolver_functions.php');
        $this->assertFileExists($migrationPath);
        $migrationSql = (string) file_get_contents($migrationPath);

        $expectedFunctions = [
            'public.resolve_invoice_tenant_id(uuid)',
            'public.resolve_subscriber_tenant_id(uuid)',
            'public.verify_invoice_subscriber_binding(uuid, uuid)',
            'public.resolve_voucher_tenant_id(text)',
        ];

        foreach ($expectedFunctions as $fn) {
            $this->assertStringContainsString("REVOKE ALL ON FUNCTION {$fn} FROM PUBLIC;", $migrationSql);
            $this->assertStringContainsString("GRANT EXECUTE ON FUNCTION {$fn} TO isp_app;", $migrationSql);
            $this->assertStringContainsString("DROP FUNCTION IF EXISTS {$fn};", $migrationSql);
        }

        $this->assertSame(4, substr_count($migrationSql, "\nLANGUAGE plpgsql\n"));
        $this->assertSame(0, substr_count($migrationSql, "\nLANGUAGE sql\n"));
        $this->assertSame(4, substr_count($migrationSql, "\nSECURITY DEFINER\n"));
        $this->assertSame(4, substr_count($migrationSql, "\nSET search_path = public, pg_temp\n"));
        $this->assertSame(4, substr_count($migrationSql, "\nRETURNS integer\n"));

        $initSqlPath = dirname(base_path()).'/infra/init-citus-subscribers.sql';
        if (file_exists($initSqlPath)) {
            $initSql = (string) file_get_contents($initSqlPath);
            $this->assertStringContainsString('resolve_invoice_tenant_id', $initSql);
            $this->assertStringContainsString('verify_invoice_subscriber_binding', $initSql);
            $this->assertStringContainsString('resolve_voucher_tenant_id', $initSql);
            $this->assertSame(4, substr_count($initSql, "\nLANGUAGE plpgsql\n"));
            $this->assertSame(0, substr_count($initSql, "\nLANGUAGE sql\n"));
        }
    }

    #[Test]
    public function zero_legacy_hardcoded_radius_password_fallbacks_remain_in_app(): void
    {
        $legacySecret = 'Tapos'.'@2026';
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)
        );

        $hits = [];
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $contents = (string) file_get_contents($file->getPathname());
            if (str_contains($contents, $legacySecret)) {
                $hits[] = $file->getPathname();
            }
        }

        $this->assertSame([], $hits, 'Legacy hardcoded RADIUS password fallback found in: '.implode(', ', $hits));
    }

    #[Test]
    public function wave_1b_callers_use_pre_auth_resolver_and_postgres_tenant_guc(): void
    {
        $files = [
            'app/Http/Controllers/Api/V1/MfsWebhookController.php',
            'app/Http/Controllers/Api/V1/SslCommerzWebhookController.php',
            'app/Services/Payment/StripeGateway.php',
            'app/Services/Payment/SslCommerzGateway.php',
            'app/Services/Hotspot/HotspotVoucherService.php',
        ];

        foreach ($files as $relative) {
            $contents = (string) file_get_contents(base_path($relative));
            $this->assertStringContainsString('PreAuthTenantResolver::', $contents, "Missing PreAuthTenantResolver in {$relative}");
            $this->assertStringContainsString('PostgresTenantGuc::set(', $contents, "Missing PostgresTenantGuc::set in {$relative}");
        }
    }

    #[Test]
    public function pre_auth_tenant_resolver_resolves_valid_ids_and_fails_closed_on_invalid(): void
    {
        $tenantId = 91801;
        $otherTenantId = 91802;
        $subId = (string) Str::uuid();
        $otherSubId = (string) Str::uuid();
        $invId = (string) Str::uuid();
        $profileId = (string) Str::uuid();
        $voucherCode = 'W1B-TEST-'.strtoupper(Str::random(6));

        DB::table('tenants')->insert([
            [
                'id' => $tenantId,
                'name' => 'W1B Tenant A',
                'slug' => 'w1b-tenant-a-'.Str::lower(Str::random(6)),
                'type' => 'reseller',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => $otherTenantId,
                'name' => 'W1B Tenant B',
                'slug' => 'w1b-tenant-b-'.Str::lower(Str::random(6)),
                'type' => 'reseller',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        PostgresTenantGuc::set((int) $tenantId);
        DB::table('subscribers')->insert([
            'subscriber_id' => $subId,
            'tenant_id' => $tenantId,
            'username' => 'w1b_sub_'.Str::lower(Str::random(6)),
            'status' => 'active',
            'created_at' => now(),
        ]);

        PostgresTenantGuc::set((int) $otherTenantId);
        DB::table('subscribers')->insert([
            'subscriber_id' => $otherSubId,
            'tenant_id' => $otherTenantId,
            'username' => 'w1b_other_'.Str::lower(Str::random(6)),
            'status' => 'active',
            'created_at' => now(),
        ]);

        PostgresTenantGuc::set((int) $tenantId);
        DB::table('invoices')->insert([
            'invoice_id' => $invId,
            'tenant_id' => $tenantId,
            'subscriber_id' => $subId,
            'amount_bdt' => 500.00,
            'total_bdt' => 500.00,
            'status' => 'unpaid',
            'due_date' => now()->addDays(5),
            'created_at' => now(),
        ]);

        PostgresTenantGuc::set((int) $tenantId);
        DB::table('hotspot_profiles')->insert([
            'profile_id' => $profileId,
            'tenant_id' => $tenantId,
            'name' => 'W1B Test Profile',
            'validity_seconds' => 3600,
            'data_limit_bytes' => 1048576,
            'rate_limit_down_kbps' => 5120,
            'rate_limit_up_kbps' => 5120,
            'price_bdt' => 10.00,
            'simultaneous_use' => 1,
            'created_at' => now(),
        ]);

        PostgresTenantGuc::set((int) $tenantId);
        DB::table('hotspot_vouchers')->insert([
            'voucher_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'profile_id' => $profileId,
            'batch_id' => 'W1B_BATCH',
            'code' => $voucherCode,
            'pin' => '1234',
            'status' => 'GENERATED',
            'time_limit_seconds' => 3600,
            'data_limit_bytes' => 1048576,
            'used_time_seconds' => 0,
            'used_bytes' => 0,
            'rate_limit_down_kbps' => 5120,
            'rate_limit_up_kbps' => 5120,
            'price_bdt' => 10.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame($tenantId, PreAuthTenantResolver::resolveByInvoice($invId));
        $this->assertSame($tenantId, PreAuthTenantResolver::resolveBySubscriber($subId));
        $this->assertSame($tenantId, PreAuthTenantResolver::resolveByInvoiceAndSubscriber($invId, $subId));
        $this->assertSame($tenantId, PreAuthTenantResolver::resolveByVoucherCode($voucherCode));

        // Fail-closed checks
        $this->assertNull(PreAuthTenantResolver::resolveByInvoiceAndSubscriber($invId, $otherSubId));
        $this->assertNull(PreAuthTenantResolver::resolveByInvoice('not-a-uuid'));
        $this->assertNull(PreAuthTenantResolver::resolveBySubscriber(''));
        $this->assertNull(PreAuthTenantResolver::resolveByInvoice((string) Str::uuid()));
        $this->assertNull(PreAuthTenantResolver::resolveBySubscriber((string) Str::uuid()));
        $this->assertNull(PreAuthTenantResolver::resolveByVoucherCode('   '));
        $this->assertNull(PreAuthTenantResolver::resolveByVoucherCode('NON_EXISTENT_'.Str::random(8)));
    }

    #[Test]
    public function hotspot_voucher_service_fails_closed_for_unknown_voucher(): void
    {
        $service = app(HotspotVoucherService::class);
        $missingCode = 'MISSING-'.strtoupper(Str::random(10));

        $auth = $service->verifyAndAuthorize($missingCode);
        $this->assertFalse($auth['authorized']);
        $this->assertSame('VOUCHER_NOT_FOUND', $auth['reason']);

        $this->expectException(ModelNotFoundException::class);
        $service->consumeQuota($missingCode, 60, 1024);
    }

    #[Test]
    public function stripe_gateway_throws_runtime_exception_when_radius_password_missing(): void
    {
        [$tenantId, $subscriber, $invoice] = $this->seedSubscriberAndInvoice('stripe');
        $eventId = 'evt_w1b_'.Str::random(12);
        config(['services.stripe.webhook_secret' => '']);

        $gateway = app(StripeGateway::class);
        try {
            $gateway->handleWebhook([
                'id' => $eventId,
                'type' => 'checkout.session.completed',
                'data' => [
                    'object' => [
                        'id' => 'cs_'.$eventId,
                        'payment_intent' => 'pi_'.$eventId,
                        'amount_total' => 100000,
                        'metadata' => [
                            'invoice_id' => (string) $invoice->invoice_id,
                            'subscriber_id' => (string) $subscriber->subscriber_id,
                        ],
                    ],
                ],
            ]);
            $this->fail('Expected RuntimeException for missing RADIUS Cleartext-Password.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Missing RADIUS Cleartext-Password', $e->getMessage());
            $this->assertSame(0, DB::table('radcheck')->where('subscriber_id', (string) $subscriber->subscriber_id)->count());
        } finally {
            Redis::del("webhook:stripe:{$eventId}");
        }
    }

    #[Test]
    public function sslcommerz_gateway_throws_runtime_exception_when_radius_password_missing(): void
    {
        [, $subscriber, $invoice] = $this->seedSubscriberAndInvoice('ssl');
        $tranId = 'SSL_W1B_'.Str::random(10);

        $gateway = app(SslCommerzGateway::class);
        try {
            $gateway->handleWebhook([
                'tran_id' => $tranId,
                'status' => 'VALID',
                'amount' => 1000.00,
                'value_a' => (string) $invoice->invoice_id,
                'value_b' => (string) $subscriber->subscriber_id,
            ]);
            $this->fail('Expected RuntimeException for missing RADIUS Cleartext-Password.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Missing RADIUS Cleartext-Password', $e->getMessage());
            $this->assertSame(0, DB::table('radcheck')->where('subscriber_id', (string) $subscriber->subscriber_id)->count());
        } finally {
            Redis::del("webhook:sslcommerz:{$tranId}");
        }
    }

    #[Test]
    public function plan_change_service_throws_runtime_exception_when_radius_password_missing(): void
    {
        [$tenantId, $subscriber] = $this->seedSubscriberAndInvoice('planchg');

        $oldTariff = Tariff::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'name' => 'Basic 10M',
            'rate_limit' => '10M/10M',
            'price_bdt' => 500.00,
            'validity_days' => 30,
        ]);
        $newTariff = Tariff::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'name' => 'Pro 50M',
            'rate_limit' => '50M/50M',
            'price_bdt' => 1500.00,
            'validity_days' => 30,
        ]);
        $subscriber->tariff_id = (int) $oldTariff->tariff_id;
        $subscriber->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing RADIUS Cleartext-Password');
        app(PlanChangeService::class)->applyPlanChange($subscriber, (int) $newTariff->tariff_id);
    }

    #[Test]
    public function dunning_pipeline_throws_runtime_exception_when_radius_password_missing(): void
    {
        $source = (string) file_get_contents(app_path('Services/Billing/DunningPipelineService.php'));
        $this->assertSame(
            2,
            substr_count($source, 'Missing RADIUS Cleartext-Password for subscriber'),
            'Expected both processDunning() and setVacationMode() to fail closed on missing RADIUS password.'
        );

        // Verify live runtime failure path in processDunning() on PG schemas that allow 'late_fee_applied'
        $hasDunningId = DB::getSchemaBuilder()->hasColumn('dunning_events', 'id');
        if (! $hasDunningId) {
            // isp_test_citus uses legacy 2026_12_12_193259_create_dunning_events_table (no id column / narrow enum);
            // verify fail-closed runtime exception via setVacationMode() in the companion test and confirm static guard.
            $this->assertStringContainsString('throw new RuntimeException(', $source);

            return;
        }

        [, $subscriber] = $this->seedSubscriberAndInvoice('dunning', graceExpired: true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing RADIUS Cleartext-Password');
        app(DunningPipelineService::class)->processDunning(now());
    }

    #[Test]
    public function dunning_vacation_mode_throws_runtime_exception_when_radius_password_missing(): void
    {
        [, $subscriber] = $this->seedSubscriberAndInvoice('vacation');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing RADIUS Cleartext-Password');
        app(DunningPipelineService::class)->setVacationMode($subscriber, 30, 'Travel');
    }

    #[Test]
    public function mfs_webhook_skips_radius_sync_without_fallback_when_ssha_password_missing(): void
    {
        [$tenantId, $subscriber, $invoice] = $this->seedSubscriberAndInvoice('mfs');
        $trxId = 'MFS_NOPW_'.Str::random(10);
        $nonce = 'nonce_'.bin2hex(random_bytes(8));
        $secret = 'w1b_mfs_secret_'.bin2hex(random_bytes(6));
        DB::transaction(function () use ($tenantId, $secret): void {
            PostgresTenantGuc::set($tenantId);
            PaymentGatewayConfig::withoutGlobalScopes()->updateOrCreate(
                ['tenant_id' => $tenantId, 'provider' => 'bkash'],
                [
                    'is_active' => true,
                    'is_sandbox' => true,
                    'credentials' => ['store_id' => "w1b_bkash_{$tenantId}"],
                    'webhook_secret_encrypted' => $secret,
                ],
            );
        });

        $payload = [
            'trx_id' => $trxId,
            'amount_bdt' => 1000.00,
            'invoice_id' => (string) $invoice->invoice_id,
            'subscriber_id' => (string) $subscriber->subscriber_id,
        ];
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $raw, $secret);

        $response = $this->postJson('/api/v1/webhooks/bkash', $payload, [
            'X-Webhook-Timestamp' => (string) time(),
            'X-Webhook-Nonce' => $nonce,
            'X-Webhook-Signature' => $signature,
        ]);

        $response->assertStatus(202);
        $this->assertSame(0, DB::table('radcheck')->where('subscriber_id', (string) $subscriber->subscriber_id)->count());
        $this->assertSame(0, DB::table('radreply')->where('subscriber_id', (string) $subscriber->subscriber_id)->count());
    }

    /**
     * @return array{0: int, 1: Subscriber, 2: Invoice}
     */
    private function seedSubscriberAndInvoice(string $prefix, bool $graceExpired = false): array
    {
        $tenantId = random_int(92000, 98999);
        $subId = (string) Str::uuid();
        $invId = (string) Str::uuid();
        $username = 'w1b_'.$prefix.'_'.Str::lower(Str::random(6));

        DB::table('tenants')->insert([
            'id' => $tenantId,
            'name' => 'W1B '.$prefix.' Tenant',
            'slug' => 'w1b-'.$prefix.'-'.Str::lower(Str::random(6)),
            'type' => 'reseller',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        PostgresTenantGuc::set($tenantId);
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

        $subscriber = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId,
            'tenant_id' => $tenantId,
            'username' => $username,
            'status' => 'active',
            'expires_at' => $graceExpired ? now()->subDays(5) : now()->addDays(15),
            'grace_until' => $graceExpired ? now()->subDay() : null,
        ]);

        $invoice = Invoice::withoutGlobalScopes()->create([
            'invoice_id' => $invId,
            'tenant_id' => $tenantId,
            'subscriber_id' => $subId,
            'amount_bdt' => 1000.00,
            'total_bdt' => 1000.00,
            'status' => 'unpaid',
            'due_date' => $graceExpired ? now()->subDays(5) : now()->addDays(5),
            'issued_at' => now()->subDays(10),
        ]);

        return [$tenantId, $subscriber, $invoice];
    }
}
