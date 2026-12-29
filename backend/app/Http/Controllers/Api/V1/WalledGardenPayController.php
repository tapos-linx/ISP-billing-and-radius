<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Billing\WalledGardenPayService;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SPEC-02: Tenant-scoped read-only self-service pay summary for walled-garden subscribers.
 */
final class WalledGardenPayController extends Controller
{
    public function __construct(
        private readonly WalledGardenPayService $payService,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        $tenantId = app(TenantContext::class)->getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            return response()->json(['message' => 'Tenant context is required.'], 403);
        }

        $username = trim((string) $request->query('username', ''));
        if ($username === '') {
            return response()->json(['message' => 'Query parameter username is required.'], 422);
        }

        try {
            $summary = $this->payService->getSummary($tenantId, $username);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Subscriber not found.'], 404);
        }

        return response()->json($summary);
    }
}
