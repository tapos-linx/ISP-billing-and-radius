<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-12: Loan, Advance & Agent Management (Menu #6 & #7)
 * Employee Advance API controller with ledger integration.
 * Advance data is HR-confidential; only authorized roles may access.
 */
class EmployeeAdvanceController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        private readonly RbacService $rbacService,
        private readonly DoubleEntryLedgerService $ledgerService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'employee_advances.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $advances = EmployeeAdvance::query()
            ->with('employee.user')
            ->orderBy('created_at', 'desc')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json($advances);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'employee_advances.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'employee_id' => ['required'],
            'advance_amount_bdt' => ['required', 'numeric', 'min:0.01'],
            'interest_rate_percent' => ['nullable', 'numeric', 'min:0'],
            'advance_date' => ['required', 'date'],
            'due_date' => ['required', 'date'],
            'status' => ['required', 'in:active,repaid,written_off'],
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

        // Create the advance record
        $advance = EmployeeAdvance::create([
            'tenant_id' => $employeeTenantId,
            'employee_id' => $employee->id,
            'advance_amount_bdt' => $validated['advance_amount_bdt'],
            'interest_rate_percent' => $validated['interest_rate_percent'] ?? 0.00,
            'advance_date' => $validated['advance_date'],
            'due_date' => $validated['due_date'],
            'status' => $validated['status'],
            'purpose' => $validated['purpose'] ?? null,
            'created_by' => $validated['created_by'] ?? Auth::id(),
        ]);

        // Ledger integration: Record the advance in the double-entry ledger
        // DR: Accounts Receivable (1100) - company is owed the advance amount
        // CR: Revenue account for advance issuance
        try {
            $this->ledgerService->recordJournalEntry(
                tenantId: $employeeTenantId,
                referenceType: 'employee_advance_issuance',
                referenceId: (string) $advance->id,
                debitAccountCode: '1100',       // Accounts Receivable
                creditAccountCode: '4200',      // Late Fee Revenue (placeholder)
                amountBdt: (float) $advance->advance_amount_bdt,
                description: "Employee advance issuance to {$employee->employee_id} - Amount: {$advance->advance_amount_bdt} BDT",
                subscriberId: null,
                invoiceId: null
            );
        } catch (\Exception $e) {
            // Log error but don't block the advance creation
            report($e);
        }

        return response()->json([
            'status' => 'success',
            'advance' => $advance,
            'data' => $advance,
        ], Response::HTTP_CREATED);
    }

    public function show(string $id): JsonResponse
    {
        $user = Auth::user();

        $advance = EmployeeAdvance::with('employee.user')->find($id);

        if ($advance === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Employee advance not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'employee_advances.view', $advance)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'advance' => $advance,
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $advance = EmployeeAdvance::find($id);

        if ($advance === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Employee advance not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'employee_advances.update', $advance)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'advance_amount_bdt' => ['sometimes', 'numeric', 'min:0.01'],
            'interest_rate_percent' => ['sometimes', 'numeric', 'min:0'],
            'advance_date' => ['sometimes', 'date'],
            'due_date' => ['sometimes', 'date'],
            'status' => ['sometimes', 'in:active,repaid,written_off'],
            'purpose' => ['sometimes', 'string', 'max:256'],
        ]);

        $advance->update($validated);

        return response()->json([
            'status' => 'success',
            'advance' => $advance,
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $advance = EmployeeAdvance::find($id);

        if ($advance === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Employee advance not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'employee_advances.delete', $advance)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $advance->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Employee advance deleted',
        ]);
    }
}
