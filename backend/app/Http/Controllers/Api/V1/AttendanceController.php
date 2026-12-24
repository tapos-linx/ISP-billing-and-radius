<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Employee;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-11: HRM & Payroll (Menu #8) — Attendance API controller.
 * Attendance records are non-confidential; viewable by HR-adjacent roles.
 */
class AttendanceController extends Controller
{
    public function __construct(
        private readonly RbacService $rbacService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'attendance.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $attendances = Attendance::query()
            ->orderBy('date', 'desc')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json($attendances);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'attendance.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'date' => 'required|date',
            'check_in' => 'nullable|date_format:H:i:s',
            'check_out' => 'nullable|date_format:H:i:s|after_or_equal:check_in',
            'status' => 'required|in:present,absent,late,half_day',
            'notes' => 'nullable|string|max:256',
        ]);

        if (Employee::where('id', $validated['employee_id'])->doesntExist()) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Employee does not belong to current tenant',
            ], Response::HTTP_FORBIDDEN);
        }

        // Create attendance record with authenticated user's tenant_id for isolation
        $attendance = Attendance::create(array_merge($validated, ['tenant_id' => Auth::user()?->tenant_id]));

        return response()->json([
            'status' => 'success',
            'attendance' => $attendance,
        ], Response::HTTP_CREATED);
    }

    public function show(string $id): JsonResponse
    {
        $user = Auth::user();

        $attendance = Attendance::find($id);

        if ($attendance === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Attendance record not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'attendance.view', $attendance)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'attendance' => $attendance,
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $attendance = Attendance::find($id);

        if ($attendance === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Attendance record not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'attendance.update', $attendance)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'employee_id' => 'sometimes|integer|exists:employees,id',
            'date' => 'sometimes|date',
            'check_in' => 'sometimes|nullable|date_format:H:i:s',
            'check_out' => 'sometimes|nullable|date_format:H:i:s',
            'status' => 'sometimes|in:present,absent,late,half_day',
            'notes' => 'sometimes|nullable|string|max:256',
        ]);

        if (isset($validated['employee_id']) && Employee::where('id', $validated['employee_id'])->doesntExist()) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Employee does not belong to current tenant',
            ], Response::HTTP_FORBIDDEN);
        }

        $attendance->update($validated);

        return response()->json([
            'status' => 'success',
            'attendance' => $attendance,
        ], Response::HTTP_OK);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $attendance = Attendance::find($id);

        if ($attendance === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Attendance record not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'attendance.delete', $attendance)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $attendance->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Attendance record deleted',
        ]);
    }
}
