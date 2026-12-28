<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\BindOptionalApiToken;
use App\Jobs\ExpireOverdueSubscribersJob;
use App\Jobs\ExportSubscriberJob;
use App\Jobs\ProcessAutoPayJob;
use App\Jobs\ReconcileMfsPaymentsJob;
use App\Jobs\RestoreSubscriberOnPaymentJob;
use App\Jobs\SendTransactionalNotificationJob;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentToken;
use App\Models\Subscriber;
use App\Services\Audit\BillingAuditService;
use App\Services\Billing\DunningStateMachine;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Radius\RadiusCoaService;
use App\Services\Radius\RadiusSyncService;
use App\Services\Sms\SmsDeliveryService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use App\Services\Traffic\NetflowAnalysisService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Verifies Wave 1 Citus 12.1.3 distributed-table RLS readiness:
 *  - Middleware terminate() resets TenantContext + PostgreSQL GUC
 *  - NetflowAnalysisService groups multi-tenant M2M batches per tenant in transactions
 *  - Wave 1 background jobs fail closed on <= 0 tenantId and reset context on exit
 *  - Every audited Wave 1 job/webhook/ingest handler invokes PostgresTenantGuc::set()
 */
class Wave1DistributedRlsPrepTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        PostgresTenantGuc::clear();
        parent::tearDown();
    }

    #[Test]
    public function auth_middleware_terminate_resets_tenant_context_and_guc(): void
    {
        $context = app(TenantContext::class);
        $request = Request::create('/api/v1/subscribers', 'GET');
        $response = new Response('ok', 200);

        $context->setTenantId(5);
        $this->assertSame(5, $context->getTenantId());
        app(AuthenticateApiToken::class)->terminate($request, $response);
        $this->assertNull($context->getTenantId());

        if (DB::connection()->getDriverName() === 'pgsql') {
            $val = DB::selectOne("SELECT current_setting('app.current_tenant_id', true) AS val");
            $this->assertContains($val->val ?? null, [null, '']);
        }

        $context->setTenantId(8);
        $this->assertSame(8, $context->getTenantId());
        app(BindOptionalApiToken::class)->terminate($request, $response);
        $this->assertNull($context->getTenantId());

        if (DB::connection()->getDriverName() === 'pgsql') {
            $val = DB::selectOne("SELECT current_setting('app.current_tenant_id', true) AS val");
            $this->assertContains($val->val ?? null, [null, '']);
        }
    }

    #[Test]
    public function netflow_ingest_rejects_non_positive_tenant_and_persists_multi_tenant_batches(): void
    {
        $service = app(NetflowAnalysisService::class);

        $this->expectException(InvalidArgumentException::class);
        $service->ingestFlows([
            [
                'tenant_id' => 0,
                'src_ip' => '10.0.0.1',
                'dst_ip' => '8.8.8.8',
                'protocol' => 'udp',
                'src_port' => 53000,
                'dst_port' => 53,
                'bytes' => 512,
                'packets' => 2,
            ],
        ]);
    }

    #[Test]
    public function netflow_ingest_groups_flows_per_tenant_and_writes_real_rows(): void
    {
        $service = app(NetflowAnalysisService::class);
        $t1 = 91101;
        $t2 = 91102;

        $count = $service->ingestFlows([
            [
                'tenant_id' => $t1,
                'subscriber_id' => (string) Str::uuid(),
                'src_ip' => '10.10.1.10',
                'dst_ip' => '1.1.1.1',
                'protocol' => 'tcp',
                'src_port' => 40001,
                'dst_port' => 443,
                'bytes' => 4096,
                'packets' => 10,
            ],
            [
                'tenant_id' => $t2,
                'subscriber_id' => (string) Str::uuid(),
                'src_ip' => '10.20.2.20',
                'dst_ip' => '8.8.4.4',
                'protocol' => 'udp',
                'src_port' => 40002,
                'dst_port' => 53,
                'bytes' => 256,
                'packets' => 1,
            ],
        ]);

        $this->assertSame(2, $count);
        PostgresTenantGuc::set($t1);
        $this->assertSame(1, DB::table('netflow_records')->where('tenant_id', $t1)->count());
        PostgresTenantGuc::set($t2);
        $this->assertSame(1, DB::table('netflow_records')->where('tenant_id', $t2)->count());
        PostgresTenantGuc::clear();
    }

    #[Test]
    public function wave_1_jobs_fail_closed_on_non_positive_tenant_id(): void
    {
        $cases = [
            fn () => (new ExportSubscriberJob((string) Str::uuid(), [], 0))->handle(),
            fn () => (new ReconcileMfsPaymentsJob(0))->handle(),
            fn () => (new ExpireOverdueSubscribersJob(0))->handle(app(RadiusCoaService::class)),
            fn () => (new RestoreSubscriberOnPaymentJob((string) Str::uuid(), (string) Str::uuid(), 'bkash', 100.0, 0))->handle(app(DunningStateMachine::class)),
            fn () => (new SendTransactionalNotificationJob('sms', '01700000000', 'TPL', 'body', null, null, 0))->handle(),
        ];

        foreach ($cases as $idx => $invoke) {
            try {
                $invoke();
                $this->fail("Expected InvalidArgumentException for Wave 1 job case #{$idx}");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    #[Test]
    public function export_and_reconcile_jobs_reset_tenant_context_after_execution(): void
    {
        $context = app(TenantContext::class);

        (new ExportSubscriberJob((string) Str::uuid(), [], 1))->handle();
        $this->assertNull($context->getTenantId());

        (new ReconcileMfsPaymentsJob(91199))->handle();
        $this->assertNull($context->getTenantId());
    }

    #[Test]
    public function audited_wave_1_callers_all_bind_postgres_tenant_guc(): void
    {
        $files = [
            'app/Jobs/ProcessAutoPayJob.php',
            'app/Jobs/ExpireOverdueSubscribersJob.php',
            'app/Jobs/ReconcileMfsPaymentsJob.php',
            'app/Jobs/RestoreSubscriberOnPaymentJob.php',
            'app/Jobs/SendTransactionalNotificationJob.php',
            'app/Jobs/ExportSubscriberJob.php',
            'app/Http/Controllers/Api/V1/MfsWebhookController.php',
            'app/Http/Controllers/Api/V1/SslCommerzWebhookController.php',
            'app/Services/Traffic/NetflowAnalysisService.php',
        ];

        foreach ($files as $relative) {
            $contents = (string) file_get_contents(base_path($relative));
            $this->assertStringContainsString(
                'PostgresTenantGuc::set(',
                $contents,
                "Expected {$relative} to invoke PostgresTenantGuc::set()."
            );
        }
    }

    #[Test]
    public function process_auto_pay_fails_closed_without_hardcoded_password_fallback(): void
    {
        $source = (string) file_get_contents(base_path('app/Jobs/ProcessAutoPayJob.php'));
        $legacySecret = 'Tapos'.'@2026';
        $this->assertStringNotContainsString($legacySecret, $source);

        $tenantId = 91255;
        $subId = (string) Str::uuid();
        $invId = (string) Str::uuid();
        $username = 'autopay_nopw_'.Str::lower(Str::random(6));

        PostgresTenantGuc::set((int) $tenantId);
        Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => $subId,
            'tenant_id' => $tenantId,
            'username' => $username,
            'status' => 'active',
            'auto_pay_enabled' => true,
            'expires_at' => now()->subDay(),
        ]);

        PostgresTenantGuc::set((int) $tenantId);
        Invoice::withoutGlobalScopes()->create([
            'invoice_id' => $invId,
            'tenant_id' => $tenantId,
            'subscriber_id' => $subId,
            'amount_bdt' => 1000.00,
            'total_bdt' => 1000.00,
            'status' => 'unpaid',
            'due_date' => now()->subDay(),
            'issued_at' => now()->subDays(10),
        ]);

        PostgresTenantGuc::set((int) $tenantId);
        PaymentToken::withoutGlobalScopes()->create([
            'token_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'subscriber_id' => $subId,
            'gateway' => 'bkash',
            'customer_token' => 'cus_'.Str::random(10),
            'payment_method_token' => 'pm_'.Str::random(10),
            'card_brand' => 'visa',
            'card_last4' => '4242',
            'exp_month' => 12,
            'exp_year' => 2030,
            'is_default' => true,
            'status' => 'active',
            'retry_count' => 0,
        ]);

        $result = (new ProcessAutoPayJob)->handle(
            app(DoubleEntryLedgerService::class),
            app(RadiusSyncService::class),
            app(RadiusCoaService::class),
            app(BillingAuditService::class),
            app(SmsDeliveryService::class)
        );

        $this->assertGreaterThanOrEqual(1, $result['failed']);
        $this->assertNull(app(TenantContext::class)->getTenantId());
        PostgresTenantGuc::set((int) $tenantId);
        $this->assertSame(0, DB::table('radcheck')->where('username', $username)->count());
        $this->assertSame(0, Payment::withoutGlobalScopes()->where('invoice_id', $invId)->count());
        $this->assertSame('unpaid', Invoice::withoutGlobalScopes()->where('invoice_id', $invId)->value('status'));
        PostgresTenantGuc::clear();
    }
}
