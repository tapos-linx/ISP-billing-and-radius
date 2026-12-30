<?php

declare(strict_types=1);

namespace Tests\Feature\Network;

use App\Models\Tenant;
use App\Services\Olt\OltTelemetryNormalizer;
use App\Services\Olt\OnuFaultClassifierService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

final class Spec04OltFaultDetectionTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA;

    private int $tenantB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = (int) Tenant::query()->create([
            'name' => 'SPEC04 Tenant A',
            'slug' => 'spec04-a-'.Str::random(6),
            'domain' => 'spec04-a-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;

        $this->tenantB = (int) Tenant::query()->create([
            'name' => 'SPEC04 Tenant B',
            'slug' => 'spec04-b-'.Str::random(6),
            'domain' => 'spec04-b-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;
    }

    public function test_normalizer_supports_all_five_vendors_and_strips_snmp_community(): void
    {
        $normalizer = app(OltTelemetryNormalizer::class);

        $samples = [
            'vsol' => ['onu_serial' => 'vsol1234', 'down_cause' => 'dying-gasp', 'rx_power' => '-20.5', 'snmp_community' => 'private_secret'],
            'bdcom' => ['sn' => 'bdcm5678', 'dereg_reason' => '2', 'optical_rx' => '-19.2', 'community' => 'secret'],
            'cdata' => ['serial_number' => 'cdat9012', 'alarm_code' => 'fiber-cut', 'rx_power_dbm' => '-36.0'],
            'huawei' => ['ont_sn' => 'hwTC1122', 'trap_cause' => '13', 'rx_power_dbm' => '-22.0'],
            'zte' => ['serial_number' => 'zteg3344', 'down_cause' => 'losi', 'rx_power_dbm' => '-38.5'],
        ];

        $expectedCauses = [
            'vsol' => 'dying_gasp',
            'bdcom' => 'dying_gasp',
            'cdata' => 'los',
            'huawei' => 'dying_gasp',
            'zte' => 'los',
        ];

        foreach ($samples as $vendor => $payload) {
            $normalized = $normalizer->normalize($vendor, $payload);
            $this->assertSame($vendor, $normalized['vendor']);
            $this->assertSame($expectedCauses[$vendor], $normalized['last_down_cause']);
            $this->assertArrayNotHasKey('community', $normalized);
            $this->assertArrayNotHasKey('snmp_community', $normalized);
        }

        $this->expectException(InvalidArgumentException::class);
        $normalizer->normalize('unknown_vendor', ['serial_number' => 'ABC123']);
    }

    public function test_classifies_dying_gasp_fiber_cut_and_signal_degraded_idempotently(): void
    {
        $svc = app(OnuFaultClassifierService::class);

        $dg = $svc->ingestAndClassify($this->tenantA, 'huawei', [
            'ont_sn' => 'HWTC-DG-01',
            'pon_port' => '0/1/1',
            'down_cause' => 'dying-gasp',
            'status' => 'offline',
            'observed_at' => '2026-12-30 10:00:00',
        ], 'IDEMP-DG-01');
        $this->assertSame(OnuFaultClassifierService::FAULT_DYING_GASP, $dg['fault_type']);
        $this->assertSame('0.95', $dg['confidence']);
        $this->assertFalse($dg['idempotent_replay']);

        // Idempotent duplicate replay
        $dgReplay = $svc->ingestAndClassify($this->tenantA, 'huawei', [
            'ont_sn' => 'HWTC-DG-01',
            'pon_port' => '0/1/1',
            'down_cause' => 'dying-gasp',
            'status' => 'offline',
            'observed_at' => '2026-12-30 10:00:00',
        ], 'IDEMP-DG-01');
        $this->assertTrue($dgReplay['idempotent_replay']);
        $this->assertSame($dg['fault_event_id'], $dgReplay['fault_event_id']);

        // Fiber cut with sibling LOS correlation boosts confidence to 0.98
        $fc = $svc->ingestAndClassify($this->tenantA, 'zte', [
            'serial_number' => 'ZTEG-FC-01',
            'pon_port' => '1/2/3',
            'down_cause' => 'los',
            'rx_power_dbm' => '-40.00',
            'status' => 'offline',
            'observed_at' => '2026-12-30 10:05:00',
        ], 'IDEMP-FC-01', ['los', 'lof']);
        $this->assertSame(OnuFaultClassifierService::FAULT_FIBER_CUT, $fc['fault_type']);
        $this->assertSame('0.98', $fc['confidence']);

        // Signal degraded
        $sd = $svc->ingestAndClassify($this->tenantA, 'vsol', [
            'serial_number' => 'VSOL-SD-01',
            'pon_port' => '0/0/2',
            'rx_power_dbm' => '-29.50',
            'status' => 'online',
            'observed_at' => '2026-12-30 10:10:00',
        ], 'IDEMP-SD-01');
        $this->assertSame(OnuFaultClassifierService::FAULT_SIGNAL_DEGRADED, $sd['fault_type']);
        $this->assertSame('0.80', $sd['confidence']);

        // Tenant A sees 3 fault events; Tenant B sees 0 (strict cross-tenant isolation)
        $this->assertCount(3, $svc->listFaultEvents($this->tenantA));
        $this->assertCount(0, $svc->listFaultEvents($this->tenantB));
    }
}
