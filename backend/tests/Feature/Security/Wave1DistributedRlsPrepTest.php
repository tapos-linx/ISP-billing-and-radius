<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\BindOptionalApiToken;
use App\Jobs\ExpireOverdueSubscribersJob;
use App\Jobs\ExportSubscriberJob;
use App\Jobs\ReconcileMfsPaymentsJob;
use App\Jobs\RestoreSubscriberOnPaymentJob;
use App\Jobs\SendTransactionalNotificationJob;
use App\Services\Billing\DunningStateMachine;
use App\Services\Radius\RadiusCoaService;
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
        $this->assertSame(1, DB::table('netflow_records')->where('tenant_id', $t1)->count());
        $this->assertSame(1, DB::table('netflow_records')->where('tenant_id', $t2)->count());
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
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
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
}
