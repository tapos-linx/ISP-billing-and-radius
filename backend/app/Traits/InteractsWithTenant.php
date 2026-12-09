<?php

declare(strict_types=1);

namespace App\Traits;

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
    protected int $tenantId;

    /**
     * Bind the tenant context for the current job/command execution.
     * Must be called at the start of handle() method.
     */
    protected function bindTenantContext(): void
    {
        $ctx = app(TenantContext::class);
        $ctx->setTenantId($this->tenantId);
        $ctx->setSuperAdmin(false);
    }

    /**
     * Get the tenant ID for this job/command.
     */
    protected function getTenantId(): int
    {
        return $this->tenantId;
    }
}
