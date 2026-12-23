<!-- Network Topology Tab -->
<div class="space-y-6">
    <!-- Anycast RADIUS Mesh Section -->
    <section class="bg-slate-900/80 border border-slate-800 rounded-xl p-6 shadow-lg">
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 mb-6">
            <div>
                <h2 class="text-lg font-bold text-cyan-300 flex items-center gap-2">
                    <svg class="w-5 h-5 text-cyan-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/>
                    </svg>
                    Anycast RADIUS Mesh Topology
                </h2>
                <p class="text-xs text-slate-500 mt-1">Multi-region BGP Anycast with automated health-based route withdrawal</p>
            </div>
            <div class="flex items-center gap-3">
                <span class="text-xs font-mono bg-slate-800 border border-slate-700 px-3 py-1.5 rounded text-emerald-400">
                    Avg Auth Latency: {{ $topologyData['anycast']['average_auth_latency_ms'] ?? 4.2 }}ms
                </span>
                <span class="text-xs font-mono bg-slate-800 border border-slate-700 px-3 py-1.5 rounded text-sky-400">
                    Nodes: {{ $topologyData['anycast']['active_announced'] ?? 0 }}/{{ $topologyData['anycast']['total_nodes'] ?? 0 }} Announced
                </span>
            </div>
        </div>

        <!-- Anycast Nodes Grid -->
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4" id="anycast-nodes-grid">
            @foreach($topologyData['anycast']['nodes'] ?? [] as $node)
                <div class="bg-slate-950/80 border border-slate-800/80 rounded-lg p-4 flex flex-col justify-between group"
                     wire:key="anycast-{{ $node->node_code }}"
                     x-data="{ node: @json($node) }">
                    <div>
                        <div class="flex items-center justify-between">
                            <span class="font-bold text-white font-mono">{{ $node->node_code }}</span>
                            <span class="text-[10px] font-bold px-2 py-0.5 rounded uppercase border
                                {{ $node->is_announced
                                    ? 'bg-emerald-500/20 text-emerald-400 border-emerald-500/40'
                                    : 'bg-rose-500/20 text-rose-400 border-rose-500/40' }}">
                                {{ $node->is_announced ? 'BGP Announced' : 'Withdrawn / Draining' }}
                            </span>
                        </div>
                        <div class="text-xs text-slate-400 mt-1">{{ $node->pop_name }} ({{ $node->region }})</div>
                        <div class="mt-3 space-y-1 font-mono text-xs text-slate-300">
                            <div class="flex justify-between"><span>VIP:</span> <span class="text-sky-400">{{ $node->vip_ipv4 }}</span></div>
                            <div class="flex justify-between"><span>Physical:</span> <span class="text-slate-400">{{ $node->physical_ip }}</span></div>
                            <div class="flex justify-between"><span>Auth Latency:</span> <span class="text-emerald-400 font-semibold">{{ $node->auth_latency_ms ?? 'N/A' }}ms</span></div>
                            <div class="flex justify-between"><span>Repl Lag:</span> <span class="{{ ($node->replication_lag_seconds ?? 0) > 5 ? 'text-rose-400' : 'text-emerald-400' }} font-semibold">{{ $node->replication_lag_seconds ?? 'N/A' }}s</span></div>
                            <div class="flex justify-between"><span>BGP ASN:</span> <span class="text-indigo-400">{{ $node->bgp_asn }}</span></div>
                            <div class="flex justify-between"><span>Community:</span> <span class="text-purple-400">{{ $node->bgp_community }}</span></div>
                        </div>
                    </div>
                    <div class="mt-4 pt-3 border-t border-slate-800 flex justify-end gap-2">
                        <button wire:click="viewNodeTelemetry('{{ $node->node_code }}')"
                                class="text-xs px-2.5 py-1 rounded bg-slate-800 hover:bg-slate-700 text-slate-300 border border-slate-600 transition">
                            Telemetry
                        </button>
                        <button wire:click="{{ $node->is_announced ? 'drainNode' : 'announceNode' }}('{{ $node->node_code }}')"
                                class="text-xs px-2.5 py-1 rounded border transition
                                    {{ $node->is_announced
                                        ? 'bg-rose-900/40 text-rose-300 border-rose-800 hover:bg-rose-900/60'
                                        : 'bg-emerald-900/40 text-emerald-300 border-emerald-800 hover:bg-emerald-900/60' }}">
                            {{ $node->is_announced ? 'Withdraw / Drain' : 'Re-announce' }}
                        </button>
                    </div>
                </div>
            @endforeach
        </div>

        <!-- Regional Breakdown -->
        @if(!empty($topologyData['anycast']['regional_breakdown'] ?? []))
        <div class="mt-6 pt-6 border-t border-slate-800">
            <h3 class="text-sm font-semibold text-slate-300 mb-4">Regional Breakdown</h3>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                @foreach($topologyData['anycast']['regional_breakdown'] as $region => $data)
                <div class="bg-slate-950/60 border border-slate-800/60 rounded-lg p-4">
                    <div class="font-bold text-white font-mono text-sm">{{ ucfirst($region) }}</div>
                    <div class="grid grid-cols-3 gap-2 mt-2 text-xs font-mono text-slate-300">
                        <div class="text-center"><div class="text-white font-bold">{{ $data['total'] }}</div><div class="text-slate-500">Total Nodes</div></div>
                        <div class="text-center"><div class="text-emerald-400 font-bold">{{ $data['announced'] }}</div><div class="text-slate-500">Announced</div></div>
                        <div class="text-center"><div class="text-cyan-400 font-bold">{{ $data['avg_latency'] }}ms</div><div class="text-slate-500">Avg Latency</div></div>
                    </div>
                </div>
                @endforeach
            </div>
        </div>
        @endif
    </section>

    <!-- Network Device Mesh Section -->
    <section class="bg-slate-900/80 border border-slate-800 rounded-xl p-6 shadow-lg">
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 mb-6">
            <div>
                <h2 class="text-lg font-bold text-sky-300 flex items-center gap-2">
                    <svg class="w-5 h-5 text-sky-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    Network Device Mesh (SNMP/ICMP Telemetry)
                </h2>
                <p class="text-xs text-slate-500 mt-1">Real-time device health, latency, and utilization</p>
            </div>
            <div class="flex items-center gap-2">
                <span class="text-xs font-mono bg-slate-800 border border-slate-700 px-3 py-1.5 rounded">
                    Devices: {{ $topologyData['network_devices']->count() }}
                </span>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-slate-300">
                <thead class="text-xs uppercase bg-slate-950/50 text-slate-500 border-b border-slate-800">
                    <tr>
                        <th class="py-3 px-4">Device</th>
                        <th class="py-3 px-4">Type</th>
                        <th class="py-3 px-4">IP Address</th>
                        <th class="py-3 px-4">Status</th>
                        <th class="py-3 px-4">ICMP Latency</th>
                        <th class="py-3 px-4">Packet Loss</th>
                        <th class="py-3 px-4">CPU / RAM</th>
                        <th class="py-3 px-4">Last Polled</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800/50">
                    @foreach($topologyData['network_devices'] as $device)
                    <tr class="hover:bg-slate-900/50 transition-colors">
                        <td class="py-3 px-4 font-mono font-medium text-white">{{ $device['name'] }}</td>
                        <td class="py-3 px-4 text-xs uppercase text-slate-400">{{ $device['device_type'] }}</td>
                        <td class="py-3 px-4 font-mono text-slate-400">{{ $device['ip_address'] }}</td>
                        <td class="py-3 px-4">
                            <span class="text-[10px] font-bold px-2 py-0.5 rounded border
                                {{ $device['status'] === 'online'
                                    ? 'bg-emerald-500/20 text-emerald-400 border-emerald-500/40'
                                    : ($device['status'] === 'degraded'
                                        ? 'bg-amber-500/20 text-amber-400 border-amber-500/40'
                                        : 'bg-rose-500/20 text-rose-400 border-rose-500/40') }}">
                                {{ ucfirst($device['status'] ?? 'unknown') }}
                            </span>
                        </td>
                        <td class="py-3 px-4 font-mono
                            {{ ($device['icmp_latency_ms'] ?? 0) > 50 ? 'text-rose-400' : (($device['icmp_latency_ms'] ?? 0) > 20 ? 'text-amber-400' : 'text-emerald-400') }}">
                            {{ $device['icmp_latency_ms'] ?? 'N/A' }}ms
                        </td>
                        <td class="py-3 px-4 font-mono
                            {{ ($device['packet_loss_percent'] ?? 0) > 2 ? 'text-rose-400' : (($device['packet_loss_percent'] ?? 0) > 0.5 ? 'text-amber-400' : 'text-emerald-400') }}">
                            {{ $device['packet_loss_percent'] ?? 'N/A' }}%
                        </td>
                        <td class="py-3 px-4 font-mono text-slate-400">
                            {{ $device['cpu_utilization_percent'] ?? 'N/A' }}% / {{ $device['ram_utilization_percent'] ?? 'N/A' }}%
                        </td>
                        <td class="py-3 px-4 text-xs text-slate-500">{{ $device['last_polled_at'] ? \Carbon\Carbon::parse($device['last_polled_at'])->diffForHumans() : 'Never' }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <!-- OLT/ONU Tree Topology Section -->
    <section class="bg-slate-900/80 border border-slate-800 rounded-xl p-6 shadow-lg">
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 mb-6">
            <div>
                <h2 class="text-lg font-bold text-indigo-300 flex items-center gap-2">
                    <svg class="w-5 h-5 text-indigo-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                    </svg>
                    GPON Topology (OLT → ONU Tree)
                </h2>
                <p class="text-xs text-slate-500 mt-1">OLT chassis with provisioned ONU counts and optical health</p>
            </div>
            <div class="flex items-center gap-2">
                <span class="text-xs font-mono bg-slate-800 border border-slate-700 px-3 py-1.5 rounded text-indigo-400">
                    OLTs: {{ $topologyData['olts']->count() }}
                </span>
                <span class="text-xs font-mono bg-slate-800 border border-slate-700 px-3 py-1.5 rounded text-emerald-400">
                    Active ONUs: {{ $topologyData['olts']->sum('active_onus') }}
                </span>
            </div>
        </div>

        <div class="space-y-4">
            @foreach($topologyData['olts'] as $olt)
            <div class="bg-slate-950/80 border border-slate-800/80 rounded-lg p-4">
                <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                    <div class="flex items-center gap-4">
                        <div class="w-10 h-10 rounded-lg bg-indigo-900/40 border border-indigo-800 flex items-center justify-center">
                            <svg class="w-5 h-5 text-indigo-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 12h14M5 12a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v4a2 2 0 01-2 2M5 12a2 2 0 00-2 2v4a2 2 0 002 2h14a2 2 0 002-2v-4a2 2 0 00-2-2m-2-4h.01M17 16h.01"/>
                            </svg>
                        </div>
                        <div>
                            <div class="font-bold text-white">{{ $olt['name'] }} <span class="text-slate-500 font-mono text-sm">({{ $olt['olt_id'] }})</span></div>
                            <div class="text-xs text-slate-400 flex items-center gap-2">
                                <span>{{ ucfirst($olt['vendor']) }}</span>
                                <span class="text-slate-600">|</span>
                                <span class="font-mono">{{ $olt['ip_address'] }}</span>
                            </div>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-4 text-sm">
                        <span class="font-mono px-2 py-0.5 rounded border
                            {{ $olt['status'] === 'online'
                                ? 'bg-emerald-500/20 text-emerald-400 border-emerald-500/40'
                                : 'bg-rose-500/20 text-rose-400 border-rose-500/40' }}">
                            {{ ucfirst($olt['status']) }}
                        </span>
                        <span class="text-slate-400">Active ONUs: <span class="text-emerald-400 font-bold">{{ $olt['active_onus'] }}</span> / {{ $olt['total_onus'] }}</span>
                        <span class="text-slate-400">Utilization: <span class="{{ $olt['utilization_pct'] > 80 ? 'text-rose-400' : ($olt['utilization_pct'] > 60 ? 'text-amber-400' : 'text-emerald-400') }} font-bold">{{ $olt['utilization_pct'] }}%</span></span>
                    </div>
                </div>
            </div>
            @endforeach
        </div>
    </section>
</div>