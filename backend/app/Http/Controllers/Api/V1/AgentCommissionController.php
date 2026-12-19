<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentCommission;
use App\Models\Employee;
use App\Services\Ledger\DoubleEntryLedgerService;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-12: Loan, Advance & Agent Management (Menu #6 & #7)
 * Agent Commission API controller with ledger integration.
 * Commission data is HR-confidential; only authorized roles may access.
 */
class AgentCommissionController extends Controller
{
    public function __construct(
        private readonly RbacService $rbacService,
        private readonly DoubleEntryLedgerService $ledgerService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'agent_commissions.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $query = AgentCommission::query()
            ->with(['agent.employee.user', 'invoice'])

            // Filter by agent if specified
            ->when($request->has('agent_id'), function ($q) use ($request) {
                $q->where('agent_id', $request->query('agent_id'));
            })

            // Filter by commission type if specified
            ->when($request->has('commission_type'), function ($q) use ($request) {
                $q->where('commission_type', $request->query('commission_type'));
            })

            // Filter by status if specified
            ->when($request->has('status'), function ($q) use ($request) {
                $q->where('status', $request->query('status'));
            })

            ->orderBy('created_at', 'desc');

        $commissions = $query->paginate((int) $request->query('per_page', 20));

        return response()->json($commissions);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'agent_commissions.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'agent_id' => ['required', 'exists:agents,id'],
            'invoice_id' => ['nullable', 'exists:invoices,invoice_id'],
            'commission_amount_bdt' => ['required', 'numeric', 'min:0.01'],
            'net_payable_bdt' => ['required', 'numeric', 'min:0'],
            'commission_type' => ['required', 'in:percentage,fixed'],
            'commission_rate_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date'],
            'status' => ['required', 'in:pending,paid,reversed'],
            'description' => ['nullable', 'string', 'max:256'],
            'paid_by' => ['nullable', 'exists:users,id'],
        ]);

        $agent = Agent::with('employee')->findOrFail($validated['agent_id']);

        // Create the commission record
        $commission = AgentCommission::create([
            'agent_id' => $validated['agent_id'],
            'invoice_id' => $validated['invoice_id'] ?? null,
            'commission_amount_bdt' => $validated['commission_amount_bdt'],
            'net_payable_bdt' => $validated['net_payable_bdt'],
            'commission_type' => $validated['commission_type'],
            'commission_rate_percent' => $validated['commission_rate_percent'] ?? 15.00,
            'period_start' => $validated['period_start'] ?? now()->startOfMonth()->toDateString(),
            'period_end' => $validated['period_end'] ?? now()->endOfMonth()->toDateString(),
            'status' => $validated['status'],
            'description' => $validated['description'] ?? null,
            'paid_by' => $validated['paid_by'] ?? Auth::id(),
        ]);

        // Ledger integration: Record the commission in the double-entry ledger
        try {
            // Determine the account codes based on commission type
            if ($validated['commission_type'] === 'percentage') {
                // Percentage commission: DR: Commission Expense, CR: Accounts Payable / Agent Payable
                $debitAccount = '5100';  // Gateway Expense (or could add COMMISSION_EXPENSE)
                $creditAccount = '1100'; // Accounts Receivable (offset)
                $description = "Percentage-based agent commission for {$agent->code} - Amount: {$commission->commission_amount_bdt} BDT";
            } else {
                // Fixed commission: DR: Commission Expense, CR: Accounts Payable
                $debitAccount = '5100';  // Gateway Expense
                $creditAccount = '1100'; // Accounts Receivable (offset)
                $description = "Fixed-amount agent commission for {$agent->code} - Amount: {$commission->commission_amount_bdt} BDT";
            }

            $employee = $agent->employee;
            $tenantId = $employee instanceof Employee && $employee->tenant_id !== null
                ? (int) $employee->tenant_id
                : throw new \RuntimeException('Missing tenant context for agent commission journal entry.');

            $this->ledgerService->recordJournalEntry(
                tenantId: $tenantId,
                referenceType: 'agent_commission',
                referenceId: (string) $commission->id,
                debitAccountCode: $debitAccount,
                creditAccountCode: $creditAccount,
                amountBdt: (float) $validated['commission_amount_bdt'],
                description: $description,
                subscriberId: null,
                invoiceId: isset($validated['invoice_id']) ? (string) $validated['invoice_id'] : null
            );
        } catch (\Exception $e) {
            // Log error but don't block the commission creation
            report($e);
        }

        return response()->json([
            'status' => 'success',
            'commission' => $commission,
            'data' => $commission,
        ], Response::HTTP_CREATED);
    }

    public function show(string $id): JsonResponse
    {
        $user = Auth::user();

        $commission = AgentCommission::with(['agent.employee.user', 'invoice'])->find($id);

        if ($commission === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Agent commission not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'agent_commissions.view', $commission)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'commission' => $commission,
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $commission = AgentCommission::find($id);

        if ($commission === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Agent commission not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'agent_commissions.update', $commission)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'invoice_id' => ['nullable', 'exists:invoices,invoice_id'],
            'commission_amount_bdt' => ['sometimes', 'numeric', 'min:0.01'],
            'net_payable_bdt' => ['sometimes', 'numeric', 'min:0'],
            'commission_type' => ['sometimes', 'in:percentage,fixed'],
            'commission_rate_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'period_start' => ['sometimes', 'date'],
            'period_end' => ['sometimes', 'date'],
            'status' => ['sometimes', 'in:pending,paid,reversed'],
            'description' => ['sometimes', 'string', 'max:256'],
            'paid_by' => ['sometimes', 'exists:users,id'],
        ]);

        $commission->update($validated);

        return response()->json([
            'status' => 'success',
            'commission' => $commission,
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $commission = AgentCommission::find($id);

        if ($commission === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Agent commission not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'agent_commissions.delete', $commission)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $commission->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Agent commission deleted',
        ]);
    }
}
