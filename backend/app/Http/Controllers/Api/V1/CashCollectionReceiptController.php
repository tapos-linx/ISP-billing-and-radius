<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Models\CashCollection;
use App\Services\Billing\CashReceiptService;
use App\Services\Billing\FieldCashCollectionService;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 2 Task 3: Read-only thermal receipt API endpoint for cash collections.
 */
class CashCollectionReceiptController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        private readonly CashReceiptService $receiptService,
        private readonly RbacService $rbacService,
        private readonly FieldCashCollectionService $fieldCashService,
    ) {}

    public function submit(Request $request): JsonResponse
    {
        $user = Auth::user();
        if ($user === null) {
            abort(Response::HTTP_UNAUTHORIZED, 'Authentication required.');
        }

        $validated = $request->validate([
            'subscriber_id' => ['required', 'string', 'max:64'],
            'amount_bdt' => ['required', 'string', 'regex:/^\d+(?:\.\d{1,2})?$/'],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'invoice_id' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:500'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);

        try {
            $result = $this->fieldCashService->submit(
                tenantId: $tenantId,
                collectorId: (int) $user->id,
                subscriberId: (string) $validated['subscriber_id'],
                amountBdt: (string) $validated['amount_bdt'],
                idempotencyKey: (string) $validated['idempotency_key'],
                invoiceId: isset($validated['invoice_id']) ? (string) $validated['invoice_id'] : null,
                notes: isset($validated['notes']) ? (string) $validated['notes'] : null,
            );
        } catch (ModelNotFoundException) {
            return response()->json(['error' => 'Not Found', 'message' => 'Subscriber not found.'], Response::HTTP_NOT_FOUND);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'Conflict', 'message' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ], $result['idempotent_replay'] ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    public function approve(Request $request, string $collectionId): JsonResponse
    {
        $user = Auth::user();
        if ($user === null) {
            abort(Response::HTTP_UNAUTHORIZED, 'Authentication required.');
        }

        $validated = $request->validate([
            'allocate_fifo' => ['nullable', 'boolean'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);

        try {
            $result = $this->fieldCashService->approve(
                tenantId: $tenantId,
                collectionId: $collectionId,
                approverId: (int) $user->id,
                allocateFifo: (bool) ($validated['allocate_fifo'] ?? false),
            );
        } catch (ModelNotFoundException) {
            return response()->json(['error' => 'Not Found', 'message' => 'Cash collection record not found.'], Response::HTTP_NOT_FOUND);
        } catch (AuthorizationException $e) {
            return response()->json(['error' => 'Forbidden', 'message' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'Conflict', 'message' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return response()->json(['status' => 'success', 'data' => $result]);
    }

    public function reject(Request $request, string $collectionId): JsonResponse
    {
        $user = Auth::user();
        if ($user === null) {
            abort(Response::HTTP_UNAUTHORIZED, 'Authentication required.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);

        try {
            $result = $this->fieldCashService->reject(
                tenantId: $tenantId,
                collectionId: $collectionId,
                approverId: (int) $user->id,
                reason: (string) $validated['reason'],
            );
        } catch (ModelNotFoundException) {
            return response()->json(['error' => 'Not Found', 'message' => 'Cash collection record not found.'], Response::HTTP_NOT_FOUND);
        } catch (AuthorizationException $e) {
            return response()->json(['error' => 'Forbidden', 'message' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'Conflict', 'message' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return response()->json(['status' => 'success', 'data' => $result]);
    }

    public function show(Request $request, string $collectionId): JsonResponse
    {
        $validated = $request->validate([
            'paper_width' => ['nullable', 'string', Rule::in(CashReceiptService::SUPPORTED_PAPER_WIDTHS)],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $user = Auth::user();
        if ($user === null) {
            abort(Response::HTTP_UNAUTHORIZED, 'Authentication required.');
        }

        $isSuperAdmin = $this->rbacService->normalizeRole((string) $user->role) === RbacService::ROLE_SUPER_ADMIN;
        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);

        PostgresTenantGuc::set($tenantId);

        $query = CashCollection::withoutGlobalScopes()
            ->with(['tenant', 'subscriber', 'collector'])
            ->where('collection_id', $collectionId)
            ->where('tenant_id', $tenantId);

        /** @var CashCollection|null $collection */
        $collection = $query->first();

        if ($collection === null) {
            // SuperAdmin requesting a collection in another tenant without matching header/query returns 404.
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Cash collection record not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        Gate::forUser($user)->authorize('view', $collection);

        // Double-check tenant boundary (defense in depth).
        if (! $isSuperAdmin && (int) $collection->tenant_id !== (int) $user->tenant_id) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Cross-tenant access denied.',
            ], Response::HTTP_FORBIDDEN);
        }

        $paperWidth = (string) ($validated['paper_width'] ?? CashReceiptService::PAPER_80MM);
        $payload = $this->receiptService->buildThermalPayload($collection, $paperWidth);

        return response()->json([
            'status' => 'success',
            'data' => $payload,
        ]);
    }
}
