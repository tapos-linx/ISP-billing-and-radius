<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Payroll;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-11: HRM & Payroll (Menu #8) — Payroll API controller.
 * CONFIDENTIAL: payroll (salary) data is never exposed to technicians.
 * Only SuperAdmin, BillingAuditor and BillingClerk may view/create/update;
 * delete is SuperAdmin only.
 */
class PayrollController extends Controller
{
    public function __construct(
        private readonly RbacService $rbacService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'payrolls.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $payrolls = Payroll::query()
            ->orderBy('created_at', 'desc')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json($payrolls);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'payrolls.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'employee_id' => 'required|string|max:32|exists:employees,employee_id',
            'salary_structure_id' => 'required|exists:salary_structures,id',
            'period_start' => 'required|date',
            'period_end' => 'required|date|after_or_equal:period_start',
            'gross_salary' => 'required|numeric|min:0',
            'net_salary' => 'required|numeric|min:0',
            'tax_amount' => 'required|numeric|min:0',
            'status' => 'required|in:pending,processed,paid,failed',
            'payment_method' => 'nullable|string|max:64',
            'paid_at' => 'sometimes|nullable|date',
        ]);

        $payroll = Payroll::create($validated);

        return response()->json([
            'status' => 'success',
            'payroll' => $payroll,
        ], Response::HTTP_CREATED);
    }

    public function show(string $id): JsonResponse
    {
        $user = Auth::user();

        $payroll = Payroll::find($id);

        if ($payroll === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Payroll record not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'payrolls.view', $payroll)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'payroll' => $payroll,
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $payroll = Payroll::find($id);

        if ($payroll === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Payroll record not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'payrolls.update', $payroll)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'employee_id' => 'sometimes|string|max:32|exists:employees,employee_id',
            'salary_structure_id' => 'sometimes|exists:salary_structures,id',
            'period_start' => 'sometimes|date',
            'period_end' => 'sometimes|date|after_or_equal:period_start',
            'gross_salary' => 'sometimes|numeric|min:0',
            'net_salary' => 'sometimes|numeric|min:0',
            'tax_amount' => 'sometimes|numeric|min:0',
            'status' => 'sometimes|in:pending,processed,paid,failed',
            'payment_method' => 'sometimes|nullable|string|max:64',
            'paid_at' => 'sometimes|nullable|date',
        ]);

        $payroll->update($validated);

        return response()->json([
            'status' => 'success',
            'payroll' => $payroll,
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $payroll = Payroll::find($id);

        if ($payroll === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Payroll record not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'payrolls.delete', $payroll)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $payroll->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Payroll record deleted',
        ]);
    }
}
