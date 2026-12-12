<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Services\Tenant\TenantContext;
use Illuminate\Queue\Jobs\Job;
use InvalidArgumentException;

/**
 * Binds tenant context for queue job execution with guaranteed cleanup.
 *
 * Validates $job->tenantId (must be positive int), binds TenantContext,
 * runs the job, and in finally ALWAYS clears/resets TenantContext.
 *
 * Usage in job handle():
 *   $this->withTenantContext(function () {
 *       // job logic
 *   });
 *
 * Or as a standalone middleware:
 *   (new BindTenantContextMiddleware())($job, $next);
 */
class BindTenantContextMiddleware
{
    public function __invoke(Job $job, \Closure $next): mixed
    {
        // Validate tenantId must be a positive integer
        if (! isset($job->tenantId) || $job->tenantId <= 0) {
            throw new InvalidArgumentException(
                'tenantId must be a positive integer'
            );
        }

        $ctx = app(TenantContext::class);
        $ctx->setTenantId($job->tenantId);
        $ctx->setSuperAdmin(false);

        try {
            return $next($job);
        } finally {
            $ctx->reset();
        }
    }
}
