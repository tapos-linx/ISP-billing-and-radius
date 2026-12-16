<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Designation;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-11: HRM & Payroll (Menu #8) — Designation API controller.
 * Designations are non-confidential; viewable by HR-adjacent roles.
 */
class DesignationController extends Controller
{
    public function __construct(
        private readonly RbacService $rbacService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'designations.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $designations = Designation::query()
            ->orderBy('created_at', 'desc')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json($designations);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'designations.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:100|unique:designations',
            'code' => 'required|string|max:32|unique:designations',
            'level' => 'nullable|string|max:16',
            'description' => 'nullable|string|max:256',
        ]);

        $designation = Designation::create($validated);

        return response()->json([
            'status' => 'success',
            'designation' => $designation,
        ], Response::HTTP_CREATED);
    }

    public function show(string $id): JsonResponse
    {
        $user = Auth::user();

        $designation = Designation::find($id);

        if ($designation === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Designation not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'designations.view', $designation)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'designation' => $designation,
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $designation = Designation::find($id);

        if ($designation === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Designation not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'designations.update', $designation)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:100|unique:designations,name,'.$id,
            'code' => 'sometimes|string|max:32|unique:designations,code,'.$id,
            'level' => 'sometimes|nullable|string|max:16',
            'description' => 'sometimes|nullable|string|max:256',
        ]);

        $designation->update($validated);

        return response()->json([
            'status' => 'success',
            'designation' => $designation,
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $designation = Designation::find($id);

        if ($designation === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Designation not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'designations.delete', $designation)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $designation->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Designation deleted',
        ]);
    }
}
