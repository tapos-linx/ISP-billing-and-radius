<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Services\Tenant\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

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
 *      * non-SuperAdmin authenticated user with active TenantContext:
 *        must equal the context tenant_id, otherwise an
 *        AuthorizationException is thrown (cross-tenant spoof blocked).
 *      * non-SuperAdmin without active TenantContext or with no authenticated user:
 *        tenant_id is accepted (allows unauthenticated CLI/seeder/factory creation).
 *  - `tenant_id` not supplied:
 *      * active TenantContext present: auto-assigned from TenantContext.
 *      * SuperAdmin with null tenant_id (global view): left as-is (system override).
 *      * no context / null tenant_id and not SuperAdmin, but no authenticated user:
 *        allow creation (unauthenticated CLI/seeder/factory).
 *      * no context / null tenant_id and authenticated non-SuperAdmin:
 *        fail closed (exception).
 *
 * Apply this trait to every tenant-owned model alongside TenantScope (read isolation).
 * TenantScope continues to guard reads; this trait guards writes.
 *
 * @property int|null $tenant_id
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

        // Check if there's an authenticated non-SuperAdmin user.
        $authenticatedUser = Auth::check() && ! $isSuperAdmin;
        $user = Auth::user();

        // 1. Explicit tenant_id supplied.
        if ($explicitlySupplied && $suppliedValue !== null) {
            if ($isSuperAdmin) {
                // SuperAdmin override preserved: any tenant_id (or system scope) allowed.
                return;
            }

            // non-SuperAdmin authenticated user with active TenantContext:
            // must match the context tenant_id, otherwise cross-tenant spoof blocked.
            if ($authenticatedUser && $contextTenantId !== null && (int) $contextTenantId !== $suppliedValue) {
                throw new AuthorizationException(
                    'Cross-tenant tenant_id assignment is restricted to SuperAdmin.'
                );
            }

            // All other cases: non-authenticated user, or matching context, or no context -> allow.
            return;
        }

        // 2. tenant_id not explicitly supplied.
        if ($contextTenantId !== null) {
            // Active TenantContext present: auto-assign from TenantContext.
            $model->fill(['tenant_id' => (int) $contextTenantId]);

            return;
        }

        // 3. No tenant in context.
        if ($isSuperAdmin) {
            // SuperAdmin global/system override: leave tenant_id as-is (may be null).
            return;
        }

        // Check if there's an authenticated non-SuperAdmin user without context.
        if ($authenticatedUser) {
            // Fail closed: authenticated non-SuperAdmin without tenant context.
            throw new AuthorizationException(
                'Cannot create a tenant-owned record without an active tenant context.'
            );
        }

        // No authenticated user (CLI/seeder/factory): allow creation without tenant context.
        // The tenant_id will remain null or be set later by other means.

    }
}
