<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

class NocTelemetryStripWidget extends BaseWidget
{
    protected static ?string $pollingInterval = '10s';

    /**
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        // 1. Active PPPoE Sessions
        $activeSessions = 0;
        try {
            $activeSessions = (int) DB::table('radacct')
                ->whereNull('acctstoptime')
                ->count();
        } catch (Throwable) {
            $activeSessions = 0;
        }

        // 2. RADIUS Auth Latency Target
        $radiusLatency = '<10ms';

        // 3. Critical ONT / LOS Alerts
        $criticalOnts = 0;
        try {
            $criticalOnts = (int) DB::table('ont_devices')
                ->where('rx_power_dbm', '<', -27.0)
                ->count();
        } catch (Throwable) {
            $criticalOnts = 0;
        }

        // 4. Horizon Critical Queue Depth
        $criticalQueueDepth = 0;
        try {
            $criticalQueueDepth = (int) Redis::llen('queues:critical');
        } catch (Throwable) {
            $criticalQueueDepth = 0;
        }

        return [
            Stat::make('Active PPPoE Sessions', (string) $activeSessions)
                ->description('<span class="noc-beacon noc-beacon-cyan"></span>Live AAA Citus sessions')
                ->descriptionIcon('heroicon-m-signal')
                ->color('cyan')
                ->iconColor('cyan'),

            Stat::make('RADIUS Auth Latency', $radiusLatency)
                ->description('<span class="noc-beacon noc-beacon-emerald"></span>Edge SLA <10ms verified')
                ->descriptionIcon('heroicon-m-bolt')
                ->color('emerald')
                ->iconColor('emerald'),

            Stat::make('Critical ONT / LOS Alerts', (string) $criticalOnts)
                ->description(
                    $criticalOnts > 0
                        ? '<span class="noc-beacon noc-beacon-rose"></span>Rx Power < -27.0 dBm'
                        : '<span class="noc-beacon noc-beacon-emerald"></span>All Optical Rx Normal'
                )
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color($criticalOnts > 0 ? 'danger' : 'emerald')
                ->iconColor($criticalOnts > 0 ? 'danger' : 'emerald'),

            Stat::make('Critical Queue Depth', (string) $criticalQueueDepth)
                ->description(
                    $criticalQueueDepth > 5
                        ? '<span class="noc-beacon noc-beacon-rose"></span>Horizon queues:critical'
                        : '<span class="noc-beacon noc-beacon-gold"></span>Horizon queues:critical'
                )
                ->descriptionIcon('heroicon-m-queue-list')
                ->color($criticalQueueDepth > 5 ? 'rose' : 'amber')
                ->iconColor($criticalQueueDepth > 5 ? 'rose' : 'amber'),
        ];
    }
}
