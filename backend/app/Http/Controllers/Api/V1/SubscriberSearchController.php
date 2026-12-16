<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SubscriberSearchRequest;
use App\Models\Subscriber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 7: Subscriber Search Controller
 *
 * Provides multi-field customer search endpoints.
 *
 * Supports searching by:
 * - IP address (framedipaddress, NAS IP)
 * - MAC address
 * - ONU serial number
 * - OLT ID
 * - Geo location (zone, subzone, branch)
 * - Username (fuzzy match)
 *
 * @version 1.0
 */
class SubscriberSearchController extends Controller
{
    /**
     * Display a listing of subscribers based on search criteria.
     *
     * @param  SubscriberSearchRequest  $request  The validated request
     */
    public function search(SubscriberSearchRequest $request): JsonResponse
    {
        $params = $request->validated();

        $query = Subscriber::search(null, $params);

        // Apply pagination
        $perPage = $request->input('per_page', 20);
        $perPage = min(max($perPage, 1), 200);
        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $paginator->items(),
            'meta' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'error' => null,
        ], 200);
    }

    /**
     * Search subscribers by geo location.
     *
     * @param  SubscriberSearchRequest  $request  The validated request
     * @param  string  $locationLevel  The location level (zone, subzone, branch, box)
     * @param  int|string  $locationId  The location ID
     */
    public function searchByLocation(SubscriberSearchRequest $request, string $locationLevel, $locationId): JsonResponse
    {
        $params = $request->validated();

        $query = Subscriber::query()->byLocation($locationLevel, $locationId);

        // Apply pagination
        $perPage = $request->input('per_page', 20);
        $perPage = min(max($perPage, 1), 200);
        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $paginator->items(),
            'meta' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'error' => null,
        ], 200);
    }

    /**
     * Get search suggestions (autocomplete).
     *
     * @param  SubscriberSearchRequest  $request  The validated request
     */
    public function suggestions(SubscriberSearchRequest $request): JsonResponse
    {
        $params = $request->validated();

        $query = Subscriber::query();

        if ($params['username'] ?? false) {
            $query->where('username', 'like', '%'.$params['username'].'%');
        }

        if ($params['mac_address'] ?? false) {
            $query->where('mac_address', $params['mac_address']);
        }

        if ($params['ip_address'] ?? false) {
            $query->where('framedipaddress', $params['ip_address']);
        }

        $results = $query->take(10)->get(['subscriber_id', 'username', 'mac_address', 'framedipaddress']);

        $suggestions = $results->map(fn ($r) => [
            'value' => $r->username ?? $r->framedipaddress ?? $r->mac_address ?? '',
            'label' => $r->username ?? $r->framedipaddress ?? $r->mac_address ?? '',
            'subscriber_id' => $r->subscriber_id,
            'type' => 'subscriber',
        ])->toArray();

        return response()->json([
            'success' => true,
            'data' => $suggestions,
            'error' => null,
        ], 200);
    }
}
