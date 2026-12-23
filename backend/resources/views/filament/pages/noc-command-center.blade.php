<x-filament-panels::page>
    <div class="fi-noc-command-center min-h-screen bg-slate-950 text-slate-100">
        <!-- NOC Header Bar -->
        <header class="bg-slate-900/95 border-b border-slate-800 px-6 py-4 sticky top-0 z-40 shadow-[0_4px_20px_rgba(0,0,0,0.5)]">
            <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                <div class="flex items-center space-x-4">
                    <div class="relative">
                        <div class="h-3 w-3 rounded-full bg-emerald-500 animate-pulse noc-beacon noc-beacon-emerald"></div>
                        <span class="absolute -top-1 -right-1 h-5 w-5 border-2 border-emerald-500/30 rounded-full animate-ping"></span>
                    </div>
                    <div>
                        <h1 class="text-xl font-bold tracking-wider text-emerald-400">TAPOS LINX NOC COMMAND CENTER</h1>
                        <p class="text-xs text-slate-500 font-mono">BSS/OSS Carrier Engine | Filament v3 | Multi-Tenant Citus</p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-4 text-xs font-mono text-slate-400">
                    <div class="flex items-center gap-2">
                        <span class="noc-beacon noc-beacon-cyan"></span>
                        RADIUS AAA: <span class="text-emerald-400 font-bold">{{ $topologyData['anycast']['active_announced'] ?? 0 }}/{{ $topologyData['anycast']['total_nodes'] ?? 0 }} NODES</span>
                    </div>
                    <div class="hidden md:block w-px h-6 bg-slate-700"></div>
                    <div class="flex items-center gap-2">
                        <span class="noc-beacon noc-beacon-amber"></span>
                        ACTIVE ALARMS: <span class="{{ $topologyData['alarms_summary']['critical'] > 0 ? 'text-rose-400' : 'text-amber-400' }} font-bold">{{ $topologyData['alarms_summary']['total_active'] ?? 0 }}</span>
                        <span class="text-slate-500">({{ $topologyData['alarms_summary']['critical'] ?? 0 }} Critical)</span>
                    </div>
                    <div class="hidden md:block w-px h-6 bg-slate-700"></div>
                    <div class="flex items-center gap-2">
                        <span class="noc-beacon noc-beacon-indigo"></span>
                        GPON: <span class="text-indigo-400 font-bold">{{ $topologyData['olts']->sum('active_onus') ?? 0 }} ONUs</span> / <span class="text-slate-500">{{ $topologyData['olts']->sum('total_onus') ?? 0 }} Total</span>
                    </div>
                    <div class="hidden md:block w-px h-6 bg-slate-700"></div>
                    <div class="flex items-center gap-2">
                        <span class="noc-beacon noc-beacon-sky"></span>
                        NETWORK DEVICES: <span class="text-sky-400 font-bold">{{ $topologyData['network_devices']->where('status', 'online')->count() }} Online</span>
                    </div>
                </div>
            </div>
        </header>

        <!-- Main Content Area with Tabs -->
        <main class="p-6 space-y-6">
            <!-- Tab Navigation (Filament Forms Tabs) -->
            <div class="fi-form" x-data="nocCommandCenter()">
                <!-- Topology Tab -->
                <div x-show="activeTab === 'topology'" x-transition class="space-y-6">
                    @include('filament.pages.noc.partials.topology-tab')
                </div>

                <!-- GIS Map Tab -->
                <div x-show="activeTab === 'gis_map'" x-transition class="space-y-6">
                    @include('filament.pages.noc.partials.gis-map-tab')
                </div>

                <!-- Diagram Menu #10 Tab -->
                <div x-show="activeTab === 'diagrams'" x-transition class="space-y-6">
                    @include('filament.pages.noc.partials.diagrams-tab')
                </div>

                <!-- Alarms Tab -->
                <div x-show="activeTab === 'alarms'" x-transition class="space-y-6">
                    @include('filament.pages.noc.partials.alarms-tab')
                </div>
            </div>
        </main>

        <!-- Floating Action Panel (Quick Actions) -->
        <aside class="fixed bottom-6 right-6 z-50 md:hidden">
            <div class="bg-slate-900/95 border border-slate-700 rounded-xl p-4 shadow-2xl space-y-2 min-w-[280px]">
                <h3 class="text-sm font-bold text-slate-300 uppercase tracking-wider mb-2">Quick Actions</h3>
                <button @click="activeTab = 'topology'" class="w-full text-left px-3 py-2 text-sm text-slate-300 hover:bg-slate-800 rounded-lg flex items-center gap-2 transition">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"></path></svg>
                    Topology
                </button>
                <button @click="activeTab = 'gis_map'" class="w-full text-left px-3 py-2 text-sm text-slate-300 hover:bg-slate-800 rounded-lg flex items-center gap-2 transition">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 18.657A8 8 0 016.343 7.343S7 9 9 10c0-2 .5-5 2.986-7C14 5 16.09 5.777 17.656 7.343A7.975 7.975 0 0120 13a7.975 7.975 0 01-2.343 5.657z"></path></svg>
                    GIS Map
                </button>
                <button @click="activeTab = 'diagrams'" class="w-full text-left px-3 py-2 text-sm text-slate-300 hover:bg-slate-800 rounded-lg flex items-center gap-2 transition">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M9 19l3 3m0 0l3-3m-3 3V10"></path></svg>
                    Diagrams
                </button>
                <button @click="activeTab = 'alarms'" class="w-full text-left px-3 py-2 text-sm text-slate-300 hover:bg-slate-800 rounded-lg flex items-center gap-2 transition">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                    Alarms
                </button>
            </div>
        </aside>
    </div>

    <script>
        function nocCommandCenter() {
            return {
                activeTab: '{{ $selectedTab ?? "topology" }}',
                topologyData: @json($topologyData),
                selectedRegion: '{{ $selectedRegion ?? "" }}',
                selectedDiagram: '{{ request()->query("diagram_type", "anycast_mesh") }}',
            }
        }
    </script>

    @push('scripts')
    <script src="{{ asset('js/noc-command-center.js?v=20261216') }}"></script>
    @endpush
</x-filament-panels::page>