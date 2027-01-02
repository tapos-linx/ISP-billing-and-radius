<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\Dashboard\ExecutiveKpiProjectionService;
use App\Services\Rbac\RbacService;
use Carbon\CarbonImmutable;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Throwable;

/**
 * Crimson Obsidian Phase 2A — Executive KPI overview (bento stats grid).
 *
 * Consumes ExecutiveKpiProjectionService envelopes only. Never renders
 * synthetic numbers: unavailable/forbidden KPIs show an explicit state.
 */
class ExecutiveKpiOverviewWidget extends BaseWidget
{
    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected function getPollingInterval(): ?string
    {
        return null;
    }

    /**
     * Fail-closed role and tenant access gate (matches NOC telemetry policy).
     */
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

    public function getHeading(): ?string
    {
        return __('crimson_obsidian.executive_dashboard.title');
    }

    public function getDescription(): ?string
    {
        return __('crimson_obsidian.executive_dashboard.description');
    }

    /**
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        if (! self::canView()) {
            return [];
        }

        $service = app(ExecutiveKpiProjectionService::class);
        $overview = $service->getOverview();

        return [
            $this->moneyStat(
                __('crimson_obsidian.kpi.monthly_billed.label'),
                __('crimson_obsidian.kpi.monthly_billed.description'),
                $overview[ExecutiveKpiProjectionService::KPI_MONTHLY_BILLED] ?? null,
            ),
            $this->moneyStat(
                __('crimson_obsidian.kpi.monthly_collected.label'),
                __('crimson_obsidian.kpi.monthly_collected.description'),
                $overview[ExecutiveKpiProjectionService::KPI_MONTHLY_COLLECTED] ?? null,
            ),
            $this->moneyStat(
                __('crimson_obsidian.kpi.outstanding_receivables.label'),
                __('crimson_obsidian.kpi.outstanding_receivables.description'),
                $overview[ExecutiveKpiProjectionService::KPI_OUTSTANDING_RECEIVABLES] ?? null,
            ),
            $this->countStat(
                __('crimson_obsidian.kpi.online_subscribers.label'),
                __('crimson_obsidian.kpi.online_subscribers.description'),
                $overview[ExecutiveKpiProjectionService::KPI_ONLINE_SUBSCRIBERS] ?? null,
            ),
            $this->countStat(
                __('crimson_obsidian.kpi.active_radius_sessions.label'),
                __('crimson_obsidian.kpi.active_radius_sessions.description'),
                $overview[ExecutiveKpiProjectionService::KPI_ACTIVE_RADIUS_SESSIONS] ?? null,
            ),
            $this->countStat(
                __('crimson_obsidian.kpi.stale_radius_sessions.label'),
                __('crimson_obsidian.kpi.stale_radius_sessions.description'),
                $overview[ExecutiveKpiProjectionService::KPI_STALE_RADIUS_SESSIONS] ?? null,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $envelope
     */
    private function moneyStat(string $label, string $description, ?array $envelope): Stat
    {
        $status = is_array($envelope) && isset($envelope['status']) ? (string) $envelope['status'] : 'unavailable';
        $value = $this->moneyValue($envelope, $status);

        $icon = match ($status) {
            'ok' => 'heroicon-m-banknotes',
            'stale' => 'heroicon-m-clock',
            default => 'heroicon-m-exclamation-triangle',
        };
        $color = match ($status) {
            'ok' => 'primary',
            'stale' => 'warning',
            default => 'gray',
        };

        return Stat::make($label, $value)
            ->description($this->stateDescription($description, $envelope, $status))
            ->descriptionIcon($icon)
            ->color($color);
    }

    /**
     * @param  array<string, mixed>|null  $envelope
     */
    private function countStat(string $label, string $description, ?array $envelope): Stat
    {
        $status = is_array($envelope) && isset($envelope['status']) ? (string) $envelope['status'] : 'unavailable';
        $value = in_array($status, ['ok', 'stale'], true) && isset($envelope['value']) && is_int($envelope['value'])
            ? (string) $envelope['value']
            : '—';

        $icon = match ($status) {
            'ok' => 'heroicon-m-signal',
            'stale' => 'heroicon-m-clock',
            default => 'heroicon-m-exclamation-triangle',
        };
        $color = match ($status) {
            'ok' => 'primary',
            'stale' => 'warning',
            default => 'gray',
        };

        return Stat::make($label, $value)
            ->description($this->stateDescription($description, $envelope, $status))
            ->descriptionIcon($icon)
            ->color($color);
    }

    /**
     * @param  array<string, mixed>|null  $envelope
     */
    private function moneyValue(?array $envelope, string $status): string
    {
        if (! in_array($status, ['ok', 'stale'], true) || ! is_array($envelope) || ! array_key_exists('value', $envelope)) {
            return '—';
        }

        $raw = $envelope['value'];
        if (! is_string($raw) || ! preg_match('/^-?\d+(\.\d+)?$/', $raw)) {
            return '—';
        }

        return '৳ '.$this->groupThousands($raw);
    }

    /**
     * @param  array<string, mixed>|null  $envelope
     */
    private function stateDescription(string $base, ?array $envelope, string $status): string
    {
        if ($status === 'stale') {
            $line = $base.' — '.__('crimson_obsidian.state.stale');
            $asOfDhaka = is_array($envelope) && isset($envelope['as_of_dhaka']) && is_string($envelope['as_of_dhaka'])
                ? $envelope['as_of_dhaka']
                : null;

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
            $stateLabel = match ($status) {
                'forbidden' => __('crimson_obsidian.state.forbidden'),
                default => __('crimson_obsidian.state.unavailable'),
            };

            return $base.' — '.$stateLabel;
        }

        $asOfDhaka = is_array($envelope) && isset($envelope['as_of_dhaka']) && is_string($envelope['as_of_dhaka'])
            ? $envelope['as_of_dhaka']
            : null;

        if ($asOfDhaka === null) {
            return $base;
        }

        try {
            $time = CarbonImmutable::parse($asOfDhaka)->timezone('Asia/Dhaka')->format('d M Y, H:i');
        } catch (Throwable) {
            return $base;
        }

        $line = $base.' — '.__('crimson_obsidian.freshness.as_of', ['time' => $time]);

        if (is_array($envelope) && ($envelope['cache_hit'] ?? false) === true) {
            $line .= ' · '.__('crimson_obsidian.freshness.cache_hit');
        }

        return $line;
    }

    /**
     * Format a decimal string with thousands separators without float math.
     */
    private function groupThousands(string $decimal): string
    {
        $negative = str_starts_with($decimal, '-');
        if ($negative) {
            $decimal = substr($decimal, 1);
        }

        $parts = explode('.', $decimal, 2);
        $integer = ltrim($parts[0] ?? '0', '0');
        if ($integer === '') {
            $integer = '0';
        }
        $fraction = str_pad(substr($parts[1] ?? '00', 0, 2), 2, '0');

        $grouped = '';
        $length = strlen($integer);
        for ($i = 0; $i < $length; $i++) {
            if ($i > 0 && ($length - $i) % 3 === 0) {
                $grouped .= ',';
            }
            $grouped .= $integer[$i];
        }

        return ($negative ? '-' : '').$grouped.'.'.$fraction;
    }
}
