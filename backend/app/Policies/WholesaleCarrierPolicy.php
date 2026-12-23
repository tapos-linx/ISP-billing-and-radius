<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\WholesaleCarrier;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;

/**
 * Phase P1-11: Authorization policy for the WholesaleCarrier model.
 *
 * Tenant-scoped, fail-closed. Uses RbacService (never $user->can()).
 * Enforces tenant isolation via TenantContext methods:
 *   setTenantId(), getTenantId(), isSuperAdmin().
 */
class WholesaleCarrierPolicy
{
    private function rbac(): RbacService
    {
        return app(RbacService::class);
    }

    public function viewAny(User $user): bool
    {
        return $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    public function create(User $user): bool
    {
        return $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }

    public function view(User $user, WholesaleCarrier $record): bool
    {
        // Fail closed: only SuperAdmin can view any carrier, and only within
        // their assigned tenant boundary.
        if (! $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)) {
            return false;
        }

        // SuperAdmin may be pinned to a specific tenant via TenantContext
        $tenantContext = app(TenantContext::class);
        $userTenantId = $tenantContext->getTenantId();

        // If the user is scoped to a tenant, the carrier must belong to that tenant
        if ($userTenantId !== null && (int) $record->tenant_id !== (int) $userTenantId) {
            return false;
        }

        return true;
    }

    public function update(User $user, WholesaleCarrier $record): bool
    {
        // Fail closed: only SuperAdmin can update carriers
        if (! $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)) {
            return false;
        }

        // Tenant boundary check: a tenant-scoped SuperAdmin may only update
        // carriers within their tenant
        $tenantContext = app(TenantContext::class);
        $userTenantId = $tenantContext->getTenantId();

        if ($userTenantId !== null && (int) $record->tenant_id !== (int) $userTenantId) {
            return false;
        }

        return true;
    }

    public function delete(User $user, WholesaleCarrier $record): bool
    {
        // Fail closed: only SuperAdmin can delete carriers
        if (! $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN)) {
            return false;
        }

        // Tenant boundary check
        $tenantContext = app(TenantContext::class);
        $userTenantId = $tenantContext->getTenantId();

        if ($userTenantId !== null && (int) $record->tenant_id !== (int) $userTenantId) {
            return false;
        }

        return true;
    }

    public function deleteAny(User $user): bool
    {
        // Fail closed: only SuperAdmin can delete any carrier
        return $this->rbac()->hasRole($user, RbacService::ROLE_SUPER_ADMIN);
    }
}
