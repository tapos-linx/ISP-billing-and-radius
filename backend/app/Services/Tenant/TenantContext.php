<?php

declare(strict_types=1);

namespace App\Services\Tenant;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase 6: Thread-Safe & Request-Scoped Tenant Context
 * Holds the current active tenant boundary for the request lifecycle.
 */
class TenantContext
{
    private ?int $tenantId = null;

    private ?int $regionId = null;

    private bool $isSuperAdmin = false;

    public function setTenantId(?int $tenantId): void
    {
        $this->tenantId = $tenantId;
        $this->syncCurrentTenantId();
    }

    public function getTenantId(): ?int
    {
        return $this->tenantId;
    }

    public function setRegionId(?int $regionId): void
    {
        $this->regionId = $regionId;
    }

    public function getRegionId(): ?int
    {
        return $this->regionId;
    }

    /**
     * Sync the PostgreSQL app.current_tenant_id GUC with the current tenant context.
     *
     * On pgsql only: sets the session-level configuration parameter
     * app.current_tenant_id to the current tenant ID, or clears it when
     * context is null. The RLS policy uses
     * current_setting('app.current_tenant_id', true) to enforce tenant
     * scoping on core tenant tables.
     *
     * This method is idempotent and safe to call from setTenantId(),
     * setFromUser(), and reset(). It does nothing when the pgsql driver
     * is not in use.
     */
    private function syncCurrentTenantId(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver !== 'pgsql') {
            return;
        }

        $tenantId = $this->tenantId;

        if ($tenantId !== null) {
            DB::statement(
                "SET app.current_tenant_id = {$tenantId}"
            );
        } else {
            // Clear the setting when tenant context is null.
            DB::statement(
                "SET app.current_tenant_id = ''"
            );
        }
    }

    public function setSuperAdmin(bool $isSuperAdmin): void
    {
        $this->isSuperAdmin = $isSuperAdmin;
    }

    public function isSuperAdmin(): bool
    {
        return $this->isSuperAdmin;
    }

    /**
     * Initialize context from an authenticated User model.
     */
    public function setFromUser(?User $user, ?int $overrideTenantId = null): void
    {
        if ($user === null) {
            $this->tenantId = null;
            $this->isSuperAdmin = false;
            $this->syncCurrentTenantId();

            return;
        }

        $this->isSuperAdmin = ($user->role === 'SuperAdmin');

        // SuperAdmin can explicitly impersonate or filter by a specific tenant
        if ($this->isSuperAdmin && $overrideTenantId !== null) {
            $this->tenantId = $overrideTenantId;
        } elseif ($this->isSuperAdmin) {
            // Unrestricted global access
            $this->tenantId = null;
        } else {
            // Strictly pinned to the user's tenant
            $this->tenantId = (int) $user->tenant_id;
        }

        $this->syncCurrentTenantId();
    }

    /**
     * Clear context (useful for testing and reset).
     */
    public function reset(): void
    {
        $this->tenantId = null;
        $this->isSuperAdmin = false;

        try {
            $this->syncCurrentTenantId();
        } catch (QueryException $e) {
            if ($e->getCode() !== '25P02') {
                throw $e;
            }
        }
    }
}
