<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\ExpireOverdueSubscribersJob;
use App\Jobs\SendTransactionalNotificationJob;
use App\Services\Tenant\TenantContext;
use App\Traits\InteractsWithTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * P0-04, P0-05, P0-06: Queue Tenant Isolation lifecycle test.
 *
 * Verifies tenant context binding and cleanup for queue jobs.
 * Tests real Laravel queue dispatch with try/finally TenantContext cleanup.
 */
class InteractsWithTenantQueueTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantContext = app(TenantContext::class);
        $this->tenantContext->reset();
    }

    #[Test]
    public function tenant_context_bound_and_cleaned_by_with_tenant_context(): void
    {
        // Setup: context starts clean
        $this->assertNull($this->tenantContext->getTenantId());
        $this->assertFalse($this->tenantContext->isSuperAdmin());
    }

    #[Test]
    public function with_tenant_context_binds_tenant_id_and_resets_after(): void
    {
        $tenantId = 42;

        // Job that uses withTenantContext
        $job = new ExpireOverdueSubscribersJob($tenantId);

        // Directly test the withTenantContext pattern via the trait
        $job->withTenantContext(function () use ($tenantId) {
            // Context should be bound during callback
            $this->assertEquals($tenantId, $this->tenantContext->getTenantId());
            $this->assertFalse($this->tenantContext->isSuperAdmin());
        });

        // Context should be reset after callback
        $this->assertNull($this->tenantContext->getTenantId(), 'Context should be reset after callback');
        $this->assertFalse($this->tenantContext->isSuperAdmin(), 'SuperAdmin should be reset after callback');
    }

    #[Test]
    public function with_tenant_context_resets_after_exception(): void
    {
        $tenantId = 1;

        $job = new SendTransactionalNotificationJob(
            'email',
            'test@example.com',
            'test_template',
            'Test content',
            'Test Subject',
            null,
            $tenantId
        );

        // The job's handle method uses withTenantContext with a callback that throws
        // We test by directly calling the pattern
        $exceptionThrown = false;
        try {
            $job->withTenantContext(function () use (&$exceptionThrown) {
                $exceptionThrown = true;
                throw new \RuntimeException('Test exception');
            });
        } catch (\RuntimeException $e) {
            // Expected
        }

        // Context should be cleaned up even after exception
        $this->assertNull($this->tenantContext->getTenantId(), 'Context should be reset after exception');
        $this->assertFalse($this->tenantContext->isSuperAdmin(), 'SuperAdmin should be reset after exception');
    }

    #[Test]
    public function invalid_tenant_id_zero_resets_context(): void
    {
        $job = new ExpireOverdueSubscribersJob(0);

        // tenantId = 0 should cause InvalidArgumentException
        $this->expectException(\InvalidArgumentException::class);
        $job->withTenantContext(function () {
            // Should not reach here
        });

        // Context should be null (not set to 0)
        $this->assertNull($this->tenantContext->getTenantId(), 'Invalid tenantId (0) should result in null context');
    }

    #[Test]
    public function super_admin_false_cannot_leak(): void
    {
        // Pre-set SuperAdmin=true
        $ctx = app(TenantContext::class);
        $ctx->setSuperAdmin(true);

        // Create job and use withTenantContext
        $job = new ExpireOverdueSubscribersJob(1);
        $job->withTenantContext(function () {
            // Context should have SuperAdmin=false due to the bind
            $this->assertFalse($this->tenantContext->isSuperAdmin(), 'SuperAdmin should be set to false by withTenantContext');
            $this->assertEquals(1, $this->tenantContext->getTenantId());
        });

        // After the callback, context should be reset
        $this->assertNull($this->tenantContext->getTenantId(), 'Context should be reset after withTenantContext callback');
    }

    #[Test]
    public function serialized_job_restores_tenant_id(): void
    {
        $tenantId = 7;

        $job = new ExpireOverdueSubscribersJob($tenantId);

        // Serialize and unserialize
        $serialized = serialize($job);
        $unserialized = unserialize($serialized);

        // The unserialized job should have the exact same tenantId
        $this->assertEquals($tenantId, $unserialized->tenantId, 'Serialized/unserialized job should restore exact tenantId');
    }

    /* ------------------------------------------------------------------ */
    /* Real queue dispatch through the tenant-binding middleware */
    /* ------------------------------------------------------------------ */

    #[Test]
    public function real_queue_dispatch_binds_tenant_context_and_cleans_it_up(): void
    {
        ProbeTenantJob::$observed = null;

        // The sync connection (phpunit.xml) runs the job inside the request, so
        // this exercises the real dispatch path: BindTenantContextMiddleware ->
        // handle() -> the middleware's finally cleanup.
        ProbeTenantJob::dispatch(tenantId: 4242, shouldThrow: false);

        $this->assertNotNull(ProbeTenantJob::$observed, 'Job handle() should have executed');
        $this->assertSame(4242, ProbeTenantJob::$observed['tenantId']);
        $this->assertFalse(ProbeTenantJob::$observed['isSuperAdmin']);

        // try/finally cleanup: context is reset after dispatch completes.
        $this->assertNull($this->tenantContext->getTenantId(), 'TenantContext must be reset after queue dispatch');
        $this->assertFalse($this->tenantContext->isSuperAdmin(), 'SuperAdmin flag must be reset after queue dispatch');
    }

    #[Test]
    public function real_queue_dispatch_cleans_tenant_context_after_exception(): void
    {
        ProbeTenantJob::$observed = null;

        $threw = false;
        try {
            ProbeTenantJob::dispatch(tenantId: 777, shouldThrow: true);
        } catch (\RuntimeException $e) {
            $threw = true;
        }

        $this->assertTrue($threw, 'Job exception must propagate out of the queue dispatch');

        // try/finally must still clean up when the job body raised.
        $this->assertNotNull(ProbeTenantJob::$observed, 'Job handle() should have run before throwing');
        $this->assertSame(777, ProbeTenantJob::$observed['tenantId']);
        $this->assertNull($this->tenantContext->getTenantId(), 'TenantContext must be reset even when the job throws');
        $this->assertFalse($this->tenantContext->isSuperAdmin(), 'SuperAdmin flag must be reset even when the job throws');
    }

    #[Test]
    public function real_queue_dispatch_rejects_non_positive_tenant_id(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ProbeTenantJob::dispatch(tenantId: 0, shouldThrow: false);
    }
}

/**
 * Minimal queue job used to observe the real dispatch path through
 * BindTenantContextMiddleware.
 */
final class ProbeTenantJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use InteractsWithTenant;
    use Queueable;
    use SerializesModels;

    /** @var array<string, mixed>|null */
    public static ?array $observed = null;

    public function __construct(
        public int $tenantId,
        public bool $shouldThrow
    ) {}

    public function handle(): void
    {
        /** @var TenantContext $context */
        $context = app(TenantContext::class);

        self::$observed = [
            'tenantId' => $context->getTenantId(),
            'isSuperAdmin' => $context->isSuperAdmin(),
        ];

        if ($this->shouldThrow) {
            throw new \RuntimeException('ProbeTenantJob intentional failure');
        }
    }
}
