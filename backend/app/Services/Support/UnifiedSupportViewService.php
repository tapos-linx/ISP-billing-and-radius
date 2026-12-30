<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Services\Billing\WalledGardenPayService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * SPEC-03: Unified read-only support view joining subscriber state, active online
 * RADIUS session (radacct), ONU optical RX signal (if present), exact decimal
 * billing balance (via WalledGardenPayService), and open reconciliation drift flags.
 */
final class UnifiedSupportViewService
{
    public function __construct(
        private readonly WalledGardenPayService $billingSummaryService,
    ) {}

    /**
     * @return array{
     *   tenant_id: int,
     *   subscriber: array<string, mixed>,
     *   active_sessions: list<array<string, mixed>>,
     *   onu_optical: array{onu_serial: string|null, rx_power_dbm: string|null, status: string|null}|null,
     *   billing: array<string, mixed>,
     *   open_drift_items: list<array<string, mixed>>
     * }
     */
    public function getSubscriberView(int $tenantId, string $username): array
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Unified support view requires a valid positive tenant_id.');
        }

        $username = trim($username);
        if ($username === '') {
            throw new InvalidArgumentException('Unified support view requires a non-empty username.');
        }

        return DB::transaction(function () use ($tenantId, $username): array {
            PostgresTenantGuc::set($tenantId);

            $subscriber = DB::table('subscribers')
                ->where('tenant_id', $tenantId)
                ->where('username', $username)
                ->first(['subscriber_id', 'username', 'status', 'bandwidth_profile', 'expires_at', 'delinquency_exempt']);

            if ($subscriber === null) {
                throw new ModelNotFoundException("Subscriber '{$username}' not found for tenant {$tenantId}.");
            }

            $subscriberId = (string) $subscriber->subscriber_id;

            $sessions = array_values(
                DB::table('radacct')
                    ->where('tenant_id', $tenantId)
                    ->where('subscriber_id', $subscriberId)
                    ->whereNull('acctstoptime')
                    ->orderByDesc('acctstarttime')
                    ->limit(10)
                    ->get(['acctsessionid', 'nasipaddress', 'framedipaddress', 'acctstarttime', 'acctinputoctets', 'acctoutputoctets'])
                    ->map(static fn (object $row): array => [
                        'session_id' => (string) $row->acctsessionid,
                        'nas_ip' => $row->nasipaddress !== null ? (string) $row->nasipaddress : null,
                        'framed_ip' => $row->framedipaddress !== null ? (string) $row->framedipaddress : null,
                        'started_at' => $row->acctstarttime !== null ? (string) $row->acctstarttime : null,
                        'input_octets' => (int) ($row->acctinputoctets ?? 0),
                        'output_octets' => (int) ($row->acctoutputoctets ?? 0),
                    ])
                    ->all()
            );

            $onuOptical = null;
            if (Schema::hasTable('onus') && Schema::hasColumn('onus', 'subscriber_id')) {
                $onu = DB::table('onus')
                    ->where('tenant_id', $tenantId)
                    ->where('subscriber_id', $subscriberId)
                    ->first(['serial_number', 'rx_power_dbm', 'status']);

                if ($onu !== null) {
                    $onuOptical = [
                        'onu_serial' => $onu->serial_number !== null ? (string) $onu->serial_number : null,
                        'rx_power_dbm' => $onu->rx_power_dbm !== null ? (string) $onu->rx_power_dbm : null,
                        'status' => $onu->status !== null ? (string) $onu->status : null,
                    ];
                }
            }

            $billing = $this->billingSummaryService->getSummary($tenantId, $username);

            $openDrifts = array_values(
                DB::table('router_reconciliation_queue')
                    ->where('tenant_id', $tenantId)
                    ->where('username', $username)
                    ->whereIn('status', ['pending', 'retrying', 'failed'])
                    ->orderByDesc('updated_at')
                    ->get(['id', 'nas_id', 'drift_type', 'status', 'attempt_count', 'next_retry_at', 'last_error'])
                    ->map(static fn (object $row): array => (array) $row)
                    ->all()
            );

            return [
                'tenant_id' => $tenantId,
                'subscriber' => [
                    'subscriber_id' => $subscriberId,
                    'username' => (string) $subscriber->username,
                    'status' => (string) $subscriber->status,
                    'bandwidth_profile' => $subscriber->bandwidth_profile !== null ? (string) $subscriber->bandwidth_profile : null,
                    'expires_at' => $subscriber->expires_at !== null ? (string) $subscriber->expires_at : null,
                    'delinquency_exempt' => (bool) ($subscriber->delinquency_exempt ?? false),
                ],
                'active_sessions' => $sessions,
                'onu_optical' => $onuOptical,
                'billing' => $billing,
                'open_drift_items' => $openDrifts,
            ];
        });
    }
}
