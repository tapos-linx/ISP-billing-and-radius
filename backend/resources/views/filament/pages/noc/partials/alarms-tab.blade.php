<!-- Alarms & Events Tab -->
<div class="space-y-6">
    <!-- Alarm Summary Cards -->
    <section class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-4">
        <div class="bg-slate-900/80 border border-slate-800 rounded-xl p-4 shadow">
            <div class="flex items-center justify-between">
                <div>
                    <div class="text-xs text-slate-400 uppercase font-semibold">Total Active</div>
                    <div class="text-2xl font-bold text-white mt-1">{{ $topologyData['alarms_summary']['total_active'] ?? 0 }}</div>
                </div>
                <div class="w-10 h-10 rounded-lg bg-rose-900/40 border border-rose-800 flex items-center justify-center">
                    <svg class="w-5 h-5 text-rose-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                </div>
            </div>
        </div>

        <div class="bg-slate-900/80 border border-slate-800 rounded-xl p-4 shadow">
            <div class="flex items-center justify-between">
                <div>
                    <div class="text-xs text-slate-400 uppercase font-semibold">Critical</div>
                    <div class="text-2xl font-bold text-rose-400 mt-1">{{ $topologyData['alarms_summary']['critical'] ?? 0 }}</div>
                </div>
                <div class="w-10 h-10 rounded-lg bg-rose-900/40 border border-rose-800 flex items-center justify-center">
                    <svg class="w-5 h-5 text-rose-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                </div>
            </div>
        </div>

        <div class="bg-slate-900/80 border border-slate-800 rounded-xl p-4 shadow">
            <div class="flex items-center justify-between">
                <div>
                    <div class="text-xs text-slate-400 uppercase font-semibold">Major</div>
                    <div class="text-2xl font-bold text-amber-400 mt-1">{{ $topologyData['alarms_summary']['major'] ?? 0 }}</div>
                </div>
                <div class="w-10 h-10 rounded-lg bg-amber-900/40 border border-amber-800 flex items-center justify-center">
                    <svg class="w-5 h-5 text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                </div>
            </div>
        </div>

        <div class="bg-slate-900/80 border border-slate-800 rounded-xl p-4 shadow">
            <div class="flex items-center justify-between">
                <div>
                    <div class="text-xs text-slate-400 uppercase font-semibold">Minor</div>
                    <div class="text-2xl font-bold text-sky-400 mt-1">{{ $topologyData['alarms_summary']['minor'] ?? 0 }}</div>
                </div>
                <div class="w-10 h-10 rounded-lg bg-sky-900/40 border border-sky-800 flex items-center justify-center">
                    <svg class="w-5 h-5 text-sky-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                </div>
            </div>
        </div>

        <div class="bg-slate-900/80 border border-slate-800 rounded-xl p-4 shadow">
            <div class="flex items-center justify-between">
                <div>
                    <div class="text-xs text-slate-400 uppercase font-semibold">Root Causes</div>
                    <div class="text-2xl font-bold text-emerald-400 mt-1">{{ $topologyData['alarms_summary']['root_causes'] ?? 0 }}</div>
                </div>
                <div class="w-10 h-10 rounded-lg bg-emerald-900/40 border border-emerald-800 flex items-center justify-center">
                    <svg class="w-5 h-5 text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                </div>
            </div>
        </div>
    </section>

    <!-- Alarms Table (Filament Table) -->
    <section class="bg-slate-900/80 border border-slate-800 rounded-xl p-6 shadow-lg">
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 mb-6">
            <h2 class="text-lg font-bold text-slate-200">Active Network Alarms</h2>
            <div class="flex items-center gap-3">
                <span class="text-xs text-slate-500">Auto-refresh: </span>
                <select wire:model.live="alarmRefreshInterval"
                        class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-1.5 text-sm text-slate-100 focus:ring-2 focus:ring-emerald-500 focus:border-transparent">
                    <option value="0">Off</option>
                    <option value="10000">10s</option>
                    <option value="30000">30s</option>
                    <option value="60000">1min</option>
                </select>
            </div>
        </div>

        <!-- The Filament Table will be rendered here via Livewire -->
        <div class="fi-table">
            {{ $this->table }}
        </div>
    </section>

    <!-- Alarm Correlation View -->
    <section class="bg-slate-900/80 border border-slate-800 rounded-xl p-6 shadow-lg">
        <h3 class="text-lg font-bold text-slate-200 mb-4">Alarm Correlation & Root Cause Analysis</h3>
        <div class="space-y-4" id="alarm-correlation-tree">
            @php
                $rootAlarms = $topologyData['alarms_summary']['root_causes'] > 0
                    ? \App\Models\NetworkAlarm::where('is_root_cause', true)
                        ->whereNull('cleared_at')
                        ->with(['childAlarms' => fn($q) => $q->whereNull('cleared_at')])
                        ->get()
                    : collect();
            @endphp
            @if($rootAlarms->isEmpty())
                <div class="text-center py-8 text-slate-500">
                    <svg class="w-12 h-12 mx-auto text-slate-700 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                    <p>No active root cause alarms detected</p>
                    <p class="text-xs mt-1">All systems operating normally</p>
                </div>
            @else
                @foreach($rootAlarms as $root)
                <div class="bg-slate-950/80 border border-rose-800/50 rounded-lg p-4">
                    <div class="flex items-center gap-3 mb-3">
                        <div class="w-8 h-8 rounded-lg bg-rose-900/40 border border-rose-800 flex items-center justify-center">
                            <svg class="w-5 h-5 text-rose-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                        </div>
                        <div class="flex-1">
                            <div class="font-bold text-white">{{ $root->alarm_type | ucfirst | str_replace('_', ' ') }}</div>
                            <div class="text-xs text-slate-400 flex items-center gap-2">
                                <span>Device: {{ $root->device?->name ?? 'N/A' }}</span>
                                <span class="text-slate-600">|</span>
                                <span>Detected: {{ $root->detected_at?->format('M j, Y H:i:s') }}</span>
                                <span class="text-slate-600">|</span>
                                <span class="font-mono text-rose-400">ROOT CAUSE</span>
                            </div>
                        </div>
                        <button wire:click="acknowledgeAlarm({{ $root->alarm_id }})"
                                class="px-3 py-1.5 bg-rose-900/40 text-rose-300 border border-rose-800 rounded-lg text-xs hover:bg-rose-900/60 transition">
                            Acknowledge
                        </button>
                    </div>

                    @if($root->childAlarms->isNotEmpty())
                    <div class="ml-11 border-l-2 border-rose-800/50 pl-4 space-y-2">
                        @foreach($root->childAlarms as $child)
                        <div class="flex items-center gap-3 pb-2 border-b border-slate-800/50 last:border-0">
                            <div class="w-2 h-2 rounded-full
                                {{ $child->severity === 'critical' ? 'bg-rose-400' :
                                    ($child->severity === 'major' ? 'bg-amber-400' :
                                    ($child->severity === 'minor' ? 'bg-sky-400' : 'bg-slate-400')) }}"></div>
                            <div class="flex-1 min-w-0">
                                <div class="text-sm font-medium text-slate-200 truncate">{{ $child->alarm_type | ucfirst | str_replace('_', ' ') }}</div>
                                <div class="text-xs text-slate-400 flex items-center gap-2">
                                    <span>ONU: {{ $child->onu?->serial_number ?? 'N/A' }}</span>
                                    <span class="text-slate-600">|</span>
                                    <span class="font-mono">{{ $child->severity | ucfirst }}</span>
                                </div>
                            </div>
                            <button wire:click="acknowledgeAlarm({{ $child->alarm_id }})"
                                    class="px-2 py-1 bg-slate-800 text-slate-300 border border-slate-600 rounded text-xs hover:bg-slate-700 transition">
                                Ack
                            </button>
                        </div>
                        @endforeach
                    </div>
                    @endif
                </div>
                @endforeach
            @endif
        </div>
    </section>

    <!-- Alarm Type Distribution -->
    <section class="bg-slate-900/80 border border-slate-800 rounded-xl p-6 shadow-lg">
        <h3 class="text-lg font-bold text-slate-200 mb-4">Alarm Type Distribution (Last 24h)</h3>
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
            @php
                $alarmTypes = \App\Models\NetworkAlarm::where('detected_at', '>=', now()->subDay())
                    ->selectRaw('alarm_type, severity, count(*) as count')
                    ->groupBy('alarm_type', 'severity')
                    ->orderByDesc('count')
                    ->limit(12)
                    ->get();
            @endphp
            @foreach($alarmTypes as $type)
            <div class="bg-slate-950/80 border border-slate-800/80 rounded-lg p-4">
                <div class="flex items-center justify-between mb-2">
                    <span class="font-medium text-white">{{ $type->alarm_type | ucfirst | str_replace('_', ' ') }}</span>
                    <span class="text-xs font-mono px-2 py-0.5 rounded border
                        {{ $type->severity === 'critical' ? 'bg-rose-500/20 text-rose-400 border-rose-500/40' :
                        ($type->severity === 'major' ? 'bg-amber-500/20 text-amber-400 border-amber-500/40' :
                        ($type->severity === 'minor' ? 'bg-sky-500/20 text-sky-400 border-sky-500/40' :
                        'bg-slate-500/20 text-slate-400 border-slate-500/40')) }}">
                        {{ $type->severity | ucfirst }}
                    </span>
                </div>
                <div class="w-full h-2 bg-slate-800 rounded-full overflow-hidden">
                    <div class="h-full {{ $type->severity === 'critical' ? 'bg-rose-400' :
                        ($type->severity === 'major' ? 'bg-amber-400' :
                        ($type->severity === 'minor' ? 'bg-sky-400' : 'bg-slate-400')) }} transition-all duration-500"
                         style="width: {{ min(100, ($type->count / ($alarmTypes->max('count') ?? 1)) * 100) }}%"></div>
                </div>
                <div class="text-right text-xs text-slate-500 mt-1">{{ $type->count }} occurrences</div>
            </div>
            @endforeach
        </div>
    </section>
</div>

<script>
    // Alarm auto-refresh logic
    document.addEventListener('livewire:load', () => {
        let refreshInterval = null;

        Livewire.on('alarmRefreshIntervalUpdated', (interval) => {
            if (refreshInterval) clearInterval(refreshInterval);
            if (interval > 0) {
                refreshInterval = setInterval(() => {
                    Livewire.dispatch('refreshAlarmsTable');
                }, interval);
            }
        });
    });
</script>