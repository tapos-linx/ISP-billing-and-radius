<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Tenant\TenantContext;
use App\Traits\InteractsWithTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

/**
 * Test job for successful tenant context binding.
 * Used by RedisQueueTenantLifecycleTest to verify context is bound and reset.
 */
class TenantBindingSuccessJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use InteractsWithTenant;
    use Queueable;
    use SerializesModels;

    public function __construct(public int $tenantId) {}

    public function handle(): void
    {
        $ctx = app(TenantContext::class);

        // Use withTenantContext to ensure cleanup via finally
        $this->withTenantContext(function () use ($ctx) {
            // Context should be bound during execution
            if ($ctx->getTenantId() !== $this->tenantId) {
                throw new RuntimeException('TenantContext not bound correctly during job execution');
            }

            // Simulate some work
            usleep(10000); // 10ms instead of 1s to keep tests fast
        });
    }
}
