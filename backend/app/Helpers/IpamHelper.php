<?php

declare(strict_types=1);

/**
 * P0-3: IPAM Helper Functions
 *
 * Global helper functions for CIDR calculation, IPv6 delegation,
 * conflict detection, and available IP enumeration.
 * These functions are auto-loaded via composer.json files section.
 */

use App\Models\IpAssignmentHistory;
use App\Models\IpPool;
use App\Models\Subscriber;
use App\Services\Ipam\IpamService;
use Illuminate\Support\Facades\DB;

/**
 * Calculate CIDR network details for IPv4 subnets.
 *
 * @param  string  $cidr  IPv4 CIDR notation (e.g., "10.0.0.0/24")
 * @return array Network details including first/last usable, total IPs, gateway, broadcast
 */
function ipam_cidr_calc(string $cidr): array
{
    [$ip, $mask] = explode('/', $cidr);
    $maskInt = (int) $mask;

    if ($maskInt < 8 || $maskInt > 30) {
        throw new InvalidArgumentException("Invalid CIDR mask: {$maskInt}. Must be between /8 and /30 for IPv4.");
    }

    $ipLong = ip2long($ip);
    if ($ipLong === false) {
        throw new InvalidArgumentException("Invalid IP address: {$ip}");
    }

    $networkLong = $ipLong & (~((1 << (32 - $maskInt)) - 1));
    $broadcastLong = $networkLong | ((1 << (32 - $maskInt)) - 1);
    $firstUsableLong = $networkLong + 1;
    $lastUsableLong = $broadcastLong - 1;
    $totalIps = (1 << (32 - $maskInt)) - 2;

    // Default gateway is first usable IP
    $gatewayLong = $firstUsableLong;

    return [
        'network' => [
            'cidr' => $cidr,
            'first_usable' => long2ip($firstUsableLong),
            'last_usable' => long2ip($lastUsableLong),
            'total_ips' => max(0, $totalIps),
            'gateway' => long2ip($gatewayLong),
            'broadcast' => long2ip($broadcastLong),
            'network_address' => long2ip($networkLong),
        ],
        'total_ips' => max(0, $totalIps),
        'first_usable' => long2ip($firstUsableLong),
        'last_usable' => long2ip($lastUsableLong),
        'gateway' => long2ip($gatewayLong),
    ];
}

/**
 * Allocate IPv6 delegated prefix from parent pool.
 *
 * @param  string  $parentPrefix  Parent IPv6 prefix (e.g., "2001:db8::/48")
 * @param  int  $subscriberIndex  Subscriber index for allocation
 * @return array Allocation details
 */
function ipam_allocate_ipv6(string $parentPrefix, int $subscriberIndex = 1): array
{
    $service = app(IpamService::class);
    $delegatedPrefix = $service->allocateIpv6DelegatedPrefix($parentPrefix, $subscriberIndex);

    return [
        'parent_prefix' => $parentPrefix,
        'subscriber_index' => $subscriberIndex,
        'delegated_prefix' => $delegatedPrefix,
        'prefix_length' => 64,
    ];
}

/**
 * Get available IPs in a given CIDR range (for static IP dropdown).
 *
 * @param  string  $cidr  IPv4 CIDR notation
 * @return array List of available IPs as key-value pairs
 */
function ipam_get_available_ips(string $cidr): array
{
    $calc = ipam_cidr_calc($cidr);
    $firstUsable = $calc['network']['first_usable'];
    $lastUsable = $calc['network']['last_usable'];

    $startLong = ip2long($firstUsable);
    $endLong = ip2long($lastUsable);

    if ($startLong === false || $endLong === false) {
        return [];
    }

    $options = [];
    // Limit to first 254 IPs to avoid huge dropdowns
    $limit = min(254, $endLong - $startLong + 1);

    for ($i = 0; $i < $limit; $i++) {
        $candidate = long2ip($startLong + $i);
        $options[$candidate] = $candidate;
    }

    return $options;
}

/**
 * Check if an IP address has a conflict (already allocated).
 *
 * @param  string  $ip  IP address to check
 * @param  int|null  $tenantId  Optional tenant ID to scope the check
 * @return array Conflict detection result
 */
function ipam_check_conflict(string $ip, ?int $tenantId = null): array
{
    $ipModel = IpAssignmentHistory::query();

    if ($tenantId !== null) {
        $ipModel->where('tenant_id', $tenantId);
    }

    $alreadyAllocated = $ipModel->withoutGlobalScopes()
        ->where('framed_ip', $ip)
        ->where('status', 'allocated')
        ->whereNull('released_at')
        ->first();

    if ($alreadyAllocated) {
        $subscriber = Subscriber::withoutGlobalScopes()
            ->where('subscriber_id', $alreadyAllocated->subscriber_id)
            ->first();

        return [
            'has_conflict' => true,
            'message' => 'IP address is already allocated '.
                '('.($subscriber ? $subscriber->username : 'Unknown subscriber').')',
            'conflict_ip' => $ip,
            'allocated_to' => $subscriber ? $subscriber->username : 'Unknown',
            'allocated_at' => $alreadyAllocated->assigned_at?->toIso8601String(),
        ];
    }

    // Also check ip_allocations table for pool allocations
    $poolAllocation = DB::table('ip_allocations')
        ->where('ip_address', $ip)
        ->where('status', 'allocated')
        ->first();

    if ($poolAllocation) {
        return [
            'has_conflict' => true,
            'message' => 'IP address is already allocated in pool '.($poolAllocation->ip_pool_id ?? null),
            'conflict_ip' => $ip,
            'pool_id' => $poolAllocation->ip_pool_id ?? null,
        ];
    }

    return [
        'has_conflict' => false,
        'message' => 'No conflict detected - IP is available',
        'conflict_ip' => $ip,
    ];
}

/**
 * Get comprehensive pool statistics for dashboard.
 *
 * @return array Pool utilization statistics
 */
function ipam_pool_statistics(int $tenantId): array
{
    $pools = IpPool::where('tenant_id', $tenantId)->get();

    $totalPools = $pools->count();
    $totalIps = $pools->sum('total_ips');
    $totalAllocated = $pools->sum('allocated_ips');
    $totalAvailable = max(0, $totalIps - $totalAllocated);
    $avgUtilization = $totalIps > 0 ? round(($totalAllocated / $totalIps) * 100, 2) : 0;

    $poolDetails = $pools->map(function ($pool) {
        $utilization = $pool->total_ips > 0
            ? round(($pool->allocated_ips / $pool->total_ips) * 100, 2)
            : 0;

        return [
            'id' => $pool->id,
            'pool_name' => $pool->pool_name,
            'subnet_cidr' => $pool->subnet_cidr,
            'total_ips' => $pool->total_ips,
            'allocated_ips' => $pool->allocated_ips,
            'available_ips' => max(0, $pool->total_ips - $pool->allocated_ips),
            'utilization' => $utilization,
            'status' => $pool->status,
        ];
    })->toArray();

    return [
        'summary' => [
            'total_pools' => $totalPools,
            'total_ips' => $totalIps,
            'total_allocated' => $totalAllocated,
            'total_available' => $totalAvailable,
            'avg_utilization' => $avgUtilization,
        ],
        'pools' => $poolDetails,
    ];
}

/**
 * Validate if a subnet overlaps with existing pools in the same tenant.
 *
 * @param  int|null  $excludePoolId  Pool ID to exclude from check (for edits)
 * @return array Overlap check result
 */
function ipam_check_subnet_overlap(string $cidr, int $tenantId, ?int $excludePoolId = null): array
{
    $calc = ipam_cidr_calc($cidr);
    $networkStart = ip2long($calc['network']['network_address']);
    $networkEnd = ip2long($calc['network']['broadcast']);

    $query = IpPool::where('tenant_id', $tenantId);

    if ($excludePoolId !== null) {
        $query->where('id', '!=', $excludePoolId);
    }

    $existingPools = $query->get();

    foreach ($existingPools as $pool) {
        $existingStart = ip2long((string) $pool->range_start);
        $existingEnd = ip2long((string) $pool->range_end);

        // Check for overlap: ranges overlap if start1 <= end2 AND start2 <= end1
        if ($networkStart <= $existingEnd && $existingStart <= $networkEnd) {
            return [
                'has_overlap' => true,
                'message' => "Subnet {$cidr} overlaps with existing pool {$pool->pool_name} ({$pool->range_start} - {$pool->range_end})",
                'overlapping_pool' => $pool->pool_name,
            ];
        }
    }

    return [
        'has_overlap' => false,
        'message' => 'No subnet overlap detected',
    ];
}
