<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\Dashboard\ExecutiveKpiProjectionService;
use App\Services\Rbac\RbacService;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;
use Throwable;

/**
 * Crimson Obsidian Phase 2A — 6-month Billed vs Collected revenue trend.
 *
 * Uses one grouped query per table via the projection service. Never draws
 * synthetic history: unavailable/forbidden states render an explicit notice.
 */
class RevenueTrendChartWidget extends ChartWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected function getPollingInterval(): ?string
    {
        return null;
    }

    public static function canView(): bool
    {
        $user = auth()->user();
        if ($user === null) {
            return false;
        }

        $rbac = app(RbacService::class);
        $role = $rbac->normalizeRole($user->role);

        if ($role === RbacService::ROLE_SUPER_ADMIN) {
            return true;
        }

        if (! in_array($role, [
            RbacService::ROLE_TENANT_ADMIN,
            RbacService::ROLE_NOC_ENGINEER,
        ], true)) {
            return false;
        }

        return $user->tenant_id !== null;
    }

    protected function getType(): string
    {
        return 'line';
    }

    public function getHeading(): string|Htmlable|null
    {
        return __('crimson_obsidian.kpi.revenue_trend_6m.label');
    }

    public function getDescription(): string|Htmlable|null
    {
        $envelope = app(ExecutiveKpiProjectionService::class)->getRevenueTrend();
        $status = isset($envelope['status']) ? (string) $envelope['status'] : 'unavailable';
        $base = __('crimson_obsidian.kpi.revenue_trend_6m.description');

        if ($status === 'stale') {
            $line = $base.' — '.__('crimson_obsidian.state.stale');
            $asOfDhaka = is_string($envelope['as_of_dhaka'] ?? null) ? (string) $envelope['as_of_dhaka'] : null;

            if ($asOfDhaka !== null) {
                try {
                    $time = CarbonImmutable::parse($asOfDhaka)->timezone('Asia/Dhaka')->format('d M Y, H:i');
                    $line .= ' · '.__('crimson_obsidian.freshness.as_of', ['time' => $time]);
                } catch (Throwable) {
                    // keep stale label without timestamp if unparseable
                }
            }

            return $line;
        }

        if ($status !== 'ok') {
            $stateLabel = $status === 'forbidden'
                ? __('crimson_obsidian.state.forbidden')
                : __('crimson_obsidian.state.unavailable');

            return $base.' — '.$stateLabel;
        }

        $asOfDhaka = is_string($envelope['as_of_dhaka'] ?? null) ? (string) $envelope['as_of_dhaka'] : null;
        if ($asOfDhaka === null) {
            return $base;
        }

        try {
            $time = CarbonImmutable::parse($asOfDhaka)->timezone('Asia/Dhaka')->format('d M Y, H:i');
        } catch (Throwable) {
            return $base;
        }

        return $base.' — '.__('crimson_obsidian.freshness.as_of', ['time' => $time]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $envelope = app(ExecutiveKpiProjectionService::class)->getRevenueTrend();
        $status = isset($envelope['status']) ? (string) $envelope['status'] : 'unavailable';
        $rows = $envelope['value'] ?? null;

        if (! in_array($status, ['ok', 'stale'], true) || ! is_array($rows) || $rows === []) {
            return [
                'datasets' => [],
                'labels' => [],
            ];
        }

        $labels = [];
        $billed = [];
        $collected = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $labels[] = (string) ($row['month'] ?? '');
            $billed[] = ExecutiveKpiProjectionService::normalizeDecimal((string) ($row['billed_bdt'] ?? '0.00'));
            $collected[] = ExecutiveKpiProjectionService::normalizeDecimal((string) ($row['collected_bdt'] ?? '0.00'));
        }

        return [
            'datasets' => [
                [
                    'label' => __('crimson_obsidian.kpi.revenue_trend_6m.billed'),
                    'data' => $billed,
                    'borderColor' => '#dc2626',
                    'backgroundColor' => 'rgba(220, 38, 38, 0.12)',
                    'tension' => 0.3,
                ],
                [
                    'label' => __('crimson_obsidian.kpi.revenue_trend_6m.collected'),
                    'data' => $collected,
                    'borderColor' => '#34d399',
                    'backgroundColor' => 'rgba(52, 211, 153, 0.12)',
                    'tension' => 0.3,
                ],
            ],
            'labels' => $labels,
        ];
    }
}
