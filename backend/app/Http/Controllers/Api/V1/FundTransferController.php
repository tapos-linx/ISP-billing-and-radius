<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\FundTransferResource;
use App\Models\FundTransfer;
use App\Services\Reseller\FundTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class FundTransferController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(protected FundTransferService $service) {}

    /**
     * Maker: Initiate a fund transfer (Menu #5: Reseller Fund Transfers).
     *
     * Expected input:
     *   - from_wallet_id: source reseller wallet
     *   - to_wallet_id: destination reseller wallet
     *   - amount_bdt: amount to transfer
     *   - reference_id: idempotency key (client-generated or server-generated)
     *   - description: optional description
     *
     * Maker-checker workflow:
     *   1. Maker submits transfer -> status: pending
     *   2. Checker reviews and approves/rejects
     *   3. On approval: funds debited/credited, ledger entries created
     */
    public function initiate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_wallet_id' => 'required|string',
            'to_wallet_id' => 'required|string|different:from_wallet_id',
            'amount_bdt' => 'required|numeric|min:1',
            'reference_id' => 'required|string|alpha_dash|unique:fund_transfers,reference_id',
            'description' => 'nullable|string',
        ]);

        $user = Auth::user();
        $tenantId = $this->resolveStrictTenantId($request, $request->query('tenant_id'));

        try {
            $transfer = $this->service->initiate(
                $validated['from_wallet_id'],
                $validated['to_wallet_id'],
                (float) $validated['amount_bdt'],
                $tenantId,
                (int) ($user->id ?? 0),
                $validated['reference_id'],
                $validated['description'] ?? 'Reseller fund transfer'
            );
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => str_contains($e->getMessage(), 'Insufficient funds')
                    ? 'Insufficient funds'
                    : $e->getMessage(),
                'error' => $e->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'status' => 'success',
            'data' => new FundTransferResource($transfer),
        ], Response::HTTP_CREATED);
    }

    /**
     * Checker: Approve a pending fund transfer.
     *
     * After approval, funds are automatically debited from source and credited to destination.
     */
    public function approve(Request $request, string $transferId): JsonResponse
    {
        $transfer = FundTransfer::withoutGlobalScopes()->where('id', (int) $transferId)->firstOrFail();

        $this->service->approve($transfer, (int) Auth::id());

        return response()->json([
            'status' => 'success',
            'data' => new FundTransferResource($transfer),
        ]);
    }

    /**
     * Checker: Reject a pending fund transfer.
     */
    public function reject(Request $request, string $transferId): JsonResponse
    {
        $transfer = FundTransfer::withoutGlobalScopes()->where('id', (int) $transferId)->firstOrFail();

        $this->service->reject($transfer);

        return response()->json([
            'status' => 'success',
            'data' => new FundTransferResource($transfer),
        ]);
    }

    /**
     * List fund transfers for a wallet.
     */
    public function index(Request $request, string $walletId): JsonResponse
    {
        $limit = (int) ($request->query('limit', 50));
        $transfers = $this->service->getTransferHistory($walletId, $limit);

        return response()->json([
            'status' => 'success',
            'data' => FundTransferResource::collection($transfers),
        ]);
    }

    /**
     * List pending transfers for a tenant (checker review dashboard).
     */
    public function pending(Request $request, int $tenantId): JsonResponse
    {
        $limit = (int) ($request->query('limit', 50));
        $transfers = $this->service->getPendingTransfers($tenantId, $limit);

        return response()->json([
            'status' => 'success',
            'data' => FundTransferResource::collection($transfers),
        ]);
    }
}
