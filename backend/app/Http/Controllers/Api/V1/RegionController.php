<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Region;
use Illuminate\Http\JsonResponse;

/**
 * Phase 9: Multi-region Visibility Controller
 *
 * Manages regions and provides region-scoped visibility for tenants.
 */
class RegionController extends Controller
{
    /**
     * List all active regions.
     */
    public function index(): JsonResponse
    {
        $regions = Region::active()->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'data' => $regions->map(function ($r) {
                return [
                    'id' => $r->id,
                    'name' => $r->name,
                    'code' => $r->code,
                    'timezone' => $r->timezone,
                    'country_code' => $r->country_code,
                    'label' => $r->label,
                ];
            }),
            'error' => null,
        ], 200);
    }

    /**
     * Show a specific region.
     */
    public function show(string $code): JsonResponse
    {
        $region = Region::where('code', $code)->first();

        if (! $region) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Region not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $region->id,
                'name' => $region->name,
                'code' => $region->code,
                'timezone' => $region->timezone,
                'country_code' => $region->country_code,
                'label' => $region->label,
            ],
            'error' => null,
        ], 200);
    }
}
