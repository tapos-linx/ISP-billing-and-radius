<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SalaryStructure;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-11: HRM & Payroll (Menu #8) — Salary Structure API controller.
 * CONFIDENTIAL: salary structures are never exposed to technicians.
 * Only SuperAdmin, BillingAuditor and BillingClerk may view/create/update;
 * delete is SuperAdmin only.
 */
class SalaryStructureController extends Controller
{
    public function __construct(
        private readonly RbacService $rbacService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'salary_structures.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $salaryStructures = SalaryStructure::query()
            ->orderBy('created_at', 'desc')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json($salaryStructures);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'salary_structures.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'designation_id' => 'required|exists:designations,designation_id',
            'basic_salary' => 'required|numeric|min:0',
            'grade_pay' => 'nullable|numeric|min:0',
            'allowances' => 'nullable|numeric|min:0',
            'deductions' => 'nullable|numeric|min:0',
            'tax_slab' => 'required|in:slab_1,slab_2,slab_3,slab_4',
            'effective_from' => 'required|date',
            'is_active' => 'sometimes|boolean',
        ]);

        $salaryStructure = SalaryStructure::create($validated);

        return response()->json([
            'status' => 'success',
            'salary_structure' => $salaryStructure,
        ], Response::HTTP_CREATED);
    }

    public function show(string $id): JsonResponse
    {
        $user = Auth::user();

        $salaryStructure = SalaryStructure::find($id);

        if ($salaryStructure === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Salary structure not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'salary_structures.view', $salaryStructure)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'salary_structure' => $salaryStructure,
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $salaryStructure = SalaryStructure::find($id);

        if ($salaryStructure === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Salary structure not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'salary_structures.update', $salaryStructure)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'designation_id' => 'sometimes|exists:designations,designation_id',
            'basic_salary' => 'sometimes|numeric|min:0',
            'grade_pay' => 'sometimes|nullable|numeric|min:0',
            'allowances' => 'sometimes|nullable|numeric|min:0',
            'deductions' => 'sometimes|nullable|numeric|min:0',
            'tax_slab' => 'sometimes|in:slab_1,slab_2,slab_3,slab_4',
            'effective_from' => 'sometimes|date',
            'is_active' => 'sometimes|boolean',
        ]);

        $salaryStructure->update($validated);

        return response()->json([
            'status' => 'success',
            'salary_structure' => $salaryStructure,
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $salaryStructure = SalaryStructure::find($id);

        if ($salaryStructure === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Salary structure not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'salary_structures.delete', $salaryStructure)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $salaryStructure->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Salary structure deleted',
        ]);
    }
}
