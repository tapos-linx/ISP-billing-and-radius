<?php

declare(strict_types=1);

namespace Tests\Feature\Compliance;

use App\Models\Tenant;
use App\Services\Compliance\BtrcComplianceService;
use App\Services\Compliance\LawfulReportSigningService;
use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

final class Spec05BtrcComplianceTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA;

    private int $tenantB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = (int) Tenant::query()->create([
            'name' => 'SPEC05 Tenant A',
            'slug' => 'spec05-a-'.Str::random(6),
            'domain' => 'spec05-a-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;

        $this->tenantB = (int) Tenant::query()->create([
            'name' => 'SPEC05 Tenant B',
            'slug' => 'spec05-b-'.Str::random(6),
            'domain' => 'spec05-b-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;
    }

    public function test_cgnat_session_lookup_matches_port_and_time_window_and_isolates_tenants(): void
    {
        $subId = (string) Str::uuid();
        $started = Carbon::parse('2026-12-15 10:00:00');
        $ended = Carbon::parse('2026-12-15 12:00:00');

        DB::transaction(function () use ($subId, $started, $ended): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('cgnat_session_logs')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenantA,
                'subscriber_id' => $subId,
                'username' => 'cgnat_u1',
                'public_ip' => '203.0.113.10',
                'public_port_start' => 10000,
                'public_port_end' => 10999,
                'private_ip' => '100.64.1.25',
                'session_started_at' => $started,
                'session_ended_at' => $ended,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $svc = app(BtrcComplianceService::class);

        $hit = $svc->lookupCgnatSession($this->tenantA, '203.0.113.10', '2026-12-15 11:00:00', 10500);
        $this->assertNotNull($hit);
        $this->assertSame($subId, $hit['subscriber_id']);
        $this->assertSame('cgnat_u1', $hit['username']);

        // Miss: port out of range
        $this->assertNull($svc->lookupCgnatSession($this->tenantA, '203.0.113.10', '2026-12-15 11:00:00', 12000));
        // Miss: timestamp outside window
        $this->assertNull($svc->lookupCgnatSession($this->tenantA, '203.0.113.10', '2026-12-15 13:00:00', 10500));
        // Cross-tenant isolation: tenant B sees nothing
        $this->assertNull($svc->lookupCgnatSession($this->tenantB, '203.0.113.10', '2026-12-15 11:00:00', 10500));

        $this->expectException(InvalidArgumentException::class);
        $svc->lookupCgnatSession($this->tenantA, 'not-an-ip', '2026-12-15 11:00:00');
    }

    public function test_ed25519_signed_report_verifies_and_rejects_tampered_payload(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretB64 = base64_encode(sodium_crypto_sign_secretkey($keypair));

        $payload = ['b' => 2, 'a' => 'lawful-lookup', 'ip' => '203.0.113.10'];
        $signer = app(LawfulReportSigningService::class);

        $signed = $signer->signAndAudit(
            tenantId: $this->tenantA,
            reportType: 'lawful_ip_lookup',
            payload: $payload,
            rowCount: 1,
            secretKeyB64: $secretB64,
        );

        $this->assertSame(64, strlen($signed['payload_sha256']));
        // Reordered keys still verify because canonical JSON sorts keys deterministically.
        $this->assertTrue($signer->verifyPayload(
            ['ip' => '203.0.113.10', 'a' => 'lawful-lookup', 'b' => 2],
            $signed['signature_ed25519'],
            $signed['public_key_b64']
        ));
        // Tampered payload fails verification.
        $this->assertFalse($signer->verifyPayload(
            ['ip' => '203.0.113.99', 'a' => 'lawful-lookup', 'b' => 2],
            $signed['signature_ed25519'],
            $signed['public_key_b64']
        ));

        PostgresTenantGuc::set($this->tenantA);
        $this->assertTrue(
            DB::table('compliance_report_audits')
                ->where('tenant_id', $this->tenantA)
                ->where('id', $signed['audit_id'])
                ->exists()
        );
    }

    public function test_chunked_dis_export_paginates_deterministically_and_isolates_tenants(): void
    {
        DB::transaction(function (): void {
            PostgresTenantGuc::set($this->tenantA);
            foreach (['00000000-0000-0000-0000-0000000000a1', '00000000-0000-0000-0000-0000000000a2', '00000000-0000-0000-0000-0000000000a3'] as $i => $id) {
                DB::table('subscribers')->insert([
                    'subscriber_id' => $id,
                    'tenant_id' => $this->tenantA,
                    'username' => 'dis_u_'.($i + 1).'_'.Str::random(4),
                    'status' => 'active',
                    'created_at' => now(),
                ]);
            }
        });

        $svc = app(BtrcComplianceService::class);
        $page1 = $svc->exportDisChunk($this->tenantA, 2);
        $this->assertSame(2, $page1['row_count']);
        $this->assertTrue($page1['has_more']);
        $this->assertNotNull($page1['next_cursor']);

        $page2 = $svc->exportDisChunk($this->tenantA, 2, $page1['next_cursor']);
        $this->assertSame(1, $page2['row_count']);
        $this->assertFalse($page2['has_more']);
        $this->assertNull($page2['next_cursor']);

        // Cross-tenant isolation
        $emptyB = $svc->exportDisChunk($this->tenantB, 10);
        $this->assertSame(0, $emptyB['row_count']);
    }

    public function test_vat_5_percent_summary_uses_exact_bcmath_rounding(): void
    {
        DB::transaction(function (): void {
            PostgresTenantGuc::set($this->tenantA);
            foreach (['100.10', '200.15', '33.30'] as $subtotal) {
                DB::table('invoices')->insert([
                    'invoice_id' => (string) Str::uuid(),
                    'subscriber_id' => (string) Str::uuid(),
                    'tenant_id' => $this->tenantA,
                    'amount_bdt' => $subtotal,
                    'subtotal_bdt' => $subtotal,
                    'vat_rate_percent' => '5.00',
                    'vat_amount_bdt' => '0.00',
                    'total_bdt' => $subtotal,
                    'status' => 'paid',
                    'due_date' => '2026-12-10 00:00:00',
                    'created_at' => '2026-12-10 12:00:00',
                ]);
            }
        });

        // 100.10 + 200.15 + 33.30 = 333.55; 5% = 16.6775 -> half-up 16.68; gross = 350.23
        $summary = app(BtrcComplianceService::class)->summarizeVat5Percent(
            $this->tenantA,
            '2026-12-01 00:00:00',
            '2026-12-31 23:59:59'
        );

        $this->assertSame(3, $summary['invoice_count']);
        $this->assertSame('333.55', $summary['taxable_base']);
        $this->assertSame('0.05', $summary['vat_rate']);
        $this->assertSame('16.68', $summary['vat_amount']);
        $this->assertSame('350.23', $summary['gross_total']);
    }
}
