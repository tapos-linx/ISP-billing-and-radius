<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\BranchResource;
use App\Http\Resources\Api\V1\DistributionBoxResource;
use App\Http\Resources\Api\V1\SubscriberMoveHistoryResource;
use App\Http\Resources\Api\V1\SubzoneResource;
use App\Http\Resources\Api\V1\ZoneResource;
use App\Models\Branch;
use App\Models\DistributionBox;
use App\Models\Subscriber;
use App\Models\SubscriberMoveHistory;
use App\Models\Subzone;
use App\Models\Zone;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-4: Geographic Hierarchy API Controller
 *
 * Manages Company -> Zone -> Subzone -> Branch -> Box -> Subscriber hierarchy,
 * including port capacity/utilization and subscriber move history.
 *
 * All endpoints are tenant-scoped and RBAC protected.
 */
class GeographicHierarchyController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly RbacService $rbacService
    ) {}

    /* ------------------------------------------------------------------ */
    /* Zones */
    /* ------------------------------------------------------------------ */

    public function indexZones(Request $request): JsonResponse
    {
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $zones = Zone::query()
            ->withCount(['subzones'])
            ->orderBy('name')
            ->paginate((int) $request->query('per_page', 20));

        $zoneIds = $zones->getCollection()->pluck('zone_id')->filter()->all();
        $subscriberCounts = $zoneIds === []
            ? []
            : Subscriber::query()
                ->selectRaw('zone_id, COUNT(*) AS aggregate')
                ->whereIn('zone_id', $zoneIds)
                ->groupBy('zone_id')
                ->pluck('aggregate', 'zone_id')
                ->all();
        $zones->getCollection()->each(function ($zone) use ($subscriberCounts): void {
            $zone->setAttribute('subscribers_count', (int) ($subscriberCounts[$zone->zone_id] ?? 0));
        });

        return response()->json([
            'status' => 'success',
            'data' => $zones->getCollection()->map(fn ($zone) => new ZoneResource($zone))->all(),
            'error' => null,
            'meta' => [
                'current_page' => $zones->currentPage(),
                'last_page' => $zones->lastPage(),
                'per_page' => $zones->perPage(),
                'total' => $zones->total(),
            ],
        ]);
    }

    public function showZone(string $id): JsonResponse
    {
        $zone = Zone::with(['subzones', 'subscribers'])->find($id);
        if ($zone === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Zone not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.view', $zone)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'data' => new ZoneResource($zone),
            'error' => null,
        ]);
    }

    public function storeZone(Request $request): JsonResponse
    {
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:128'],
            'description' => ['nullable', 'string'],
            'status' => ['nullable', 'string', 'max:32'],
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
            'metadata' => ['nullable', 'array'],
        ]);

        $tenantId = $this->tenantContext->getTenantId() ?? ($user ? (int) $user->tenant_id : 1);

        $zone = DB::transaction(function () use ($tenantId, $data) {
            return Zone::create(array_merge($data, ['tenant_id' => $tenantId]));
        });

        return response()->json([
            'status' => 'success',
            'data' => new ZoneResource($zone),
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    public function updateZone(Request $request, string $id): JsonResponse
    {
        $zone = Zone::find($id);
        if ($zone === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Zone not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.update', $zone)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'code' => ['sometimes', 'string', 'max:32'],
            'name' => ['sometimes', 'string', 'max:128'],
            'description' => ['nullable', 'string'],
            'status' => ['sometimes', 'string', 'max:32'],
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
            'metadata' => ['nullable', 'array'],
        ]);

        $zone->update(array_filter($data));

        return response()->json([
            'status' => 'success',
            'data' => new ZoneResource($zone),
            'error' => null,
        ]);
    }

    public function destroyZone(string $id): JsonResponse
    {
        $zone = Zone::find($id);
        if ($zone === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Zone not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.delete', $zone)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $zone->delete();

        return response()->json(['status' => 'deleted']);
    }

    /* ------------------------------------------------------------------ */
    /* Subzones */
    /* ------------------------------------------------------------------ */

    public function indexSubzones(Request $request): JsonResponse
    {
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $subzones = Subzone::query()
            ->with(['zone'])
            ->when($request->query('zone_id'), fn ($q) => $q->where('zone_id', $request->query('zone_id')))
            ->orderBy('name')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'status' => 'success',
            'data' => $subzones->getCollection()->map(fn ($subzone) => new SubzoneResource($subzone))->all(),
            'error' => null,
            'meta' => [
                'current_page' => $subzones->currentPage(),
                'last_page' => $subzones->lastPage(),
                'per_page' => $subzones->perPage(),
                'total' => $subzones->total(),
            ],
        ]);
    }

    public function showSubzone(string $id): JsonResponse
    {
        $subzone = Subzone::with(['zone', 'branches'])->find($id);
        if ($subzone === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Subzone not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.view', $subzone)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'data' => new SubzoneResource($subzone),
            'error' => null,
        ]);
    }

    public function storeSubzone(Request $request): JsonResponse
    {
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'zone_id' => ['required', 'integer', 'exists:zones,zone_id'],
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:128'],
            'description' => ['nullable', 'string'],
            'status' => ['nullable', 'string', 'max:32'],
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
            'metadata' => ['nullable', 'array'],
        ]);

        $tenantId = $this->tenantContext->getTenantId() ?? ($user ? (int) $user->tenant_id : 1);

        $subzone = DB::transaction(function () use ($tenantId, $data) {
            return Subzone::create(array_merge($data, ['tenant_id' => $tenantId]));
        });

        return response()->json([
            'status' => 'success',
            'data' => new SubzoneResource($subzone),
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    public function updateSubzone(Request $request, string $id): JsonResponse
    {
        $subzone = Subzone::find($id);
        if ($subzone === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Subzone not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.update', $subzone)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'zone_id' => ['sometimes', 'integer', 'exists:zones,zone_id'],
            'code' => ['sometimes', 'string', 'max:32'],
            'name' => ['sometimes', 'string', 'max:128'],
            'description' => ['nullable', 'string'],
            'status' => ['sometimes', 'string', 'max:32'],
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
            'metadata' => ['nullable', 'array'],
        ]);

        $subzone->update(array_filter($data));

        return response()->json([
            'status' => 'success',
            'data' => new SubzoneResource($subzone),
            'error' => null,
        ]);
    }

    public function destroySubzone(string $id): JsonResponse
    {
        $subzone = Subzone::find($id);
        if ($subzone === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Subzone not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.delete', $subzone)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $subzone->delete();

        return response()->json(['status' => 'deleted']);
    }

    /* ------------------------------------------------------------------ */
    /* Branches */
    /* ------------------------------------------------------------------ */

    public function indexBranches(Request $request): JsonResponse
    {
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $branches = Branch::query()
            ->with(['subzone.zone'])
            ->when($request->query('subzone_id'), fn ($q) => $q->where('subzone_id', $request->query('subzone_id')))
            ->orderBy('name')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'status' => 'success',
            'data' => $branches->getCollection()->map(fn ($branch) => new BranchResource($branch))->all(),
            'error' => null,
            'meta' => [
                'current_page' => $branches->currentPage(),
                'last_page' => $branches->lastPage(),
                'per_page' => $branches->perPage(),
                'total' => $branches->total(),
            ],
        ]);
    }

    public function showBranch(string $id): JsonResponse
    {
        $branch = Branch::with(['subzone.zone', 'distributionBoxes', 'subscribers'])->find($id);
        if ($branch === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Branch not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.view', $branch)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'data' => new BranchResource($branch),
            'error' => null,
        ]);
    }

    public function storeBranch(Request $request): JsonResponse
    {
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'subzone_id' => ['required', 'integer', 'exists:subzones,subzone_id'],
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:128'],
            'address' => ['nullable', 'string'],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:128'],
            'manager_name' => ['nullable', 'string', 'max:128'],
            'status' => ['nullable', 'string', 'max:32'],
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
            'metadata' => ['nullable', 'array'],
        ]);

        $tenantId = $this->tenantContext->getTenantId() ?? ($user ? (int) $user->tenant_id : 1);

        $branch = DB::transaction(function () use ($tenantId, $data) {
            return Branch::create(array_merge($data, ['tenant_id' => $tenantId]));
        });

        return response()->json([
            'status' => 'success',
            'data' => new BranchResource($branch),
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    public function updateBranch(Request $request, string $id): JsonResponse
    {
        $branch = Branch::find($id);
        if ($branch === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Branch not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.update', $branch)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'subzone_id' => ['sometimes', 'integer', 'exists:subzones,subzone_id'],
            'code' => ['sometimes', 'string', 'max:32'],
            'name' => ['sometimes', 'string', 'max:128'],
            'address' => ['nullable', 'string'],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:128'],
            'manager_name' => ['nullable', 'string', 'max:128'],
            'status' => ['sometimes', 'string', 'max:32'],
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
            'metadata' => ['nullable', 'array'],
        ]);

        $branch->update(array_filter($data));

        return response()->json([
            'status' => 'success',
            'data' => new BranchResource($branch),
            'error' => null,
        ]);
    }

    public function destroyBranch(string $id): JsonResponse
    {
        $branch = Branch::find($id);
        if ($branch === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Branch not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.delete', $branch)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $branch->delete();

        return response()->json(['status' => 'deleted']);
    }

    /* ------------------------------------------------------------------ */
    /* Distribution Boxes */
    /* ------------------------------------------------------------------ */

    public function indexBoxes(Request $request): JsonResponse
    {
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $boxes = DistributionBox::query()
            ->with(['branch.subzone.zone', 'subscribers'])
            ->when($request->query('branch_id'), fn ($q) => $q->where('branch_id', $request->query('branch_id')))
            ->when($request->query('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->orderBy('name')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'status' => 'success',
            'data' => $boxes->getCollection()->map(fn ($box) => new DistributionBoxResource($box))->all(),
            'error' => null,
            'meta' => [
                'current_page' => $boxes->currentPage(),
                'last_page' => $boxes->lastPage(),
                'per_page' => $boxes->perPage(),
                'total' => $boxes->total(),
            ],
        ]);
    }

    public function showBox(string $id): JsonResponse
    {
        $box = DistributionBox::with(['branch.subzone.zone', 'subscribers'])->find($id);
        if ($box === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Distribution box not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.view', $box)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'data' => new DistributionBoxResource($box),
            'error' => null,
        ]);
    }

    public function storeBox(Request $request): JsonResponse
    {
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,branch_id'],
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:128'],
            'address' => ['nullable', 'string'],
            'total_ports' => ['nullable', 'integer', 'min:0'],
            'used_ports' => ['nullable', 'integer', 'min:0'],
            'reserved_ports' => ['nullable', 'integer', 'min:0'],
            'box_type' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'string', 'max:32'],
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
            'notes' => ['nullable', 'string'],
            'metadata' => ['nullable', 'array'],
        ]);

        $tenantId = $this->tenantContext->getTenantId() ?? ($user ? (int) $user->tenant_id : 1);

        $box = DB::transaction(function () use ($tenantId, $data) {
            return DistributionBox::create(array_merge($data, ['tenant_id' => $tenantId]));
        });

        return response()->json([
            'status' => 'success',
            'data' => new DistributionBoxResource($box),
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    public function updateBox(Request $request, string $id): JsonResponse
    {
        $box = DistributionBox::find($id);
        if ($box === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Distribution box not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.update', $box)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'branch_id' => ['sometimes', 'integer', 'exists:branches,branch_id'],
            'code' => ['sometimes', 'string', 'max:32'],
            'name' => ['sometimes', 'string', 'max:128'],
            'address' => ['nullable', 'string'],
            'total_ports' => ['sometimes', 'integer', 'min:0'],
            'used_ports' => ['sometimes', 'integer', 'min:0'],
            'reserved_ports' => ['sometimes', 'integer', 'min:0'],
            'box_type' => ['sometimes', 'string', 'max:32'],
            'status' => ['sometimes', 'string', 'max:32'],
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
            'notes' => ['nullable', 'string'],
            'metadata' => ['nullable', 'array'],
        ]);

        $box->update(array_filter($data));

        return response()->json([
            'status' => 'success',
            'data' => new DistributionBoxResource($box),
            'error' => null,
        ]);
    }

    public function destroyBox(string $id): JsonResponse
    {
        $box = DistributionBox::find($id);
        if ($box === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Distribution box not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.delete', $box)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $box->delete();

        return response()->json(['status' => 'deleted']);
    }

    /* ------------------------------------------------------------------ */
    /* Box port allocation */
    /* ------------------------------------------------------------------ */

    public function allocatePorts(Request $request, string $id): JsonResponse
    {
        $box = DistributionBox::find($id);
        if ($box === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Distribution box not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.update', $box)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate(['count' => ['nullable', 'integer', 'min:1']]);
        $count = (int) ($validated['count'] ?? 1);

        if (! $box->allocatePorts($count)) {
            return response()->json([
                'error' => 'Unable to allocate ports',
                'message' => 'No available ports in this distribution box.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'status' => 'success',
            'data' => new DistributionBoxResource($box->refresh()),
            'error' => null,
        ]);
    }

    public function releasePorts(Request $request, string $id): JsonResponse
    {
        $box = DistributionBox::find($id);
        if ($box === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Distribution box not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.update', $box)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate(['count' => ['nullable', 'integer', 'min:1']]);
        $count = (int) ($validated['count'] ?? 1);

        $box->releasePorts($count);

        return response()->json([
            'status' => 'success',
            'data' => new DistributionBoxResource($box->refresh()),
            'error' => null,
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Subscriber Move History */
    /* ------------------------------------------------------------------ */

    public function indexMoves(Request $request): JsonResponse
    {
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $moves = SubscriberMoveHistory::query()
            ->with(['subscriber', 'fromZone', 'toZone', 'fromBox', 'toBox', 'requestedBy', 'approvedBy'])
            ->when($request->query('subscriber_id'), fn ($q) => $q->where('subscriber_id', $request->query('subscriber_id')))
            ->when($request->query('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->orderByDesc('created_at')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'status' => 'success',
            'data' => $moves->getCollection()->map(fn ($move) => new SubscriberMoveHistoryResource($move))->all(),
            'error' => null,
            'meta' => [
                'current_page' => $moves->currentPage(),
                'last_page' => $moves->lastPage(),
                'per_page' => $moves->perPage(),
                'total' => $moves->total(),
            ],
        ]);
    }

    public function showMove(string $id): JsonResponse
    {
        $move = SubscriberMoveHistory::with(['subscriber', 'fromZone', 'toZone', 'fromBox', 'toBox'])->find($id);
        if ($move === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Move record not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.view', $move)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'data' => new SubscriberMoveHistoryResource($move),
            'error' => null,
        ]);
    }

    public function storeMove(Request $request): JsonResponse
    {
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'subscriber_id' => ['required', 'string', 'exists:subscribers,subscriber_id'],
            'from_zone_id' => ['nullable', 'integer', 'exists:zones,zone_id'],
            'from_subzone_id' => ['nullable', 'integer', 'exists:subzones,subzone_id'],
            'from_branch_id' => ['nullable', 'integer', 'exists:branches,branch_id'],
            'from_box_id' => ['nullable', 'integer', 'exists:distribution_boxes,box_id'],
            'to_zone_id' => ['nullable', 'integer', 'exists:zones,zone_id'],
            'to_subzone_id' => ['nullable', 'integer', 'exists:subzones,subzone_id'],
            'to_branch_id' => ['nullable', 'integer', 'exists:branches,branch_id'],
            'to_box_id' => ['nullable', 'integer', 'exists:distribution_boxes,box_id'],
            'reason' => ['required', 'string', 'max:64'],
            'notes' => ['nullable', 'string'],
            'scheduled_at' => ['nullable', 'date'],
        ]);

        $tenantId = $this->tenantContext->getTenantId() ?? ($user ? (int) $user->tenant_id : 1);

        $subscriber = Subscriber::find($data['subscriber_id']);
        if ($subscriber === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Subscriber not found'], Response::HTTP_NOT_FOUND);
        }
        /** @var Subscriber $subscriber */
        $move = $subscriber->moveTo(
            $data['to_zone_id'] ?? null,
            $data['to_subzone_id'] ?? null,
            $data['to_branch_id'] ?? null,
            $data['to_box_id'] ?? null,
            null,
            $data['reason'],
            $data['notes'] ?? null,
            $user->id ?? null,
        );

        // Preserve from values captured in moveTo (set at creation)
        $move->tenant_id = $tenantId;
        $move->requested_by_user_id = $user ? (int) $user->id : null;
        $move->save();

        if (isset($data['scheduled_at'])) {
            $move->update(['scheduled_at' => $data['scheduled_at']]);
        }

        return response()->json([
            'status' => 'success',
            'data' => new SubscriberMoveHistoryResource($move->load(['subscriber', 'fromZone', 'toZone'])),
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    public function approveMove(string $id): JsonResponse
    {
        $move = SubscriberMoveHistory::find($id);
        if ($move === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Move record not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.update', $move)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        if (! $move->approve((int) ($user->id ?? 0))) {
            return response()->json([
                'error' => 'Unable to approve',
                'message' => 'Only pending moves can be approved.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'status' => 'success',
            'data' => new SubscriberMoveHistoryResource($move->refresh()),
            'error' => null,
        ]);
    }

    public function completeMove(string $id): JsonResponse
    {
        $move = SubscriberMoveHistory::find($id);
        if ($move === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Move record not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.update', $move)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        if (! $move->start()) {
            return response()->json([
                'error' => 'Unable to start move',
                'message' => 'Move must be approved first.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (! $move->complete()) {
            return response()->json([
                'error' => 'Unable to complete move',
                'message' => 'Move could not be completed.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'status' => 'success',
            'data' => new SubscriberMoveHistoryResource($move->refresh()),
            'error' => null,
        ]);
    }

    public function cancelMove(string $id): JsonResponse
    {
        $move = SubscriberMoveHistory::find($id);
        if ($move === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Move record not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.update', $move)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        if (! $move->cancel()) {
            return response()->json([
                'error' => 'Unable to cancel',
                'message' => 'Move cannot be cancelled in its current state.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'status' => 'success',
            'data' => new SubscriberMoveHistoryResource($move->refresh()),
            'error' => null,
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Subscriber location (read-only view) */
    /* ------------------------------------------------------------------ */

    public function showSubscriber(string $id): JsonResponse
    {
        $subscriber = Subscriber::with(['zone', 'subzone', 'branch', 'distributionBox'])->find($id);
        if ($subscriber === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Subscriber not found'], Response::HTTP_NOT_FOUND);
        }

        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.view', $subscriber)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'subscriber_id' => $subscriber->subscriber_id,
                'username' => $subscriber->username,
                'zone_id' => $subscriber->zone_id,
                'subzone_id' => $subscriber->subzone_id,
                'branch_id' => $subscriber->branch_id,
                'box_id' => $subscriber->box_id,
                'port_number' => $subscriber->port_number,
                'location_path' => $subscriber->location_path,
                'full_location' => $subscriber->full_location,
            ],
            'error' => null,
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Subscriber relocation (apply an approved move) */
    /* ------------------------------------------------------------------ */

    public function relocateSubscriber(Request $request, string $subscriberId): JsonResponse
    {
        $subscriber = Subscriber::find($subscriberId);
        if ($subscriber === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Subscriber not found'], Response::HTTP_NOT_FOUND);
        }
        /** @var Subscriber $subscriber */
        $user = Auth::user();
        if ($user && ! $this->rbacService->can($user, 'subscribers.update', $subscriber)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'move_id' => ['required', 'integer', 'exists:subscriber_move_history,move_id'],
        ]);

        $move = SubscriberMoveHistory::find($data['move_id']);
        if ($move === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'Move not found for this subscriber'], Response::HTTP_NOT_FOUND);
        }
        /** @var SubscriberMoveHistory $move */
        if ((string) $move->subscriber_id !== $subscriberId) {
            return response()->json(['error' => 'Not Found', 'message' => 'Move not found for this subscriber'], Response::HTTP_NOT_FOUND);
        }

        if (! $subscriber->applyMove($move)) {
            return response()->json([
                'error' => 'Unable to relocate subscriber',
                'message' => 'Target box may have no available ports.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'status' => 'relocated',
            'subscriber' => $subscriber->refresh()->load(['zone', 'subzone', 'branch', 'distributionBox']),
            'location_path' => $subscriber->location_path,
        ]);
    }
}
