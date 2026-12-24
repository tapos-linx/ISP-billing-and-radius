<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Leave;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-11: HRM & Payroll (Menu #8) — Leave API controller.
 * Leave records are non-confidential; viewable by HR-adjacent roles.
 */
class LeaveController extends Controller
{
    public function __construct(
        private readonly RbacService $rbacService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'leaves.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $leaves = Leave::query()
            ->orderBy('created_at', 'desc')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json($leaves);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'leaves.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'leave_type' => 'required|string|max:32',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'days_requested' => 'required|integer|min:1',
            'status' => 'required|in:pending,approved,rejected,cancelled',
            'approved_by' => 'nullable|exists:users,id',
            'reason' => 'nullable|string|max:512',
        ]);

        if (Employee::where('id', $validated['employee_id'])->doesntExist()) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Employee does not belong to current tenant',
            ], Response::HTTP_FORBIDDEN);
        }

        // Create leave record with tenant_id for isolation
        $user = Auth::user();
        $leave = Leave::create(array_merge($validated, ['tenant_id' => $user?->tenant_id]));

        return response()->json([
            'status' => 'success',
            'leave' => $leave,
        ], Response::HTTP_CREATED);
    }

    public function show(string $id): JsonResponse
    {
        $user = Auth::user();

        $leave = Leave::find($id);

        if ($leave === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Leave record not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'leaves.view', $leave)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'leave' => $leave,
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $leave = Leave::find($id);

        if ($leave === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Leave record not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'leaves.update', $leave)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'employee_id' => 'sometimes|integer|exists:employees,id',
            'leave_type' => 'sometimes|string|max:32',
            'start_date' => 'sometimes|date',
            'end_date' => 'sometimes|date|after_or_equal:start_date',
            'days_requested' => 'sometimes|integer|min:1',
            'status' => 'sometimes|in:pending,approved,rejected,cancelled',
            'approved_by' => 'sometimes|nullable|exists:users,id',
            'reason' => 'sometimes|nullable|string|max:512',
        ]);

        if (isset($validated['employee_id']) && Employee::where('id', $validated['employee_id'])->doesntExist()) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Employee does not belong to current tenant',
            ], Response::HTTP_FORBIDDEN);
        }

        $leave->update($validated);

        return response()->json([
            'status' => 'success',
            'leave' => $leave,
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $leave = Leave::find($id);

        if ($leave === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Leave record not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'leaves.delete', $leave)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $leave->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Leave record deleted',
        ]);
    }
}
