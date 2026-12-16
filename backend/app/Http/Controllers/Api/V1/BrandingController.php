<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\BrandingRequest;
use App\Services\Branding\BrandingService;
use Illuminate\Http\JsonResponse;

/**
 * Phase 7: White-label Branding Controller
 *
 * Manages per-tenant white-label branding configuration.
 */
class BrandingController extends Controller
{
    protected BrandingService $brandingService;

    public function __construct(BrandingService $brandingService)
    {
        $this->brandingService = $brandingService;
    }

    /**
     * Get branding configuration for the current tenant.
     */
    public function show(): JsonResponse
    {
        $branding = $this->brandingService->getBranding();

        if (! $branding) {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => 'Branding not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $branding->toBrandingArray(),
            'error' => null,
        ], 200);
    }

    /**
     * Create or update branding configuration for the current tenant.
     */
    public function update(BrandingRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $branding = $this->brandingService->updateBranding($validated);

        return response()->json([
            'success' => true,
            'data' => $branding->toBrandingArray(),
            'error' => null,
        ], 200);
    }
}
