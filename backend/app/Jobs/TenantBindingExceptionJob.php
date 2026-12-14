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
 * Test job that throws an exception to verify finally cleanup.
 * Used by RedisQueueTenantLifecycleTest to verify context is reset even on exception.
 */
class TenantBindingExceptionJob implements ShouldQueue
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
        // The callback throws RuntimeException to test finally cleanup
        $this->withTenantContext(function () use ($ctx) {
            // Context should be bound during execution
            if ($ctx->getTenantId() !== $this->tenantId) {
                throw new RuntimeException('TenantContext not bound correctly during job execution');
            }

            // Throw exception to test finally cleanup
            throw new RuntimeException('Intentional test exception');
        });
    }
}
