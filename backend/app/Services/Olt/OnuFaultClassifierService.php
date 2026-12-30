<?php

declare(strict_types=1);

namespace App\Services\Olt;

use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * SPEC-04: Deterministic ONU fault classifier (dying_gasp vs fiber_cut vs signal_degraded).
 *
 * Persists normalized telemetry and idempotent fault events strictly scoped by tenant_id.
 */
final class OnuFaultClassifierService
{
    public const FAULT_DYING_GASP = 'dying_gasp';

    public const FAULT_FIBER_CUT = 'fiber_cut';

    public const FAULT_SIGNAL_DEGRADED = 'signal_degraded';

    public const FAULT_UNKNOWN = 'unknown';

    private const RX_DEGRADED_THRESHOLD = '-27.00';

    private const RX_LOS_THRESHOLD = '-35.00';

    public function __construct(
        private readonly OltTelemetryNormalizer $normalizer,
    ) {}

    /**
     * @param  array<string, mixed>  $rawPayload
     * @param  list<string>  $siblingDownCauses
     * @return array{
     *   telemetry_id: string,
     *   fault_event_id: string|null,
     *   tenant_id: int,
     *   vendor: string,
     *   onu_serial: string,
     *   fault_type: string|null,
     *   confidence: string|null,
     *   idempotent_replay: bool,
     *   telemetry: array<string, mixed>,
     *   evidence: array<string, mixed>
     * }
     */
    public function ingestAndClassify(
        int $tenantId,
        string $vendor,
        array $rawPayload,
        ?string $idempotencyKey = null,
        array $siblingDownCauses = [],
    ): array {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('OLT telemetry ingest requires a valid positive tenant_id.');
        }

        $telemetry = $this->normalizer->normalize($vendor, $rawPayload);
        $classification = $this->classify($telemetry, $siblingDownCauses);
        $now = Carbon::now();

        return DB::transaction(function () use ($tenantId, $telemetry, $classification, $idempotencyKey, $now): array {
            PostgresTenantGuc::set($tenantId);

            $telemetryId = (string) Str::uuid();
            DB::table('onu_optical_telemetry')->insert([
                'id' => $telemetryId,
                'tenant_id' => $tenantId,
                'olt_id' => $telemetry['olt_id'],
                'onu_id' => $telemetry['onu_id'],
                'serial_number' => $telemetry['serial_number'],
                'pon_port' => $telemetry['pon_port'],
                'vendor' => $telemetry['vendor'],
                'rx_power_dbm' => $telemetry['rx_power_dbm'],
                'tx_power_dbm' => $telemetry['tx_power_dbm'],
                'temperature_c' => $telemetry['temperature_c'],
                'last_down_cause' => $telemetry['last_down_cause'],
                'status' => $telemetry['status'],
                'observed_at' => $telemetry['observed_at'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($classification === null) {
                return [
                    'telemetry_id' => $telemetryId,
                    'fault_event_id' => null,
                    'tenant_id' => $tenantId,
                    'vendor' => $telemetry['vendor'],
                    'onu_serial' => $telemetry['serial_number'],
                    'fault_type' => null,
                    'confidence' => null,
                    'idempotent_replay' => false,
                    'telemetry' => $telemetry,
                    'evidence' => [],
                ];
            }

            $key = ($idempotencyKey !== null && trim($idempotencyKey) !== '')
                ? trim($idempotencyKey)
                : hash('sha256', "{$tenantId}:{$telemetry['vendor']}:{$telemetry['serial_number']}:{$classification['fault_type']}:{$telemetry['observed_at']}");

            // [19.6] Serialize concurrent idempotent inserts for the same (tenant_id, idempotency_key).
            if (DB::connection()->getDriverName() === 'pgsql') {
                $unpacked = unpack('l', pack('l', crc32("spec04_fault:{$tenantId}:{$key}")));
                $lockKey = $unpacked !== false ? (int) $unpacked[1] : 0;
                DB::statement('SELECT pg_advisory_xact_lock(?, ?)', [$tenantId, $lockKey]);
            }

            $existing = DB::table('onu_fault_events')
                ->where('tenant_id', $tenantId)
                ->where('idempotency_key', $key)
                ->first();

            if ($existing !== null) {
                // [19.7] Return stored evidence from existing DB record on idempotent replay.
                $decodedEvidence = is_string($existing->evidence)
                    ? json_decode($existing->evidence, true)
                    : (is_array($existing->evidence) ? $existing->evidence : []);

                return [
                    'telemetry_id' => $telemetryId,
                    'fault_event_id' => (string) $existing->id,
                    'tenant_id' => $tenantId,
                    'vendor' => (string) $existing->vendor,
                    'onu_serial' => (string) $existing->onu_serial,
                    'fault_type' => (string) $existing->fault_type,
                    'confidence' => (string) $existing->confidence,
                    'idempotent_replay' => true,
                    'telemetry' => $telemetry,
                    'evidence' => is_array($decodedEvidence) ? $decodedEvidence : [],
                ];
            }

            $faultId = (string) Str::uuid();
            DB::table('onu_fault_events')->insert([
                'id' => $faultId,
                'tenant_id' => $tenantId,
                'olt_id' => $telemetry['olt_id'],
                'onu_serial' => $telemetry['serial_number'],
                'pon_port' => $telemetry['pon_port'],
                'vendor' => $telemetry['vendor'],
                'fault_type' => $classification['fault_type'],
                'confidence' => $classification['confidence'],
                'evidence' => json_encode($classification['evidence'], JSON_THROW_ON_ERROR),
                'detected_at' => $telemetry['observed_at'],
                'idempotency_key' => $key,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return [
                'telemetry_id' => $telemetryId,
                'fault_event_id' => $faultId,
                'tenant_id' => $tenantId,
                'vendor' => $telemetry['vendor'],
                'onu_serial' => $telemetry['serial_number'],
                'fault_type' => $classification['fault_type'],
                'confidence' => $classification['confidence'],
                'idempotent_replay' => false,
                'telemetry' => $telemetry,
                'evidence' => $classification['evidence'],
            ];
        });
    }

    /**
     * @param  array{
     *   vendor: string,
     *   olt_id: int|null,
     *   onu_id: int|null,
     *   serial_number: string,
     *   pon_port: string|null,
     *   rx_power_dbm: string|null,
     *   tx_power_dbm: string|null,
     *   temperature_c: string|null,
     *   last_down_cause: string|null,
     *   raw_down_cause: string|null,
     *   status: string,
     *   observed_at: string
     * }  $telemetry
     * @param  list<string>  $siblingDownCauses
     * @return array{fault_type: string, confidence: string, evidence: array<string, mixed>}|null
     */
    public function classify(array $telemetry, array $siblingDownCauses = []): ?array
    {
        $cause = $telemetry['last_down_cause'];
        $rx = $telemetry['rx_power_dbm'];
        $status = $telemetry['status'];

        $evidence = [
            'last_down_cause' => $cause,
            'raw_down_cause' => $telemetry['raw_down_cause'],
            'rx_power_dbm' => $rx,
            'status' => $status,
            'pon_port' => $telemetry['pon_port'],
        ];

        // [19.9] Check recovered 'online' status FIRST so a stale retained last_down_cause
        // does not emit a false outage event. Only emit signal_degraded on poor optical RX.
        if ($status === 'online') {
            if ($rx !== null && is_numeric($rx) && bccomp($rx, self::RX_DEGRADED_THRESHOLD, 2) < 0) {
                $evidence['threshold_dbm'] = self::RX_DEGRADED_THRESHOLD;

                return [
                    'fault_type' => self::FAULT_SIGNAL_DEGRADED,
                    'confidence' => '0.80',
                    'evidence' => $evidence,
                ];
            }

            return null;
        }

        // 1. Dying-gasp (customer-side power loss) — also recognizes status-only 'power_off' [19.8].
        if ($cause === 'dying_gasp' || $cause === 'power_off' || ($status === 'power_off' && ($cause === null || $cause === 'unknown'))) {
            return [
                'fault_type' => self::FAULT_DYING_GASP,
                'confidence' => ($cause === 'dying_gasp' || $cause === 'power_off') ? '0.95' : '0.90',
                'evidence' => $evidence,
            ];
        }

        // 2. Real fiber cut (LOS/LOF, status-only 'los' [19.8], or severe RX drop while offline).
        $siblingLosCount = 0;
        foreach ($siblingDownCauses as $sibling) {
            $s = strtolower(trim($sibling));
            if ($s === 'los' || $s === 'lof' || $s === 'losi') {
                $siblingLosCount++;
            }
        }

        $isRxLoss = $rx !== null && is_numeric($rx) && bccomp($rx, self::RX_LOS_THRESHOLD, 2) <= 0;
        if (
            in_array($cause, ['los', 'lof', 'link_down'], true)
            || ($status === 'los' && ($cause === null || $cause === 'unknown'))
            || ($status === 'offline' && $isRxLoss)
        ) {
            $evidence['sibling_los_count'] = $siblingLosCount;

            return [
                'fault_type' => self::FAULT_FIBER_CUT,
                'confidence' => $siblingLosCount > 0 ? '0.98' : '0.85',
                'evidence' => $evidence,
            ];
        }

        // 3. Signal degraded (marginal optical RX power)
        if ($rx !== null && is_numeric($rx) && bccomp($rx, self::RX_DEGRADED_THRESHOLD, 2) < 0) {
            $evidence['threshold_dbm'] = self::RX_DEGRADED_THRESHOLD;

            return [
                'fault_type' => self::FAULT_SIGNAL_DEGRADED,
                'confidence' => '0.80',
                'evidence' => $evidence,
            ];
        }

        // 4. Offline with unrecognized cause -> unknown fault event
        return [
            'fault_type' => self::FAULT_UNKNOWN,
            'confidence' => '0.30',
            'evidence' => $evidence,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFaultEvents(int $tenantId, ?string $faultType = null, ?string $vendor = null, int $limit = 100): array
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Valid positive tenant_id is required.');
        }

        $limit = max(1, min($limit, 500));

        return DB::transaction(function () use ($tenantId, $faultType, $vendor, $limit): array {
            PostgresTenantGuc::set($tenantId);

            $query = DB::table('onu_fault_events')
                ->where('tenant_id', $tenantId)
                ->select(['id', 'tenant_id', 'olt_id', 'onu_serial', 'pon_port', 'vendor', 'fault_type', 'confidence', 'evidence', 'detected_at'])
                ->orderByDesc('detected_at')
                ->limit($limit);

            if ($faultType !== null && trim($faultType) !== '') {
                $query->where('fault_type', trim($faultType));
            }
            if ($vendor !== null && trim($vendor) !== '') {
                $query->where('vendor', strtolower(trim($vendor)));
            }

            return array_values($query->get()->map(static fn (object $row): array => (array) $row)->all());
        });
    }
}
