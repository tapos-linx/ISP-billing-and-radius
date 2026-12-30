<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Services\Olt\OltTelemetryNormalizer;
use App\Services\Olt\OnuFaultClassifierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * SPEC-04: Multi-vendor OLT/ONU telemetry ingestion & fault classification API.
 */
final class OltTelemetryController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        private readonly OnuFaultClassifierService $classifierService,
    ) {}

    public function ingest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vendor' => ['required', 'string', Rule::in(OltTelemetryNormalizer::SUPPORTED_VENDORS)],
            'payload' => ['required', 'array'],
            'payload.serial_number' => ['nullable', 'string', 'max:64'],
            'payload.onu_serial' => ['nullable', 'string', 'max:64'],
            'payload.sn' => ['nullable', 'string', 'max:64'],
            'payload.ont_sn' => ['nullable', 'string', 'max:64'],
            'payload.mac' => ['nullable', 'string', 'max:64'],
            'payload.pon_port' => ['nullable', 'string', 'max:32'],
            'payload.port' => ['nullable', 'string', 'max:32'],
            'payload.interface' => ['nullable', 'string', 'max:32'],
            'payload.last_down_cause' => ['nullable', 'string', 'max:64'],
            'payload.down_cause' => ['nullable', 'string', 'max:64'],
            'payload.dereg_reason' => ['nullable', 'string', 'max:64'],
            'payload.alarm_code' => ['nullable', 'string', 'max:64'],
            'payload.trap_cause' => ['nullable', 'string', 'max:64'],
            'payload.status' => ['nullable', 'string', 'max:24'],
            'payload.onu_status' => ['nullable', 'string', 'max:24'],
            'payload.olt_id' => ['nullable', 'integer', 'min:0'],
            'payload.onu_id' => ['nullable', 'integer', 'min:0'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
            'sibling_down_causes' => ['nullable', 'array'],
            'sibling_down_causes.*' => ['string', 'max:64'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);

        try {
            $result = $this->classifierService->ingestAndClassify(
                tenantId: $tenantId,
                vendor: (string) $validated['vendor'],
                rawPayload: $validated['payload'],
                idempotencyKey: isset($validated['idempotency_key']) ? (string) $validated['idempotency_key'] : null,
                siblingDownCauses: $validated['sibling_down_causes'] ?? [],
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'Invalid Input', 'message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json(
            ['status' => 'success', 'data' => $result],
            $result['idempotent_replay'] ? Response::HTTP_OK : Response::HTTP_CREATED
        );
    }

    public function faults(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fault_type' => ['nullable', 'string', 'in:dying_gasp,fiber_cut,signal_degraded,unknown'],
            'vendor' => ['nullable', 'string', Rule::in(OltTelemetryNormalizer::SUPPORTED_VENDORS)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $items = $this->classifierService->listFaultEvents(
            tenantId: $tenantId,
            faultType: isset($validated['fault_type']) ? (string) $validated['fault_type'] : null,
            vendor: isset($validated['vendor']) ? (string) $validated['vendor'] : null,
            limit: (int) ($validated['limit'] ?? 100),
        );

        return response()->json(['status' => 'success', 'data' => $items]);
    }
}
