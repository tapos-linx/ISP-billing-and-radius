<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Services\Tenant\TenantContext;
use InvalidArgumentException;

/**
 * Binds tenant context for queue job execution with guaranteed cleanup.
 *
 * Validates $job->tenantId (must be positive int), binds TenantContext,
 * runs the job, and in finally ALWAYS clears/resets TenantContext.
 *
 * Laravel invokes queue job middleware with the job instance itself
 * (Illuminate\Queue\CallQueuedHandler::dispatchThroughMiddleware() sends the
 * command through the pipeline), so the first argument is the job object, not
 * an Illuminate\Contracts\Queue\Job. Typing it as a Queue Job makes every job
 * that declares this middleware fail with a TypeError before its body runs.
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
    public function __invoke(mixed $job, \Closure $next): mixed
    {
        // Validate tenantId must be a positive integer
        if (! is_object($job) || ! isset($job->tenantId) || (int) $job->tenantId <= 0) {
            throw new InvalidArgumentException(
                'tenantId must be a positive integer'
            );
        }

        $tenantId = (int) $job->tenantId;

        $ctx = app(TenantContext::class);
        $ctx->setTenantId($tenantId);
        $ctx->setSuperAdmin(false);

        try {
            return $next($job);
        } finally {
            $ctx->reset();
        }
    }
}
