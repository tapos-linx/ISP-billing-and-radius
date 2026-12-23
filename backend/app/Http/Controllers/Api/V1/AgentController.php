<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Employee;
use App\Services\Rbac\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule as ValidationRule;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-12: Loan, Advance & Agent Management (Menu #6 & #7)
 * Agent API controller with RBAC protection.
 * Agent data is HR-confidential; only authorized roles may access.
 */
class AgentController extends Controller
{
    public function __construct(private readonly RbacService $rbacService) {}

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'agents.view')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $query = Agent::query()
            ->with('employee.user')
            ->orderBy('created_at', 'desc');

        // Filter by employee if specified
        if ($request->has('employee_id')) {
            $query->where('employee_id', $request->query('employee_id'));
        }

        $agents = $query->paginate((int) $request->query('per_page', 20));

        return response()->json($agents);
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user && ! $this->rbacService->can($user, 'agents.create')) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'code' => ['required', 'string', 'max:32',
                ValidationRule::unique('agents', 'code')],
            'employee_id' => ['nullable'],
            'commission_rate_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'status' => ['required', 'in:active,inactive,suspended'],
            'contact_info' => ['nullable', 'string', 'max:256'],
            'address' => ['nullable', 'string', 'max:256'],
        ]);

        $employee = null;
        if (isset($validated['employee_id'])) {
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
        }

        // Create the agent record - use integer employees.id PK (nullable FK)
        $agent = Agent::create([
            'name' => $validated['name'],
            'code' => $validated['code'],
            'employee_id' => $employee?->id,
            'commission_rate_percent' => $validated['commission_rate_percent'] ?? 15.00,
            'status' => $validated['status'],
            'contact_info' => $validated['contact_info'] ?? null,
            'address' => $validated['address'] ?? null,
        ]);

        return response()->json([
            'status' => 'success',
            'agent' => $agent,
            'data' => $agent,
        ], Response::HTTP_CREATED);
    }

    public function show(string $id): JsonResponse
    {
        $user = Auth::user();

        /** @var Agent $agent */
        $agent = Agent::with('employee.user')->find($id);

        if ($agent === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Agent not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'agents.view', $agent)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => 'success',
            'agent' => $agent,
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        $agent = Agent::find($id);

        if ($agent === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Agent not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'agents.update', $agent)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:191'],
            'code' => ['sometimes', 'string', 'max:32',
                ValidationRule::unique('agents', 'code')->ignore($agent->id)],
            'employee_id' => ['sometimes', 'exists:employees,employee_id'],
            'commission_rate_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'status' => ['sometimes', 'in:active,inactive,suspended'],
            'contact_info' => ['sometimes', 'string', 'max:256'],
            'address' => ['sometimes', 'string', 'max:256'],
        ]);

        $agent->update($validated);

        return response()->json([
            'status' => 'success',
            'agent' => $agent,
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $user = Auth::user();

        $agent = Agent::find($id);

        if ($agent === null) {
            return response()->json([
                'error' => 'Not Found',
                'message' => 'Agent not found',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($user && ! $this->rbacService->can($user, 'agents.delete', $agent)) {
            return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
        }

        $agent->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Agent deleted',
        ]);
    }
}
