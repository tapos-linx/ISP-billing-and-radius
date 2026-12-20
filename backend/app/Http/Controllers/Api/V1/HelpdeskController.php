<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Services\Helpdesk\TicketService;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0-13: Helpdesk Ticketing & SLA API Controller
 *
 * P0-03 remediation: ticket listings/lookups are now explicitly tenant-scoped
 * unless the caller is a SuperAdmin with a global context, and ticket creation
 * uses the authenticated tenant context instead of a hardcoded tenant_id of 1.
 */
class HelpdeskController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        protected TicketService $ticketService,
        protected TenantContext $tenantContext
    ) {}

    /**
     * Scope a builder to the active tenant unless SuperAdmin has global view.
     */
    protected function tenantScope(Builder $builder): Builder
    {
        $context = $this->tenantContext;

        if ($context->isSuperAdmin() && $context->getTenantId() === null) {
            return $builder;
        }

        $tenantId = $context->getTenantId();

        if ($tenantId !== null) {
            return $builder->where('tenant_id', $tenantId);
        }

        return $builder;
    }

    public function index(Request $request): JsonResponse
    {
        $query = $this->tenantScope(
            Ticket::withoutGlobalScopes()->with('comments')->latest()
        );

        if ($request->has('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->has('priority')) {
            $query->where('priority', $request->query('priority'));
        }
        if ($request->has('subscriber_id')) {
            $query->where('subscriber_id', $request->query('subscriber_id'));
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->paginate(20),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject' => 'required|string|max:255',
            'category' => 'required|string|max:64',
            'priority' => 'nullable|string|in:low,medium,high,critical',
            'subscriber_id' => 'nullable|uuid',
            'initial_comment' => 'nullable|string',
        ]);

        $user = Auth::user();
        $tenantId = $this->tenantContext->getTenantId() ?? ($user ? (int) $user->tenant_id : null);

        if ($tenantId === null) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'No active tenant context for ticket creation',
            ], Response::HTTP_FORBIDDEN);
        }

        $ticket = $this->ticketService->createTicket(
            tenantId: $tenantId,
            subject: $validated['subject'],
            category: $validated['category'],
            priority: $validated['priority'] ?? 'medium',
            subscriberId: $validated['subscriber_id'] ?? null,
            initialComment: $validated['initial_comment'] ?? null
        );

        return response()->json([
            'status' => 'success',
            'data' => $ticket->load('comments'),
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        $ticket = $this->tenantScope(
            Ticket::withoutGlobalScopes()->where('ticket_id', $id)->with(['comments', 'subscriber'])
        )->firstOrFail();

        return response()->json([
            'status' => 'success',
            'data' => $ticket,
        ]);
    }

    public function addComment(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'comment' => 'required|string',
            'is_internal' => 'nullable|boolean',
        ]);

        /** @var Ticket $ticket */
        $ticket = $this->tenantScope(
            Ticket::withoutGlobalScopes()->where('ticket_id', $id)
        )->firstOrFail();

        $comment = $this->ticketService->addComment(
            ticket: $ticket,
            comment: $validated['comment'],
            isInternal: (bool) ($validated['is_internal'] ?? false)
        );

        return response()->json([
            'status' => 'success',
            'data' => $comment,
        ], 201);
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'notes' => 'required|string',
        ]);

        /** @var Ticket $ticket */
        $ticket = $this->tenantScope(
            Ticket::withoutGlobalScopes()->where('ticket_id', $id)
        )->firstOrFail();
        $resolved = $this->ticketService->resolveTicket($ticket, $validated['notes']);

        return response()->json([
            'status' => 'success',
            'data' => $resolved,
        ]);
    }

    public function cannedReplies(): JsonResponse
    {
        $tenantId = $this->resolveStrictTenantId();

        return response()->json([
            'status' => 'success',
            'data' => $this->ticketService->getCannedReplies($tenantId),
        ]);
    }
}
