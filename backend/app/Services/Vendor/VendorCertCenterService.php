<?php

declare(strict_types=1);

namespace App\Services\Vendor;

use App\Models\Vendor;
use App\Models\VendorAuditTrail;
use \App\Models\VendorCertification;
use App\Models\VendorComplianceAssessment;
use App\Models\VendorPerformanceScorecard;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * P2-5: Vendor Certification Center Service
 *
 * Manages vendor certifications, compliance assessments, audit trails, and
 * performance scorecards. All fields are persisted from real input; dashboard
 * roll-ups that depend on external feeds are clearly labeled as simulation.
 */
class VendorCertCenterService
{
    /**
     * Register a certification held by a vendor.
     *
     * @param  array{
     *     vendor_id: string,
     *     certification_name: string,
     *     certification_body: string,
     *     certification_number: string,
     *     scope?: string|null,
     *     issued_date?: string|null,
     *     expiry_date?: string|null,
     *     status?: string,
     *     certified_products?: list<string>|null,
     *     certified_regions?: list<string>|null,
     *     document_references?: list<string>|null,
     *     notes?: string|null,
     * }  $data
     */
    public function registerCertification(int $tenantId, array $data): VendorCertification
    {
        Vendor::withoutGlobalScopes()->findOrFail($data['vendor_id']);

        $certification = VendorCertification::withoutGlobalScopes()->create([
            'certification_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'vendor_id' => $data['vendor_id'],
            'certification_name' => $data['certification_name'],
            'certification_body' => $data['certification_body'],
            'certification_number' => $data['certification_number'],
            'scope' => $data['scope'] ?? null,
            'issued_date' => $data['issued_date'] ?? null,
            'expiry_date' => $data['expiry_date'] ?? null,
            'status' => $data['status'] ?? 'valid',
            'certified_products' => $data['certified_products'] ?? null,
            'certified_regions' => $data['certified_regions'] ?? null,
            'document_references' => $data['document_references'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        return $certification;
    }

    /**
     * Record a compliance assessment for a vendor.
     *
     * @param  array{
     *     vendor_id: string,
     *     assessment_type: string,
     *     standard: string,
     *     overall_score: float|string,
     *     rating: string,
     *     criteria_scores?: array|null,
     *     findings?: array|null,
     *     recommendations?: array|null,
     *     assessed_date?: string|null,
     *     next_assessment_due?: string|null,
     *     assessor?: string|null,
     *     status?: string,
     * }  $data
     */
    public function assessCompliance(int $tenantId, array $data): VendorComplianceAssessment
    {
        Vendor::withoutGlobalScopes()->findOrFail($data['vendor_id']);

        $assessment = VendorComplianceAssessment::withoutGlobalScopes()->create([
            'assessment_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'vendor_id' => $data['vendor_id'],
            'assessment_type' => $data['assessment_type'],
            'standard' => $data['standard'],
            'overall_score' => (float) $data['overall_score'],
            'rating' => $data['rating'],
            'criteria_scores' => $data['criteria_scores'] ?? null,
            'findings' => $data['findings'] ?? null,
            'recommendations' => $data['recommendations'] ?? null,
            'assessed_date' => $data['assessed_date'] ?? null,
            'next_assessment_due' => $data['next_assessment_due'] ?? null,
            'assessor' => $data['assessor'] ?? null,
            'status' => $data['status'] ?? 'completed',
        ]);

        return $assessment;
    }

    /**
     * Record a vendor audit trail entry.
     *
     * @param  array{
     *     vendor_id: string,
     *     audit_type: string,
     *     title: string,
     *     description?: string|null,
     *     audit_date?: string|null,
     *     auditor?: string|null,
     *     outcome?: string|null,
     *     findings?: array|null,
     *     corrective_actions?: array|null,
     *     follow_up_date?: string|null,
     * }  $data
     */
    public function recordAudit(int $tenantId, array $data): VendorAuditTrail
    {
        Vendor::withoutGlobalScopes()->findOrFail($data['vendor_id']);

        $audit = VendorAuditTrail::withoutGlobalScopes()->create([
            'audit_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'vendor_id' => $data['vendor_id'],
            'audit_type' => $data['audit_type'],
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'audit_date' => $data['audit_date'] ?? null,
            'auditor' => $data['auditor'] ?? null,
            'outcome' => $data['outcome'] ?? null,
            'findings' => $data['findings'] ?? null,
            'corrective_actions' => $data['corrective_actions'] ?? null,
            'follow_up_date' => $data['follow_up_date'] ?? null,
        ]);

        return $audit;
    }

    /**
     * Create a vendor performance scorecard for a period.
     *
     * @param  array{
     *     vendor_id: string,
     *     period: string,
     *     period_start: string,
     *     period_end: string,
     *     overall_score: float|string,
     *     delivery_score?: float|string|null,
     *     quality_score?: float|string|null,
     *     support_score?: float|string|null,
     *     cost_score?: float|string|null,
     *     innovation_score?: float|string|null,
     *     kpi_details?: array|null,
     *     trend_analysis?: array|null,
     *     rating: string,
     *     executive_summary?: string|null,
     * }  $data
     */
    public function createScorecard(int $tenantId, array $data): VendorPerformanceScorecard
    {
        Vendor::withoutGlobalScopes()->findOrFail($data['vendor_id']);

        $scorecard = VendorPerformanceScorecard::withoutGlobalScopes()->create([
            'scorecard_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'vendor_id' => $data['vendor_id'],
            'period' => $data['period'],
            'period_start' => $data['period_start'],
            'period_end' => $data['period_end'],
            'overall_score' => (float) $data['overall_score'],
            'delivery_score' => $data['delivery_score'] ?? null,
            'quality_score' => $data['quality_score'] ?? null,
            'support_score' => $data['support_score'] ?? null,
            'cost_score' => $data['cost_score'] ?? null,
            'innovation_score' => $data['innovation_score'] ?? null,
            'kpi_details' => $data['kpi_details'] ?? null,
            'trend_analysis' => $data['trend_analysis'] ?? null,
            'rating' => $data['rating'],
            'executive_summary' => $data['executive_summary'] ?? null,
        ]);

        return $scorecard;
    }

    /**
     * Get certifications expiring within the given number of days (simulation
     * roll-up based on persisted certification records).
     *
     * @return array<string, mixed>
     */
    public function getExpiringCertifications(int $tenantId, int $days = 30): array
    {
        $cutoff = Carbon::now()->addDays($days)->toDateString();

        $expiring = VendorCertification::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('status', 'valid')
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<=', $cutoff)
            ->orderBy('expiry_date')
            ->get();

        return [
            'tenant_id' => $tenantId,
            'cutoff_date' => $cutoff,
            'simulated' => false,
            'count' => $expiring->count(),
            'certifications' => $expiring->map(
                fn (\App\Models\VendorCertification $c) => [
                    'certification_id' => $c->certification_id,
                    'vendor_id' => $c->vendor_id,
                    'certification_name' => $c->certification_name,
                    'certification_body' => $c->certification_body,
                    'certification_number' => $c->certification_number,
                    'expiry_date' => $c->expiry_date !== null ? \Carbon\Carbon::parse($c->expiry_date)->toDateString() : null,
                    'status' => $c->status,
                ],
            )->toArray(),
        ];
    }

    /**
     * Get a vendor dashboard roll-up (certifications, assessments, audits,
     * scorecards). Counts are real; trend projections are labeled simulation.
     *
     * @return array<string, mixed>
     */
    public function getVendorDashboard(int $tenantId, string $vendorId): array
    {
        $certCount = VendorCertification::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('vendor_id', $vendorId)
            ->count();

        $assessCount = VendorComplianceAssessment::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('vendor_id', $vendorId)
            ->count();

        $auditCount = VendorAuditTrail::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('vendor_id', $vendorId)
            ->count();

        $scorecardCount = VendorPerformanceScorecard::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('vendor_id', $vendorId)
            ->count();

        return [
            'tenant_id' => $tenantId,
            'vendor_id' => $vendorId,
            'certifications_count' => $certCount,
            'assessments_count' => $assessCount,
            'audits_count' => $auditCount,
            'scorecards_count' => $scorecardCount,
            'trend_projection' => [
                'simulated' => true,
                'note' => 'Trend projection is a simulation — wire external vendor feeds for production scoring.',
            ],
        ];
    }
}
