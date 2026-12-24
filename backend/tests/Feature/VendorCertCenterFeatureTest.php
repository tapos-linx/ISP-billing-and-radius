<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Vendor;
use App\Models\VendorCertification;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuthenticatesApiUsers;
use Tests\TestCase;

/**
 * P2-25: Vendor Certification Center feature coverage.
 *
 * Note: in RbacService only SuperAdmin holds `vendors.manage` / `vendors.view`
 * today, so the happy-path actors are SuperAdmin scoped to a tenant.
 */
class VendorCertCenterFeatureTest extends TestCase
{
    use AuthenticatesApiUsers;
    use DatabaseTransactions;

    private Vendor $vendor1;

    private Vendor $vendor2;

    protected function setUp(): void
    {
        parent::setUp();
        app(TenantContext::class)->reset();

        $now = now();
        DB::table('tenants')->insertOrIgnore([
            ['id' => 1, 'name' => 'Tenant 1', 'slug' => 'tenant-1', 'type' => 'carrier', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Tenant 2', 'slug' => 'tenant-2', 'type' => 'reseller', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
        ]);
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SELECT setval(pg_get_serial_sequence('tenants', 'id'), COALESCE((SELECT MAX(id) FROM tenants), 1))");
        }

        $this->vendor1 = Vendor::withoutGlobalScopes()->create([
            'vendor_code' => 'VND-T1-'.Str::upper(Str::random(6)),
            'vendor_name' => 'Tenant 1 Vendor',
            'tenant_id' => 1,
            'is_active' => true,
        ]);

        $this->vendor2 = Vendor::withoutGlobalScopes()->create([
            'vendor_code' => 'VND-T2-'.Str::upper(Str::random(6)),
            'vendor_name' => 'Tenant 2 Vendor',
            'tenant_id' => 2,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function certificationPayload(int $vendorId, int $expiresInDays = 10): array
    {
        return [
            'vendor_id' => (string) $vendorId,
            'certification_name' => 'ISO 9001:2015',
            'certification_body' => 'International Organization for Standardization',
            'certification_number' => 'ISO-'.Str::upper(Str::random(10)),
            'scope' => 'Design, supply and support of OLT/ONU equipment',
            'issued_date' => now()->subYear()->toDateString(),
            'expiry_date' => now()->addDays($expiresInDays)->toDateString(),
            'certified_products' => ['OLT-X1', 'ONU-G2'],
            'certified_regions' => ['BD'],
            'document_references' => ['s3://compliance/iso-9001.pdf'],
            'notes' => 'Recertification audit scheduled',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function assessmentPayload(int $vendorId): array
    {
        return [
            'vendor_id' => (string) $vendorId,
            'assessment_type' => 'annual',
            'standard' => 'ISO 27001',
            'overall_score' => 88.5,
            'rating' => 'A',
            'criteria_scores' => ['security' => 90, 'documentation' => 87.5],
            'findings' => ['Minor documentation gaps'],
            'recommendations' => ['Refresh incident response plan'],
            'assessed_date' => now()->toDateString(),
            'next_assessment_due' => now()->addYear()->toDateString(),
            'assessor' => 'Internal Audit Team',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function auditPayload(int $vendorId): array
    {
        return [
            'vendor_id' => (string) $vendorId,
            'audit_type' => 'compliance',
            'title' => 'Quarterly compliance audit',
            'description' => 'Audit of vendor compliance evidence',
            'audit_date' => now()->toDateString(),
            'auditor' => 'Compliance Officer',
            'outcome' => 'passed',
            'findings' => ['All controls evidenced'],
            'corrective_actions' => [],
            'follow_up_date' => now()->addMonths(3)->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scorecardPayload(int $vendorId): array
    {
        return [
            'vendor_id' => (string) $vendorId,
            'period' => '2026-Q4',
            'period_start' => now()->startOfQuarter()->toDateString(),
            'period_end' => now()->startOfQuarter()->addMonths(2)->endOfMonth()->toDateString(),
            'overall_score' => 91.25,
            'delivery_score' => 93,
            'quality_score' => 90,
            'support_score' => 88,
            'cost_score' => 85,
            'innovation_score' => 80,
            'kpi_details' => ['on_time_delivery' => 96.5],
            'trend_analysis' => ['direction' => 'up'],
            'rating' => 'A',
            'executive_summary' => 'Strong quarter with improved delivery.',
        ];
    }

    public function test_unauthenticated_user_cannot_access_vendor_cert_endpoints(): void
    {
        $vendorId = (string) $this->vendor1->id;

        $this->postJson('/api/v1/vendor-cert/certifications', [])->assertStatus(401);
        $this->postJson('/api/v1/vendor-cert/assessments', [])->assertStatus(401);
        $this->postJson('/api/v1/vendor-cert/audits', [])->assertStatus(401);
        $this->postJson('/api/v1/vendor-cert/scorecards', [])->assertStatus(401);
        $this->getJson('/api/v1/vendor-cert/expiring')->assertStatus(401);
        $this->getJson('/api/v1/vendor-cert/dashboard/'.$vendorId)->assertStatus(401);
    }

    public function test_role_without_vendors_manage_cannot_write_vendor_records(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_NOC_ENGINEER, 1);

        $this->postJson('/api/v1/vendor-cert/certifications', $this->certificationPayload((int) $this->vendor1->id), $headers)
            ->assertStatus(403);
        $this->postJson('/api/v1/vendor-cert/assessments', $this->assessmentPayload((int) $this->vendor1->id), $headers)
            ->assertStatus(403);
        $this->postJson('/api/v1/vendor-cert/audits', $this->auditPayload((int) $this->vendor1->id), $headers)
            ->assertStatus(403);
        $this->postJson('/api/v1/vendor-cert/scorecards', $this->scorecardPayload((int) $this->vendor1->id), $headers)
            ->assertStatus(403);
    }

    public function test_role_without_vendors_view_cannot_read_vendor_records(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_NOC_ENGINEER, 1);

        $this->getJson('/api/v1/vendor-cert/expiring', $headers)->assertStatus(403);
        $this->getJson('/api/v1/vendor-cert/dashboard/'.(string) $this->vendor1->id, $headers)->assertStatus(403);
    }

    public function test_tenant_admin_cannot_write_vendor_records(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 1);

        $this->postJson('/api/v1/vendor-cert/certifications', $this->certificationPayload((int) $this->vendor1->id), $headers)
            ->assertStatus(403);

        $this->assertSame(0, VendorCertification::withoutGlobalScopes()->where('vendor_id', $this->vendor1->id)->count());
    }

    public function test_non_super_admin_cannot_forge_tenant_id_on_vendor_certificate_write(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_TENANT_ADMIN, 2);

        $this->postJson('/api/v1/vendor-cert/certifications', array_merge(
            $this->certificationPayload((int) $this->vendor1->id),
            ['tenant_id' => 1]
        ), $headers)->assertStatus(403);

        $this->assertSame(0, VendorCertification::withoutGlobalScopes()->where('tenant_id', 1)->count());
    }

    public function test_vendor_cert_validation_fails_with_422_on_invalid_data(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 1);

        // Missing required certification fields.
        $this->postJson('/api/v1/vendor-cert/certifications', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/vendor-cert/certifications', [
            'vendor_id' => (string) $this->vendor1->id,
            'certification_name' => 'ISO 9001',
            'certification_body' => 'ISO',
            'certification_number' => 'ISO-BAD-DATE',
            'issued_date' => 'not-a-date',
            'expiry_date' => 'not-a-date',
        ], $headers)->assertStatus(422);

        // Missing assessment fields and score out of range.
        $this->postJson('/api/v1/vendor-cert/assessments', [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/vendor-cert/assessments', array_merge(
            $this->assessmentPayload((int) $this->vendor1->id),
            ['overall_score' => 150]
        ), $headers)->assertStatus(422);

        // Missing audit fields.
        $this->postJson('/api/v1/vendor-cert/audits', [
            'vendor_id' => (string) $this->vendor1->id,
        ], $headers)->assertStatus(422);

        // Missing scorecard fields and negative score.
        $this->postJson('/api/v1/vendor-cert/scorecards', [
            'vendor_id' => (string) $this->vendor1->id,
        ], $headers)->assertStatus(422);
        $this->postJson('/api/v1/vendor-cert/scorecards', array_merge(
            $this->scorecardPayload((int) $this->vendor1->id),
            ['overall_score' => -5]
        ), $headers)->assertStatus(422);
    }

    public function test_vendor_cert_full_lifecycle(): void
    {
        $headers = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 1);
        $vendorId = (string) $this->vendor1->id;

        // Certification
        $certification = $this->postJson('/api/v1/vendor-cert/certifications', $this->certificationPayload((int) $this->vendor1->id), $headers);
        $certification->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.certification_id', fn ($val) => is_string($val) && $val !== '')
            ->assertJsonPath('data.vendor_id', fn ($val) => (string) $val === $vendorId)
            ->assertJsonPath('data.certification_name', 'ISO 9001:2015')
            ->assertJsonPath('data.certification_body', 'International Organization for Standardization')
            ->assertJsonPath('data.status', 'valid')
            ->assertJsonPath('data.expiry_date', fn ($val) => is_string($val))
            ->assertJsonPath('error', null);

        $certificationId = (string) $certification->json('data.certification_id');

        // Compliance assessment
        $this->postJson('/api/v1/vendor-cert/assessments', $this->assessmentPayload((int) $this->vendor1->id), $headers)
            ->assertStatus(201)
            ->assertJsonPath('data.assessment_id', fn ($val) => is_string($val) && $val !== '')
            ->assertJsonPath('data.vendor_id', fn ($val) => (string) $val === $vendorId)
            ->assertJsonPath('data.assessment_type', 'annual')
            ->assertJsonPath('data.standard', 'ISO 27001')
            ->assertJsonPath('data.overall_score', fn ($val) => (float) $val === 88.5)
            ->assertJsonPath('data.rating', 'A')
            ->assertJsonPath('data.status', 'completed');

        // Audit trail
        $this->postJson('/api/v1/vendor-cert/audits', $this->auditPayload((int) $this->vendor1->id), $headers)
            ->assertStatus(201)
            ->assertJsonPath('data.audit_id', fn ($val) => is_string($val) && $val !== '')
            ->assertJsonPath('data.vendor_id', fn ($val) => (string) $val === $vendorId)
            ->assertJsonPath('data.audit_type', 'compliance')
            ->assertJsonPath('data.title', 'Quarterly compliance audit')
            ->assertJsonPath('data.outcome', 'passed')
            ->assertJsonPath('data.audit_date', fn ($val) => is_string($val));

        // Performance scorecard
        $this->postJson('/api/v1/vendor-cert/scorecards', $this->scorecardPayload((int) $this->vendor1->id), $headers)
            ->assertStatus(201)
            ->assertJsonPath('data.scorecard_id', fn ($val) => is_string($val) && $val !== '')
            ->assertJsonPath('data.vendor_id', fn ($val) => (string) $val === $vendorId)
            ->assertJsonPath('data.period', '2026-Q4')
            ->assertJsonPath('data.overall_score', fn ($val) => (float) $val === 91.25)
            ->assertJsonPath('data.rating', 'A');

        // Expiring certifications within 30 days
        $this->getJson('/api/v1/vendor-cert/expiring?days=30', $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.simulated', false)
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.certifications.0.certification_id', $certificationId)
            ->assertJsonPath('data.certifications.0.vendor_id', fn ($val) => (string) $val === $vendorId)
            ->assertJsonPath('data.certifications.0.status', 'valid');

        // Vendor dashboard roll-up
        $this->getJson('/api/v1/vendor-cert/dashboard/'.$vendorId, $headers)
            ->assertStatus(200)
            ->assertJsonPath('data.tenant_id', 1)
            ->assertJsonPath('data.vendor_id', fn ($val) => (string) $val === $vendorId)
            ->assertJsonPath('data.certifications_count', 1)
            ->assertJsonPath('data.assessments_count', 1)
            ->assertJsonPath('data.audits_count', 1)
            ->assertJsonPath('data.scorecards_count', 1)
            ->assertJsonPath('data.trend_projection.simulated', true);
    }

    public function test_expiring_and_dashboard_are_tenant_isolated(): void
    {
        $headersTenant1 = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 1);
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 2);

        $cert1 = $this->postJson('/api/v1/vendor-cert/certifications', $this->certificationPayload((int) $this->vendor1->id, 5), $headersTenant1);
        $cert1->assertStatus(201);
        $cert1Id = (string) $cert1->json('data.certification_id');

        $cert2 = $this->postJson('/api/v1/vendor-cert/certifications', $this->certificationPayload((int) $this->vendor2->id, 5), $headersTenant2);
        $cert2->assertStatus(201);
        $cert2Id = (string) $cert2->json('data.certification_id');

        $tenant1Expiring = $this->getJson('/api/v1/vendor-cert/expiring?days=30', $headersTenant1)->assertStatus(200);
        $tenant1Rows = $tenant1Expiring->json('data.certifications');
        $this->assertIsArray($tenant1Rows);
        $this->assertCount(1, $tenant1Rows);
        $this->assertSame($cert1Id, $tenant1Rows[0]['certification_id']);

        $tenant2Expiring = $this->getJson('/api/v1/vendor-cert/expiring?days=30', $headersTenant2)->assertStatus(200);
        $tenant2Rows = $tenant2Expiring->json('data.certifications');
        $this->assertIsArray($tenant2Rows);
        $this->assertCount(1, $tenant2Rows);
        $this->assertSame($cert2Id, $tenant2Rows[0]['certification_id']);
        $this->assertNotSame($cert1Id, $tenant2Rows[0]['certification_id']);
    }

    public function test_tenant_2_dashboard_cannot_count_tenant_1_records(): void
    {
        $headersTenant1 = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 1);
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 2);

        $this->postJson('/api/v1/vendor-cert/certifications', $this->certificationPayload((int) $this->vendor1->id), $headersTenant1)->assertStatus(201);
        $this->postJson('/api/v1/vendor-cert/assessments', $this->assessmentPayload((int) $this->vendor1->id), $headersTenant1)->assertStatus(201);
        $this->postJson('/api/v1/vendor-cert/audits', $this->auditPayload((int) $this->vendor1->id), $headersTenant1)->assertStatus(201);
        $this->postJson('/api/v1/vendor-cert/scorecards', $this->scorecardPayload((int) $this->vendor1->id), $headersTenant1)->assertStatus(201);

        // Tenant 2 asking for Tenant 1's vendor sees zero tenant-2 records.
        $this->getJson('/api/v1/vendor-cert/dashboard/'.(string) $this->vendor1->id, $headersTenant2)
            ->assertStatus(200)
            ->assertJsonPath('data.tenant_id', 2)
            ->assertJsonPath('data.certifications_count', 0)
            ->assertJsonPath('data.assessments_count', 0)
            ->assertJsonPath('data.audits_count', 0)
            ->assertJsonPath('data.scorecards_count', 0);

        // Tenant 1 still sees its own four records.
        $this->getJson('/api/v1/vendor-cert/dashboard/'.(string) $this->vendor1->id, $headersTenant1)
            ->assertStatus(200)
            ->assertJsonPath('data.certifications_count', 1)
            ->assertJsonPath('data.assessments_count', 1)
            ->assertJsonPath('data.audits_count', 1)
            ->assertJsonPath('data.scorecards_count', 1);
    }

    public function test_vendor_writes_are_stamped_with_acting_tenant(): void
    {
        $headersTenant1 = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 1);
        $headersTenant2 = $this->apiAuthHeaders(RbacService::ROLE_SUPER_ADMIN, 2);

        $created = $this->postJson('/api/v1/vendor-cert/certifications', $this->certificationPayload((int) $this->vendor2->id, 3), $headersTenant2);
        $created->assertStatus(201);
        $certificationId = (string) $created->json('data.certification_id');

        $storedTenantId = VendorCertification::withoutGlobalScopes()
            ->where('certification_id', $certificationId)
            ->value('tenant_id');

        $this->assertSame(2, (int) $storedTenantId);

        // Tenant 1 must not see the Tenant 2 certification.
        $tenant1Rows = $this->getJson('/api/v1/vendor-cert/expiring?days=30', $headersTenant1)
            ->assertStatus(200)
            ->json('data.certifications');

        $this->assertIsArray($tenant1Rows);
        $this->assertCount(0, $tenant1Rows);
    }
}
