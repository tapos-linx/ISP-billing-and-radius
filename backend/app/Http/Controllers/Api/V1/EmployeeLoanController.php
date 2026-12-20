<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-12: Loan, Advance & Agent Management (Menu #6 & #7)
 * Employee Loan API controller with ledger integration.
 * Loan data is HR-confidential; only authorized roles may access.
 */
class EmployeeLoanController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        private readonly RbacService $rbacService,
        private readonly DoubleEntryLedgerService $ledgerService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'employee_loans.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $loans = EmployeeLoan::query()
            ->with('employee.user')
            ->orderBy('created_at', 'desc')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json($loans);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'employee_loans.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'employee_id' => ['required'],
            'loan_amount_bdt' => ['required', 'numeric', 'min:0.01'],
            'interest_rate_percent' => ['nullable', 'numeric', 'min:0'],
            'start_date' => ['required', 'date'],
            'due_date' => ['required', 'date'],
            'status' => ['required', 'in:active,repaid,defaulted,written_off'],
            'purpose' => ['nullable', 'string', 'max:256'],
            'created_by' => ['nullable', 'exists:users,id'],
        ]);

        $rawEmployeeId = $validated['employee_id'];
        $employee = Employee::withoutGlobalScopes()
            ->where(function ($query) use ($rawEmployeeId): void {
                if (is_numeric($rawEmployeeId)) {
                    $query->where('id', (int) $rawEmployeeId);
                } else {
                    $query->where('employee_id', (string) $rawEmployeeId);
                }
            })
            ->first();

        if ($employee === null) {
            return response()->json([
                'message' => 'The selected employee id is invalid.',
                'errors' => ['employee_id' => ['The selected employee id is invalid.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $employeeTenantId = $this->resolveStrictTenantId($request, $employee->tenant_id);

        // Create the loan record
        $loan = EmployeeLoan::create([
            'tenant_id' => $employeeTenantId,
            'employee_id' => $employee->id,
            'loan_amount_bdt' => $validated['loan_amount_bdt'],
            'interest_rate_percent' => $validated['interest_rate_percent'] ?? 0.00,
            'start_date' => $validated['start_date'],
            'due_date' => $validated['due_date'],
            'status' => $validated['status'],
            'purpose' => $validated['purpose'] ?? null,
            'created_by' => $validated['created_by'] ?? Auth::id(),
        ]);

        // Ledger integration: Record the loan in the double-entry ledger
        // DR: Accounts Receivable (1100) - company is owed the loan amount
        // CR: Revenue account for loan issuance
        try {
            $this->ledgerService->recordJournalEntry(
                tenantId: $employeeTenantId,
                referenceType: 'employee_loan_issuance',
                referenceId: (string) $loan->id,
                debitAccountCode: '1100',       // Accounts Receivable
                creditAccountCode: '4200',      // Late Fee Revenue (placeholder)
                amountBdt: (float) $loan->loan_amount_bdt,
                description: "Employee loan issuance to {$employee->employee_id} - Amount: {$loan->loan_amount_bdt} BDT",
                subscriberId: null,
                invoiceId: null
            );
        } catch (\Exception $e) {
            // Log error but don't block the loan creation
            report($e);
        }

        return response()->json([
            'status' => 'success',
            'loan' => $loan,
            'data' => $loan,
        ], Response::HTTP_CREATED);
    }

    public function show(string $id): JsonResponse
    {
        $user = Auth::user();

        $loan = EmployeeLoan::with('employee.user')->find($id);

        if ($loan === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Employee loan not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'employee_loans.view', $loan)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'loan' => $loan,
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $loan = EmployeeLoan::find($id);

        if ($loan === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Employee loan not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'employee_loans.update', $loan)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'loan_amount_bdt' => ['sometimes', 'numeric', 'min:0.01'],
            'interest_rate_percent' => ['sometimes', 'numeric', 'min:0'],
            'start_date' => ['sometimes', 'date'],
            'due_date' => ['sometimes', 'date'],
            'status' => ['sometimes', 'in:active,repaid,defaulted,written_off'],
            'purpose' => ['sometimes', 'string', 'max:256'],
        ]);

        $loan->update($validated);

        return response()->json([
            'status' => 'success',
            'loan' => $loan,
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $loan = EmployeeLoan::find($id);

        if ($loan === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Employee loan not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'employee_loans.delete', $loan)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $loan->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Employee loan deleted',
        ]);
    }
}
