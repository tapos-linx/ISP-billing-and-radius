<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesStrictTenantContext;
use App\Http\Controllers\Controller;
use App\Services\Compliance\BtrcComplianceService;
use App\Services\Compliance\LawfulReportSigningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * SPEC-05: Tenant-scoped BTRC compliance, CGNAT lookup, Ed25519 signing, DIS export & 5% VAT API.
 */
final class BtrcComplianceController extends Controller
{
    use ResolvesStrictTenantContext;

    public function __construct(
        private readonly BtrcComplianceService $complianceService,
        private readonly LawfulReportSigningService $signingService,
    ) {}

    public function cgnatLookup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'public_ip' => ['required', 'ip'],
            'timestamp' => ['required', 'string'],
            'port' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);

        $match = $this->complianceService->lookupCgnatSession(
            tenantId: $tenantId,
            publicIp: (string) $validated['public_ip'],
            timestamp: (string) $validated['timestamp'],
            port: isset($validated['port']) ? (int) $validated['port'] : null,
        );

        if ($match === null) {
            return response()->json(['error' => 'Not Found', 'message' => 'No matching CGNAT session found.'], Response::HTTP_NOT_FOUND);
        }

        return response()->json(['status' => 'success', 'data' => $match]);
    }

    public function signReport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'report_type' => ['required', 'string', 'in:lawful_ip_lookup,btrc_dis_export,vat_summary'],
            'payload' => ['required', 'array'],
            'row_count' => ['nullable', 'integer', 'min:0'],
            'period_start' => ['nullable', 'string'],
            'period_end' => ['nullable', 'string'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $user = Auth::user();

        try {
            $signed = $this->signingService->signAndAudit(
                tenantId: $tenantId,
                reportType: (string) $validated['report_type'],
                payload: $validated['payload'],
                rowCount: (int) ($validated['row_count'] ?? 0),
                periodStart: isset($validated['period_start']) ? (string) $validated['period_start'] : null,
                periodEnd: isset($validated['period_end']) ? (string) $validated['period_end'] : null,
                generatedBy: $user !== null ? (int) $user->id : null,
            );
        } catch (RuntimeException $e) {
            return response()->json(['error' => 'Signing Unavailable', 'message' => $e->getMessage()], Response::HTTP_SERVICE_UNAVAILABLE);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'Invalid Input', 'message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json(['status' => 'success', 'data' => $signed], Response::HTTP_CREATED);
    }

    public function verifyReport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'payload' => ['required', 'array'],
            'signature_ed25519' => ['required', 'string'],
            'public_key_b64' => ['required', 'string'],
        ]);

        $valid = $this->signingService->verifyPayload(
            payload: $validated['payload'],
            signatureB64: (string) $validated['signature_ed25519'],
            publicKeyB64: (string) $validated['public_key_b64'],
        );

        return response()->json(['status' => 'success', 'data' => ['valid' => $valid]]);
    }

    public function disExport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'chunk_size' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'after_subscriber_id' => ['nullable', 'string', 'max:64'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $chunk = $this->complianceService->exportDisChunk(
            tenantId: $tenantId,
            chunkSize: (int) ($validated['chunk_size'] ?? 100),
            afterSubscriberId: isset($validated['after_subscriber_id']) ? (string) $validated['after_subscriber_id'] : null,
        );

        return response()->json(['status' => 'success', 'data' => $chunk]);
    }

    public function vatSummary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period_start' => ['required', 'string'],
            'period_end' => ['required', 'string'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $tenantId = $this->resolveStrictTenantId($request, $validated['tenant_id'] ?? null);
        $summary = $this->complianceService->summarizeVat5Percent(
            tenantId: $tenantId,
            periodStart: (string) $validated['period_start'],
            periodEnd: (string) $validated['period_end'],
        );

        return response()->json(['status' => 'success', 'data' => $summary]);
    }
}
