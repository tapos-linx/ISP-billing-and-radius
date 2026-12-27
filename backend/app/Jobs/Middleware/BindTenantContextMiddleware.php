<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Services\Tenant\TenantContext;
use Illuminate\Support\Facades\DB;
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
        $ctx = app(TenantContext::class);
        $connection = DB::connection();
        $level = $connection->transactionLevel();

        try {
            if (! is_object($job) || ! isset($job->tenantId) || (int) $job->tenantId <= 0) {
                throw new InvalidArgumentException('tenantId must be a positive integer');
            }

            $ctx->setRegionId(null);
            $ctx->setTenantId((int) $job->tenantId);
            $ctx->setSuperAdmin(false);

            return $next($job);
        } finally {
            try {
                // An aborted job transaction rejects GUC cleanup until rollback.
                if ($connection->transactionLevel() > $level) {
                    $connection->rollBack($level);
                }
            } finally {
                $ctx->setRegionId(null);
                $ctx->reset();
            }
        }
    }
}
