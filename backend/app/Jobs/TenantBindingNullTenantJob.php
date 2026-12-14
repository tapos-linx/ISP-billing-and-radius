<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Tenant\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

/**
 * Test job with null tenant context (simulates non-tenant job).
 * Used by RedisQueueTenantLifecycleTest to verify context remains null for non-tenant jobs.
 */
class TenantBindingNullTenantJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function handle(): void
    {
        $ctx = app(TenantContext::class);

        // This should remain null (no tenant binding for non-tenant jobs)
        if ($ctx->getTenantId() !== null) {
            throw new RuntimeException('TenantContext should be null for non-tenant jobs, got: '.$ctx->getTenantId());
        }
    }
}
