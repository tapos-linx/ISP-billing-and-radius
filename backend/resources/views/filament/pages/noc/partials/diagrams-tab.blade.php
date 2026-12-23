<!-- Diagram Menu #10 Tab -->
<div class="space-y-6" x-data="diagramMenu()" x-init="initDiagrams(@json($topologyData))">
    @push('scripts')
    <script src="{{ asset('js/noc-command-center.js?v=20261216') }}"></script>
    @endpush
    <!-- Diagram Selector & Controls -->
    <section class="bg-slate-900/80 border border-slate-800 rounded-xl p-6 shadow-lg">
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 mb-6">
            <div>
                <h2 class="text-lg font-bold text-purple-300 flex items-center gap-2">
                    <svg class="w-5 h-5 text-purple-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M9 19l3 3m0 0l3-3m-3 3V10"/>
                    </svg>
                    Diagram Menu #10 - Multi-Layer Network Visualization
                </h2>
                <p class="text-xs text-slate-500 mt-1">Interactive diagrams for topology analysis, capacity planning, and fault isolation</p>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <select x-model="selectedDiagram"
                        @change="renderDiagram()"
                        class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-slate-100 focus:ring-2 focus:ring-purple-500 focus:border-transparent min-w-[280px]">
                    <option value="anycast_mesh">Anycast RADIUS Mesh</option>
                    <option value="olt_onu_tree">OLT/ONU Tree Topology</option>
                    <option value="network_device_mesh">Network Device Mesh</option>
                    <option value="geographic_hierarchy">Geographic Hierarchy (Zone→Subzone→Branch→Box)</option>
                    <option value="alarm_correlation">Alarm Correlation Tree</option>
                    <option value="fiber_span_topology">Fiber Span Topology (OTDR)</option>
                    <option value="capacity_heatmap">Capacity Utilization Heatmap</option>
                    <option value="service_path">End-to-End Service Path</option>
                </select>

                <button @click="exportDiagram()"
                        class="px-4 py-2 bg-slate-800 border border-slate-700 rounded-lg text-sm text-slate-300 hover:bg-slate-700 transition flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                    Export SVG
                </button>

                <button @click="toggleFullscreen()"
                        class="px-4 py-2 bg-slate-800 border border-slate-700 rounded-lg text-sm text-slate-300 hover:bg-slate-700 transition flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V4m0 0h4M4 4l5 5m11-1V4m0 0h-4m4 0l-5 5M4 16v4m0 0h4m-4 0l5-5m11 5l-5-5m5 5v-4m0 4h-4"/></svg>
                    Fullscreen
                </button>
            </div>
        </div>

        <!-- Diagram Canvas -->
        <div class="relative bg-slate-950 rounded-lg border border-slate-800 overflow-hidden" style="min-height: 600px;">
            <div id="diagram-canvas" class="w-full h-[600px] relative"></div>

            <!-- Diagram Info Panel -->
            <div id="diagram-info" class="absolute top-4 right-4 bg-slate-950/95 border border-slate-700 rounded-lg p-4 shadow-lg z-20 min-w-[280px] max-w-[350px]">
                <h3 class="text-sm font-bold text-slate-200 mb-3" x-text="diagramMeta.title"></h3>
                <p class="text-xs text-slate-400 mb-4" x-text="diagramMeta.description"></p>
                <div class="space-y-2 text-xs" x-show="diagramMeta.stats">
                    <div class="flex justify-between">
                        <span class="text-slate-500">Nodes:</span>
                        <span class="font-mono text-white" x-text="diagramMeta.stats.nodes"></span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-500">Edges:</span>
                        <span class="font-mono text-white" x-text="diagramMeta.stats.edges"></span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-500">Regions:</span>
                        <span class="font-mono text-white" x-text="diagramMeta.stats.regions"></span>
                    </div>
                    <div class="flex justify-between" x-show="diagramMeta.stats.utilization !== undefined">
                        <span class="text-slate-500">Avg Utilization:</span>
                        <span class="font-mono text-emerald-400" x-text="diagramMeta.stats.utilization + '%'"></span>
                    </div>
                </div>
            </div>

            <!-- Mini-map / Overview -->
            <div id="diagram-minimap" class="absolute bottom-4 left-4 bg-slate-950/95 border border-slate-700 rounded-lg p-2 shadow-lg z-20 w-48 h-48 hidden lg:block">
                <canvas id="minimap-canvas" width="192" height="192" class="w-full h-full"></canvas>
            </div>
        </div>
    </section>

    <!-- Diagram Legend & Details -->
    <section class="bg-slate-900/80 border border-slate-800 rounded-xl p-6 shadow-lg" x-show="selectedDiagram">
        <h3 class="text-lg font-bold text-slate-200 mb-4">Diagram Legend & Details</h3>
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4" x-html="diagramLegend"></div>
    </section>

    <!-- Data Source & Freshness -->
    <section class="bg-slate-900/80 border border-slate-800 rounded-xl p-6 shadow-lg">
        <h3 class="text-lg font-bold text-slate-200 mb-4">Data Sources & Freshness</h3>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div class="bg-slate-950/60 border border-slate-800/60 rounded-lg p-4">
                <div class="flex items-center gap-2 mb-2">
                    <svg class="w-5 h-5 text-cyan-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/></svg>
                    <span class="font-semibold text-slate-200">Anycast Nodes</span>
                </div>
                <div class="text-xs text-slate-400 space-y-1">
                    <div class="flex justify-between"><span>Source:</span> <span class="font-mono">anycast_nodes table</span></div>
                    <div class="flex justify-between"><span>Freshness:</span> <span class="font-mono text-emerald-400">Real-time (health checks)</span></div>
                    <div class="flex justify-between"><span>Update Freq:</span> <span class="font-mono">30s heartbeat</span></div>
                </div>
            </div>

            <div class="bg-slate-950/60 border border-slate-800/60 rounded-lg p-4">
                <div class="flex items-center gap-2 mb-2">
                    <svg class="w-5 h-5 text-indigo-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                    <span class="font-semibold text-slate-200">GPON (OLT/ONU)</span>
                </div>
                <div class="text-xs text-slate-400 space-y-1">
                    <div class="flex justify-between"><span>Source:</span> <span class="font-mono">olts, onus tables</span></div>
                    <div class="flex justify-between"><span>Freshness:</span> <span class="font-mono text-emerald-400">SNMP Poll (5min)</span></div>
                    <div class="flex justify-between"><span>Provisioned:</span> <span class="font-mono">{{ $topologyData['olts']->sum('active_onus') ?? 0 }} ONUs</span></div>
                </div>
            </div>

            <div class="bg-slate-950/60 border border-slate-800/60 rounded-lg p-4">
                <div class="flex items-center gap-2 mb-2">
                    <svg class="w-5 h-5 text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 18.657A8 8 0 016.343 7.343S7 9 9 10c0-2 .5-5 2.986-7C14 5 16.09 5.777 17.656 7.343A7.975 7.975 0 0120 13a7.975 7.975 0 01-2.343 5.657z"/></svg>
                    <span class="font-semibold text-slate-200">GIS Infrastructure</span>
                </div>
                <div class="text-xs text-slate-400 space-y-1">
                    <div class="flex justify-between"><span>Source:</span> <span class="font-mono">zones, subzones, branches, distribution_boxes</span></div>
                    <div class="flex justify-between"><span>Freshness:</span> <span class="font-mono text-emerald-400">On change (admin updates)</span></div>
                    <div class="flex justify-between"><span>Geocoded:</span> <span class="font-mono">{{ ($topologyData['gis_data']['zones']->count() + $topologyData['gis_data']['subzones']->count() + $topologyData['gis_data']['branches']->count() + $topologyData['gis_data']['distribution_boxes']->count()) }} entities</span></div>
                </div>
            </div>
        </div>
    </section>
</div>