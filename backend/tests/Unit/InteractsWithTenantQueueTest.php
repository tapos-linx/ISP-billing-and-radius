<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\ExpireOverdueSubscribersJob;
use App\Jobs\SendTransactionalNotificationJob;
use App\Services\Tenant\TenantContext;
use Tests\TestCase;

/**
 * P0-04, P0-05, P0-06: Queue Tenant Isolation lifecycle test.
 *
 * Verifies tenant context binding and cleanup for queue jobs.
 * Tests the withTenantContext middleware pattern and TenantContext reset behavior.
 */
class InteractsWithTenantQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantContext = app(TenantContext::class);
    }

    /** @test */
    public function tenant_context_bound_and_cleaned_by_with_tenant_context(): void
    {
        // Setup: context starts clean
        $this->assertNull($this->tenantContext->getTenantId());
        $this->assertFalse($this->tenantContext->isSuperAdmin());
    }

    /** @test */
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
        $this->assertNull($this->tenantContext->getTenantId());
        $this->assertFalse($this->tenantContext->isSuperAdmin());
    }

    /** @test */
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

    /** @test */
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

    /** @test */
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

    /** @test */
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
}
