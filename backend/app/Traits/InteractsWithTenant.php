<?php

declare(strict_types=1);

namespace App\Traits;

use App\Jobs\Middleware\BindTenantContextMiddleware;
use App\Services\Tenant\TenantContext;

/**
 * Trait for queue jobs and console commands to bind tenant context.
 *
 * Usage:
 *   - In job constructor: accept $tenantId parameter
 *   - In job handle(): call $this->bindTenantContext()
 *   - Dispatcher must pass tenantId: SomeJob::dispatch($data, $tenantId)
 */
trait InteractsWithTenant
{
    /**
     * Bind the tenant context for the current job/command execution.
     * Must be called at the start of handle() method.
     * Reads $tenantId from the composing class (e.g. job constructor parameter).
     */
    protected function bindTenantContext(): void
    {
        $ctx = app(TenantContext::class);
        $ctx->setTenantId($this->tenantId);
        $ctx->setSuperAdmin(false);
    }

    /**
     * Get the tenant ID for this job/command.
     * Reads $tenantId from the composing class (e.g. job constructor parameter).
     */
    protected function getTenantId(): int
    {
        return $this->tenantId;
    }

    /**
     * Return middleware configuration for this trait.
     * Used by framework to attach tenant context binding middleware.
     */
    public function middleware(): array
    {
        return [BindTenantContextMiddleware::class];
    }

    /**
     * Execute a callback with tenant context binding and guaranteed cleanup.
     * Validates tenantId is a positive integer, binds TenantContext,
     * runs the callback, and in finally ALWAYS clears/resets TenantContext.
     *
     * This ensures context is never leaked between jobs, even when exceptions occur.
     *
     * @throws \InvalidArgumentException if tenantId is missing or not a positive integer
     */
    public function withTenantContext(\Closure $callback): void
    {
        // Validate tenantId must be a positive integer
        if (! isset($this->tenantId) || $this->tenantId <= 0) {
            throw new \InvalidArgumentException(
                'tenantId must be a positive integer'
            );
        }

        $ctx = app(TenantContext::class);
        $ctx->setTenantId($this->tenantId);
        $ctx->setSuperAdmin(false);

        try {
            $callback();
        } finally {
            $ctx->reset();
        }
    }
}
