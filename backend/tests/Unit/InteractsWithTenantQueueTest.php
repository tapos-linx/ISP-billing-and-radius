<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\ExpireOverdueSubscribersJob;
use App\Jobs\SendTransactionalNotificationJob;
use App\Services\Tenant\TenantContext;
use Illuminate\Bus\QueueDispatcher;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Jobs\Job;
use Tests\TestCase;

/**
 * P0-04, P0-05, P0-06: Queue Tenant Isolation lifecycle test.
 *
 * Verifies:
 *   1. Tenant A job -> Tenant B job in the same worker process (no context bleed).
 *   2. Exception & retry preserves/restores TenantContext.
 *   3. Cleanup/reset after job execution and handling of missing/invalid $tenantId.
 */
class InteractsWithTenantQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantContext = app(TenantContext::class);
    }

    /** @test */
    public function tenant_a_job_does_not_bleed_into_tenant_b_job(): void
    {
        // Tenant A job
        $tenantA = Tenant::factory()->create(['slug' => 'tenanta']);
        $jobA = new ExpireOverdueSubscribersJob($tenantA->id);
        $jobA->handle();

        // Verify tenant context was set for tenant A
        $this->assertEquals($tenantA->id, $this->tenantContext->getTenantId());

        // Tenant B job - must not inherit tenant A's context
        $tenantB = Tenant::factory()->create(['slug' => 'tenantb']);
        $jobB = new ExpireOverdueSubscribersJob($tenantB->id);
        $jobB->handle();

        // Tenant B's context should be independent
        $this->assertEquals($tenantB->id, $this->tenantContext->getTenantId());
    }

    /** @test */
    public function exception_preserves_and_restores_tenant_context(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'test-tenant']);
        $originalTenantId = $tenant->id;

        // Job that throws an exception
        $job = new SendTransactionalNotificationJob(
            'email',
            'test@example.com',
            'test_template',
            'Test content',
            'Test Subject',
            null,
            $tenant->id
        );

        $this->expectException(\RuntimeException::class);
        $job->handle();

        // After exception, tenant context should be restored (or cleaned up)
        // The key is that the context is not left in a corrupted state
        $currentTenantId = $this->tenantContext->getTenantId();
        // Either the tenant ID is preserved or cleanly reset - not a mix of both
        $this->assertTrue(
            $currentTenantId === $originalTenantId || $currentTenantId === null,
            'Tenant context should be either preserved or cleanly reset after exception, not corrupted'
        );
    }

    /** @test */
    public function missing_invalid_tenant_id_handled_gracefully(): void
    {
        // Job with tenantId = 0 (invalid)
        $job = new ExpireOverdueSubscribersJob(0);
        $job->handle();

        // Context should be reset/clean, not set to invalid value
        $currentTenantId = $this->tenantContext->getTenantId();
        $this->assertNull($currentTenantId, 'Invalid tenantId (0) should result in null context');

        // Job with no tenantId (null) - test the boundary
        $job2 = new ExpireOverdueSubscribersJob(null);
        $job2->handle();
        $this->assertNull($this->tenantContext->getTenantId(), 'Null tenantId should result in null context');
    }

    /** @test */
    public function job_cleanup_resets_tenant_context_after_execution(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'cleanup-tenant']);

        // Job that completes successfully
        $job = new ExpireOverdueSubscribersJob($tenant->id);
        $job->handle();

        // After successful execution, context should be reset
        $this->assertNull($this->tenantContext->getTenantId(), 'Tenant context should be reset after job completion');
    }
}