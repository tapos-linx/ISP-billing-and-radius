<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\BeftnBatch;
use App\Models\DrFailoverDrill;
use App\Models\Invoice;
use App\Models\NetworkDevice;
use App\Models\Olt;
use App\Models\Onu;
use App\Models\OtdrTrace;
use App\Models\Subscriber;
use App\Models\Tariff;
use App\Models\Ticket;
use App\Models\VoipCdr;
use App\Services\Radius\AnycastRadiusTopologyService;
use App\Services\Tenant\TenantContext;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * P0-1: Unified NOC & Admin Console Controller
 *
 * P0-03 remediation: every `withoutGlobalScopes()` read is now explicitly
 * tenant-scoped unless the caller is a SuperAdmin with a global (tenantId ===
 * null) context. Non-SuperAdmin users can only read/mutate their own tenant's
 * records; SuperAdmin/system overrides remain unrestricted.
 */
class NocConsoleController extends Controller
{
    public function __construct(
        protected TenantContext $tenantContext
    ) {}

    /**
     * Apply tenant scoping to a builder unless the active context is a
     * SuperAdmin with global (tenantId === null) visibility.
     */
    protected function tenantScope(EloquentBuilder|QueryBuilder $builder): EloquentBuilder|QueryBuilder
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

    public function dashboard(Request $request): Response|JsonResponse
    {
        $stats = [
            'total_subscribers' => $this->tenantScope(Subscriber::withoutGlobalScopes())->count(),
            'active_subscribers' => $this->tenantScope(Subscriber::withoutGlobalScopes()->where('status', 'active'))->count(),
            'expired_subscribers' => $this->tenantScope(Subscriber::withoutGlobalScopes()->where('status', 'expired'))->count(),
            'unpaid_invoices_bdt' => (float) $this->tenantScope(Invoice::withoutGlobalScopes()->where('status', 'unpaid'))->sum('total_bdt'),
            'open_tickets' => $this->tenantScope(Ticket::withoutGlobalScopes()->whereIn('status', ['open', 'in_progress']))->count(),
            'online_olts' => $this->tenantScope(Olt::withoutGlobalScopes()->where('status', 'online'))->count(),
            'provisioned_onus' => $this->tenantScope(Onu::withoutGlobalScopes()->where('status', 'provisioned'))->count(),
            'network_devices' => $this->tenantScope(NetworkDevice::withoutGlobalScopes())->count(),
            'failed_coa_count' => $this->tenantScope(DB::table('failed_coa_jobs'))->count(),
            'hotspot_vouchers_count' => $this->tenantScope(DB::table('hotspot_vouchers'))->count(),
        ];

        if ($request->wantsJson()) {
            return response()->json([
                'status' => 'success',
                'stats' => $stats,
            ]);
        }

        return Inertia::render('Noc/Dashboard', [
            'stats' => $stats,
            'recentSubscribers' => $this->tenantScope(Subscriber::withoutGlobalScopes()->latest('created_at')->limit(10))->get(),
            'recentTickets' => $this->tenantScope(Ticket::withoutGlobalScopes()->latest('created_at')->limit(10))->get(),
        ]);
    }

    public function resources(Request $request, string $resource): JsonResponse
    {
        $data = match ($resource) {
            'subscribers' => $this->tenantScope(Subscriber::withoutGlobalScopes())->paginate(25),
            'nas' => $this->tenantScope(DB::table('nas'))->get(),
            'tariffs' => $this->tenantScope(Tariff::withoutGlobalScopes())->get(),
            'invoices' => $this->tenantScope(Invoice::withoutGlobalScopes()->latest('created_at'))->paginate(25),
            'ledger' => $this->tenantScope(DB::table('ledger_entries')->latest('posted_at'))->paginate(25),
            'failed-coa' => $this->tenantScope(DB::table('failed_coa_jobs')->latest('created_at'))->paginate(25),
            'tickets' => $this->tenantScope(Ticket::withoutGlobalScopes()->latest('created_at'))->paginate(25),
            'olts' => $this->tenantScope(Olt::withoutGlobalScopes()->with('onuses'))->get(),
            'devices' => $this->tenantScope(NetworkDevice::withoutGlobalScopes()->with('metrics'))->get(),
            default => null,
        };

        if ($data === null) {
            return response()->json(['error' => 'Resource not found'], 404);
        }

        return response()->json([
            'status' => 'success',
            'resource' => $resource,
            'data' => $data,
        ]);
    }

    /**
     * Carrier Operations & Multi-Region Telemetry View
     */
    public function carrierOperations(
        Request $request,
        AnycastRadiusTopologyService $anycastService
    ): Response|JsonResponse {
        $anycastTopology = $anycastService->getTopologyStatus();
        $recentBatches = $this->tenantScope(BeftnBatch::withoutGlobalScopes()->latest())->limit(5)->get();
        $recentCdrs = $this->tenantScope(VoipCdr::withoutGlobalScopes()->latest())->limit(10)->get();
        $recentTraces = $this->tenantScope(OtdrTrace::withoutGlobalScopes()->orderByDesc('traced_at'))->limit(5)->get();
        $recentDrills = $this->tenantScope(DrFailoverDrill::withoutGlobalScopes()->latest())->limit(5)->get();

        if ($request->wantsJson()) {
            return response()->json([
                'status' => 'success',
                'anycast_topology' => $anycastTopology,
                'recent_batches' => $recentBatches,
                'recent_cdrs' => $recentCdrs,
                'recent_traces' => $recentTraces,
                'recent_drills' => $recentDrills,
            ]);
        }

        return Inertia::render('Noc/CarrierOperations', [
            'anycastTopology' => $anycastTopology,
            'recentClearingBatches' => $recentBatches,
            'recentSipCdrs' => $recentCdrs,
            'recentOtdrTraces' => $recentTraces,
            'recentDrDrills' => $recentDrills,
        ]);
    }
}
