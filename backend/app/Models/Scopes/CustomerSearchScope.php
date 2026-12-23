<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Phase 7: Multi-Field Customer Search Scope
 *
 * Provides search capabilities for subscribers across multiple fields:
 * - IP address (framedipaddress, NAS IP)
 * - MAC address
 * - ONU serial number
 * - OLT ID
 * - Geo location (zone, subzone, branch, distribution box)
 *
 * @version 1.0
 */
class CustomerSearchScope implements Scope
{
    /**
     * Apply the scope to a given Eloquent query builder.
     *
     * @param  Builder  $builder  The query builder
     * @param  Model  $model  The model name
     */
    public function apply(Builder $builder, Model $model): void
    {
        // Base tenant scoping is handled by TenantScope
        // This scope adds search-specific WHERE clauses
    }

    /**
     * Search subscribers by multiple fields.
     *
     * @param  Builder  $query  The query builder
     * @param  array  $params  Search parameters
     * @return Builder The modified query builder
     */
    public static function search(Builder $query, array $params): Builder
    {
        $query = clone $query;

        // Search by IP address (framedipaddress or NAS IP)
        if ($params['ip_address'] ?? false) {
            $query->where(function ($q) use ($params) {
                $q->where('framedipaddress', $params['ip_address'])
                    ->orWhere('nas_ip', $params['ip_address']);
            });
        }

        // Search by MAC address
        if ($params['mac_address'] ?? false) {
            $query->where('mac_address', $params['mac_address']);
        }

        // Search by ONU serial number
        if ($params['onu_serial'] ?? false) {
            $query->where('onu_serial', $params['onu_serial']);
        }

        // Search by OLT ID
        if ($params['olt_id'] ?? false) {
            $query->whereHas('olt', function ($q) use ($params) {
                $q->where('olt_id', $params['olt_id']);
            });
        }

        // Search by geo location (zone, subzone, branch)
        if ($params['zone_id'] ?? false) {
            $query->where('zone_id', $params['zone_id']);
        }

        if ($params['subzone_id'] ?? false) {
            $query->where('subzone_id', $params['subzone_id']);
        }

        if ($params['branch_id'] ?? false) {
            $query->where('branch_id', $params['branch_id']);
        }

        // Search by subscriber ID or username (fuzzy match)
        if ($params['username'] ?? false) {
            $query->where('username', 'like', '%'.$params['username'].'%');
        }

        return $query;
    }

    /**
     Build a geo-location filter for a subscriber.
     *
     * @param  Builder  $query  The query builder
     * @param  string  $locationLevel  The level (zone, subzone, branch, box)
     * @param  int|string  $locationId  The location ID
     * @return Builder The modified query builder
     */
    public static function byLocation(Builder $query, string $locationLevel, $locationId): Builder
    {
        return match ($locationLevel) {
            'zone' => $query->where('zone_id', $locationId),
            'subzone' => $query->where('subzone_id', $locationId),
            'branch' => $query->where('branch_id', $locationId),
            'box' => $query->where('box_id', $locationId),
            default => $query,
        };
    }
}
