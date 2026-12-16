<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9: Multi-Region Query Scope
 *
 * Enforces region scoping on queries for models that have a `region_id`
 * column. When a tenant context has a region_id, queries are scoped to that
 * region. SuperAdmin with no region filter gets global (cross-region)
 * visibility.
 */
class RegionScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);

        // SuperAdmin with no specific tenant/region filter has global visibility.
        if ($context->isSuperAdmin() && $context->getTenantId() === null) {
            return;
        }

        $table = $model->getTable();

        // Only apply region scoping to models that actually have a region_id column.
        if (! Schema::hasColumn($table, 'region_id')) {
            return;
        }

        $regionId = $context->getRegionId();

        if ($regionId !== null) {
            $builder->where($model->qualifyColumn('region_id'), '=', $regionId);
        }
    }
}
