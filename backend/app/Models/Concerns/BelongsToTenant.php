<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Services\Tenant\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 6: Multi-Tenant Write Isolation Concern.
 *
 * Automatically populates `tenant_id` on model `creating` events from the active
 * TenantContext whenever the attribute is not explicitly supplied, while preventing
 * non-SuperAdmin actors from spoofing another tenant's `tenant_id`.
 *
 * Resolution rules:
 *  - `tenant_id` explicitly supplied:
 *      * SuperAdmin: any value accepted (system / SuperAdmin override preserved).
 *      * non-SuperAdmin: must equal the active context tenant_id, otherwise an
 *        AuthorizationException is thrown (cross-tenant spoof blocked).
 *  - `tenant_id` not supplied:
 *      * context tenant_id present: auto-assigned from TenantContext.
 *      * SuperAdmin with null tenant_id (global view): left as-is (system override).
 *      * no context / null tenant_id and not SuperAdmin: fail closed (exception).
 *
 * Apply this trait to every tenant-owned model alongside TenantScope (read isolation).
 * TenantScope continues to guard reads; this trait guards writes.
 */
trait BelongsToTenant
{
    protected static function bootBelongsToTenant(): void
    {
        static::creating(function (Model $model): void {
            static::resolveTenantId($model);
        });
    }

    protected static function resolveTenantId(Model $model): void
    {
        $context = app(TenantContext::class);

        $isSuperAdmin = $context->isSuperAdmin();
        $contextTenantId = $context->getTenantId();

        $attributes = $model->getAttributes();
        $explicitlySupplied = array_key_exists('tenant_id', $attributes);
        $suppliedValue = $explicitlySupplied ? $attributes['tenant_id'] : null;
        $suppliedValue = $suppliedValue === null ? null : (int) $suppliedValue;

        // 1. Explicit tenant_id supplied.
        if ($explicitlySupplied && $suppliedValue !== null) {
            if ($isSuperAdmin) {
                // SuperAdmin override preserved: any tenant_id (or system scope) allowed.
                return;
            }

            // Non-SuperAdmin: anti-spoof — must match the active context tenant.
            if ($contextTenantId === null || (int) $contextTenantId !== $suppliedValue) {
                throw new AuthorizationException(
                    'Cross-tenant tenant_id assignment is restricted to SuperAdmin.'
                );
            }

            return;
        }

        // 2. tenant_id not explicitly supplied.
        if ($contextTenantId !== null) {
            $model->tenant_id = (int) $contextTenantId;

            return;
        }

        // 3. No tenant in context.
        if ($isSuperAdmin) {
            // SuperAdmin global/system override: leave tenant_id as-is (may be null).
            return;
        }

        // Fail closed: no tenant context and the actor is not SuperAdmin.
        throw new AuthorizationException(
            'Cannot create a tenant-owned record without an active tenant context.'
        );
    }
}
