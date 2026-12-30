<?php

declare(strict_types=1);

namespace App\Services\Compliance;

use App\Services\Billing\FifoPaymentAllocationService;
use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * SPEC-05: Tenant-scoped CGNAT/IP session lookup, chunked BTRC DIS export,
 * and exact bcmath 5% VAT summary (zero float math).
 */
final class BtrcComplianceService
{
    public const VAT_RATE = '0.05';

    /**
     * @return array<string, mixed>|null
     */
    public function lookupCgnatSession(
        int $tenantId,
        string $publicIp,
        string $timestamp,
        ?int $port = null,
    ): ?array {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('CGNAT lookup requires a valid positive tenant_id.');
        }

        $ip = trim($publicIp);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException("Invalid public IP address '{$publicIp}'.");
        }

        if ($port !== null && ($port < 0 || $port > 65535)) {
            throw new InvalidArgumentException("Port must be between 0 and 65535, got {$port}.");
        }

        $ts = trim($timestamp);
        if ($ts === '') {
            throw new InvalidArgumentException('Lookup timestamp is required.');
        }

        return DB::transaction(function () use ($tenantId, $ip, $ts, $port): ?array {
            PostgresTenantGuc::set($tenantId);

            $query = DB::table('cgnat_session_logs')
                ->where('tenant_id', $tenantId)
                ->where('public_ip', $ip)
                ->where('session_started_at', '<=', $ts)
                ->where(static function ($q) use ($ts): void {
                    $q->whereNull('session_ended_at')
                        ->orWhere('session_ended_at', '>=', $ts);
                });

            if ($port !== null) {
                $query->where('public_port_start', '<=', $port)
                    ->where('public_port_end', '>=', $port);
            }

            $row = $query
                ->orderByDesc('session_started_at')
                ->first([
                    'id',
                    'tenant_id',
                    'subscriber_id',
                    'username',
                    'public_ip',
                    'public_port_start',
                    'public_port_end',
                    'private_ip',
                    'nas_id',
                    'session_started_at',
                    'session_ended_at',
                ]);

            return $row !== null ? (array) $row : null;
        });
    }

    /**
     * Deterministic keyset-paginated BTRC DIS export (never loads unbounded tables into memory).
     *
     * @return array{
     *   tenant_id: int,
     *   chunk_size: int,
     *   row_count: int,
     *   has_more: bool,
     *   next_cursor: string|null,
     *   payload_sha256: string,
     *   rows: list<array<string, mixed>>
     * }
     */
    public function exportDisChunk(
        int $tenantId,
        int $chunkSize = 100,
        ?string $afterSubscriberId = null,
    ): array {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('BTRC DIS export requires a valid positive tenant_id.');
        }

        $chunkSize = max(1, min($chunkSize, 1000));

        return DB::transaction(function () use ($tenantId, $chunkSize, $afterSubscriberId): array {
            PostgresTenantGuc::set($tenantId);

            $query = DB::table('subscribers')
                ->where('tenant_id', $tenantId)
                ->select(['subscriber_id', 'username', 'status', 'bandwidth_profile', 'phone_number', 'expires_at', 'created_at'])
                ->orderBy('subscriber_id', 'asc')
                ->limit($chunkSize + 1);

            if ($afterSubscriberId !== null && trim($afterSubscriberId) !== '') {
                $query->where('subscriber_id', '>', trim($afterSubscriberId));
            }

            $fetched = array_values(
                $query->get()->map(static fn (object $row): array => (array) $row)->all()
            );

            $hasMore = count($fetched) > $chunkSize;
            if ($hasMore) {
                $fetched = array_slice($fetched, 0, $chunkSize);
            }

            $lastRow = $fetched !== [] ? $fetched[count($fetched) - 1] : null;
            $nextCursor = ($hasMore && $lastRow !== null) ? (string) $lastRow['subscriber_id'] : null;

            return [
                'tenant_id' => $tenantId,
                'chunk_size' => $chunkSize,
                'row_count' => count($fetched),
                'has_more' => $hasMore,
                'next_cursor' => $nextCursor,
                'payload_sha256' => hash('sha256', LawfulReportSigningService::canonicalJson($fetched)),
                'rows' => $fetched,
            ];
        });
    }

    /**
     * Exact bcmath 5% VAT summary for a tenant within [periodStart, periodEnd].
     *
     * @return array{
     *   tenant_id: int,
     *   period_start: string,
     *   period_end: string,
     *   invoice_count: int,
     *   taxable_base: numeric-string,
     *   vat_rate: numeric-string,
     *   vat_amount: numeric-string,
     *   gross_total: numeric-string
     * }
     */
    public function summarizeVat5Percent(int $tenantId, string $periodStart, string $periodEnd): array
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('VAT summary requires a valid positive tenant_id.');
        }

        $start = trim($periodStart);
        $end = trim($periodEnd);
        if ($start === '' || $end === '') {
            throw new InvalidArgumentException('period_start and period_end are required.');
        }

        return DB::transaction(function () use ($tenantId, $start, $end): array {
            PostgresTenantGuc::set($tenantId);

            $taxableBase = '0.00';
            $count = 0;

            foreach (
                DB::table('invoices')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('status', ['paid', 'issued'])
                    ->whereBetween('created_at', [$start, $end])
                    ->orderBy('invoice_id')
                    ->select(['subtotal_bdt'])
                    ->cursor() as $row
            ) {
                $amount = FifoPaymentAllocationService::normalizeDecimal((string) ($row->subtotal_bdt ?? '0.00'));
                $taxableBase = bcadd($taxableBase, $amount, 2);
                $count++;
            }

            $vatAmount = self::roundHalfUp(bcmul($taxableBase, self::VAT_RATE, 6));
            $grossTotal = bcadd($taxableBase, $vatAmount, 2);

            return [
                'tenant_id' => $tenantId,
                'period_start' => $start,
                'period_end' => $end,
                'invoice_count' => $count,
                'taxable_base' => $taxableBase,
                'vat_rate' => self::VAT_RATE,
                'vat_amount' => $vatAmount,
                'gross_total' => $grossTotal,
            ];
        });
    }

    /**
     * Exact half-up rounding to 2 decimal places using bcmath only.
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private static function roundHalfUp(string $value): string
    {
        $adjusted = bcadd($value, '0.005', 6);

        return bcadd($adjusted, '0', 2);
    }
}
