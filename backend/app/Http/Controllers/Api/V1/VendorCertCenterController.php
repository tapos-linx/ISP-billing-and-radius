<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Tenant\TenantContext;
use App\Services\Vendor\VendorCertCenterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * P2-5: Vendor Certification Center Controller
 *
 * Thin controller for vendor certifications, compliance assessments, audits,
 * and scorecards. Delegates to VendorCertCenterService. Tenant-scoped and
 * rate-limited via the api-v1 throttle in routes/api.php.
 */
class VendorCertCenterController extends Controller
{
    public function __construct(
        protected VendorCertCenterService $vendorService,
        protected TenantContext $tenantContext
    ) {}

    /**
     * Register a vendor certification.
     */
    public function registerCertification(Request $request): JsonResponse
    {
        $data = $request->validate([
            'vendor_id' => ['required', 'string', 'max:64'],
            'certification_name' => ['required', 'string', 'max:128'],
            'certification_body' => ['required', 'string', 'max:128'],
            'certification_number' => ['required', 'string', 'max:64'],
            'scope' => ['sometimes', 'string', 'max:256'],
            'issued_date' => ['sometimes', 'date'],
            'expiry_date' => ['sometimes', 'date'],
            'status' => ['sometimes', 'string', 'max:32'],
            'certified_products' => ['sometimes', 'array'],
            'certified_products.*' => ['string', 'max:128'],
            'certified_regions' => ['sometimes', 'array'],
            'certified_regions.*' => ['string', 'max:64'],
            'document_references' => ['sometimes', 'array'],
            'document_references.*' => ['string', 'max:256'],
            'notes' => ['sometimes', 'string'],
        ]);

        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $certification = $this->vendorService->registerCertification($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'certification_id' => $certification->certification_id,
                'vendor_id' => $certification->vendor_id,
                'certification_name' => $certification->certification_name,
                'certification_body' => $certification->certification_body,
                'certification_number' => $certification->certification_number,
                'status' => $certification->status,
                'expiry_date' => $certification->expiry_date?->toDateString(), /* @phpstan-ignore-line */,
                'created_at' => $certification->created_at?->toISOString(), /* @phpstan-ignore-line */,
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Record a compliance assessment.
     */
    public function assessCompliance(Request $request): JsonResponse
    {
        $data = $request->validate([
            'vendor_id' => ['required', 'string', 'max:64'],
            'assessment_type' => ['required', 'string', 'max:64'],
            'standard' => ['required', 'string', 'max:128'],
            'overall_score' => ['required', 'numeric', 'between:0,100'],
            'rating' => ['required', 'string', 'max:32'],
            'criteria_scores' => ['sometimes', 'array'],
            'findings' => ['sometimes', 'array'],
            'recommendations' => ['sometimes', 'array'],
            'assessed_date' => ['sometimes', 'date'],
            'next_assessment_due' => ['sometimes', 'date'],
            'assessor' => ['sometimes', 'string', 'max:128'],
            'status' => ['sometimes', 'string', 'max:32'],
        ]);

        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $assessment = $this->vendorService->assessCompliance($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'assessment_id' => $assessment->assessment_id,
                'vendor_id' => $assessment->vendor_id,
                'assessment_type' => $assessment->assessment_type,
                'standard' => $assessment->standard,
                'overall_score' => (float) $assessment->overall_score,
                'rating' => $assessment->rating,
                'assessed_date' => $assessment->assessed_date?->toDateString(), /* @phpstan-ignore-line */,
                'next_assessment_due' => $assessment->next_assessment_due?->toDateString(), /* @phpstan-ignore-line */,
                'status' => $assessment->status,
                'created_at' => $assessment->created_at?->toISOString(), /* @phpstan-ignore-line */,
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Record a vendor audit trail entry.
     */
    public function recordAudit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'vendor_id' => ['required', 'string', 'max:64'],
            'audit_type' => ['required', 'string', 'max:64'],
            'title' => ['required', 'string', 'max:256'],
            'description' => ['sometimes', 'string'],
            'audit_date' => ['sometimes', 'date'],
            'auditor' => ['sometimes', 'string', 'max:128'],
            'outcome' => ['sometimes', 'string', 'max:32'],
            'findings' => ['sometimes', 'array'],
            'corrective_actions' => ['sometimes', 'array'],
            'follow_up_date' => ['sometimes', 'date'],
        ]);

        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $audit = $this->vendorService->recordAudit($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'audit_id' => $audit->audit_id,
                'vendor_id' => $audit->vendor_id,
                'audit_type' => $audit->audit_type,
                'title' => $audit->title,
                'audit_date' => $audit->audit_date?->toDateString(), /* @phpstan-ignore-line */,
                'outcome' => $audit->outcome,
                'created_at' => $audit->created_at?->toISOString(), /* @phpstan-ignore-line */,
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Create a vendor performance scorecard.
     */
    public function createScorecard(Request $request): JsonResponse
    {
        $data = $request->validate([
            'vendor_id' => ['required', 'string', 'max:64'],
            'period' => ['required', 'string', 'max:16'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date'],
            'overall_score' => ['required', 'numeric', 'between:0,100'],
            'delivery_score' => ['sometimes', 'numeric', 'between:0,100'],
            'quality_score' => ['sometimes', 'numeric', 'between:0,100'],
            'support_score' => ['sometimes', 'numeric', 'between:0,100'],
            'cost_score' => ['sometimes', 'numeric', 'between:0,100'],
            'innovation_score' => ['sometimes', 'numeric', 'between:0,100'],
            'kpi_details' => ['sometimes', 'array'],
            'trend_analysis' => ['sometimes', 'array'],
            'rating' => ['required', 'string', 'max:32'],
            'executive_summary' => ['sometimes', 'string'],
        ]);

        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $scorecard = $this->vendorService->createScorecard($tenantId, $data);

        return response()->json([
            'status' => 'success',
            'data' => [
                'scorecard_id' => $scorecard->scorecard_id,
                'vendor_id' => $scorecard->vendor_id,
                'period' => $scorecard->period,
                'period_start' => $scorecard->period_start?->toDateString(), /* @phpstan-ignore-line */,
                'period_end' => $scorecard->period_end?->toDateString(), /* @phpstan-ignore-line */,
                'overall_score' => (float) $scorecard->overall_score,
                'rating' => $scorecard->rating,
                'created_at' => $scorecard->created_at?->toISOString(), /* @phpstan-ignore-line */,
            ],
            'error' => null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Get certifications expiring within N days.
     */
    public function expiring(Request $request): JsonResponse
    {
        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);
        $days = (int) $request->query('days', 30);

        $result = $this->vendorService->getExpiringCertifications($tenantId, $days);

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'error' => null,
        ]);
    }

    /**
     * Get a vendor dashboard roll-up.
     */
    public function dashboard(string $vendorId): JsonResponse
    {
        $tenantId = (int) ($this->tenantContext->getTenantId() ?? 1);

        $result = $this->vendorService->getVendorDashboard($tenantId, $vendorId);

        return response()->json([
            'status' => 'success',
            'data' => $result,
            'error' => null,
        ]);
    }
}
