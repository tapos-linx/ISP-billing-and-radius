<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-11: HRM & Payroll (Menu #8) — Employee API controller.
 * Strict confidentiality: salary/compensation data lives on SalaryStructure &
 * Payroll resources (billing roles only); Employee exposes basic info only.
 */
class EmployeeController extends Controller
{
    public function __construct(
        private readonly RbacService $rbacService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'employees.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $employees = Employee::query()
            ->with('user:id,name,email')
            ->orderBy('created_at', 'desc')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json($employees);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'employees.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'employee_id' => 'required|string|max:32|unique:employees',
            'user_id' => 'required|exists:users,id',
            'department_id' => 'nullable|exists:employee_departments,department_id',
            'designation_id' => 'nullable|exists:designations,designation_id',
            'date_of_joining' => 'required|date',
            'phone' => 'nullable|string|max:32',
            'emergency_contact' => 'nullable|string|max:128',
            'address' => 'nullable|string|max:256',
            'status' => 'required|in:active,inactive,on_leave',
        ]);

        $employee = Employee::create($validated);

        return response()->json([
            'status' => 'success',
            'employee' => $employee,
        ], Response::HTTP_CREATED);
    }

    public function show(string $id): JsonResponse
    {
        $user = Auth::user();

        $employee = Employee::find($id);

        if ($employee === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Employee not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'employees.view', $employee)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'employee' => $employee,
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $employee = Employee::find($id);

        if ($employee === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Employee not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'employees.update', $employee)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'employee_id' => 'sometimes|string|max:32|unique:employees,employee_id,'.$id,
            'user_id' => 'sometimes|exists:users,id',
            'department_id' => 'sometimes|nullable|exists:employee_departments,id',
            'designation_id' => 'sometimes|nullable|exists:designations,id',
            'date_of_joining' => 'sometimes|date',
            'phone' => 'sometimes|nullable|string|max:32',
            'emergency_contact' => 'sometimes|nullable|string|max:128',
            'address' => 'sometimes|nullable|string|max:256',
            'status' => 'sometimes|in:active,inactive,on_leave',
        ]);

        $employee->update($validated);

        return response()->json([
            'status' => 'success',
            'employee' => $employee,
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $employee = Employee::find($id);

        if ($employee === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Employee not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'employees.delete', $employee)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $employee->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Employee deleted',
        ]);
    }
}
