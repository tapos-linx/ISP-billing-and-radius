<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\EmployeeDepartment;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-11: HRM & Payroll (Menu #8) — Employee Department API controller.
 * Departments are non-confidential; viewable by HR-adjacent roles.
 */
class EmployeeDepartmentController extends Controller
{
    public function __construct(
        private readonly RbacService $rbacService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'employee_departments.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $departments = EmployeeDepartment::query()
            ->orderBy('created_at', 'desc')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json($departments);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'employee_departments.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:100|unique:employee_departments',
            'code' => 'required|string|max:32|unique:employee_departments',
            'description' => 'nullable|string|max:256',
            'tenant_id' => 'sometimes|nullable|exists:tenants,id',
        ]);

        $department = EmployeeDepartment::create($validated);

        return response()->json([
            'status' => 'success',
            'department' => $department,
        ], Response::HTTP_CREATED);
    }

    public function show(string $id): JsonResponse
    {
        $user = Auth::user();

        $department = EmployeeDepartment::find($id);

        if ($department === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Department not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'employee_departments.view', $department)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'department' => $department,
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $department = EmployeeDepartment::find($id);

        if ($department === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Department not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'employee_departments.update', $department)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:100|unique:employee_departments,name,'.$id,
            'code' => 'sometimes|string|max:32|unique:employee_departments,code,'.$id,
            'description' => 'sometimes|nullable|string|max:256',
            'tenant_id' => 'sometimes|nullable|exists:tenants,id',
        ]);

        $department->update($validated);

        return response()->json([
            'status' => 'success',
            'department' => $department,
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $department = EmployeeDepartment::find($id);

        if ($department === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Department not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'employee_departments.delete', $department)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $department->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Department deleted',
        ]);
    }
}
