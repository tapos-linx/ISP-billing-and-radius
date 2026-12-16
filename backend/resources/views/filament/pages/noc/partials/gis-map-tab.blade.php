<!-- GIS / GPS Map Tab -->
<div class="space-y-6" x-data="gisMap()" x-init="initMap(@json($topologyData['gis_data']))">
    <!-- Map Controls -->
    <section class="bg-slate-900/80 border border-slate-800 rounded-xl p-6 shadow-lg">
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 mb-6">
            <div>
                <h2 class="text-lg font-bold text-emerald-300 flex items-center gap-2">
                    <svg class="w-5 h-5 text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 18.657A8 8 0 016.343 7.343S7 9 9 10c0-2 .5-5 2.986-7C14 5 16.09 5.777 17.656 7.343A7.975 7.975 0 0120 13a7.975 7.975 0 01-2.343 5.657z"/>
                    </svg>
                    GIS / GPS Network Infrastructure Map
                </h2>
                <p class="text-xs text-slate-500 mt-1">Geographic visualization of zones, subzones, branches, distribution boxes, and GPON endpoints</p>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <select x-model="selectedLayer"
                        @change="updateMapLayers()"
                        class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-slate-100 focus:ring-2 focus:ring-emerald-500 focus:border-transparent">
                    <option value="all">All Layers</option>
                    <option value="zones">Zones</option>
                    <option value="subzones">Subzones</option>
                    <option value="branches">Branches</option>
                    <option value="distribution_boxes">Distribution Boxes</option>
                    <option value="olts">OLTs</option>
                    <option value="onus">ONUs (Provisioned)</option>
                </select>

                <button @click="fitBounds()"
                        class="px-4 py-2 bg-slate-800 border border-slate-700 rounded-lg text-sm text-slate-300 hover:bg-slate-700 transition flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7z"/></svg>
                    Fit Bounds
                </button>

                <button @click="toggleHeatmap()"
                        class="px-4 py-2 bg-slate-800 border border-slate-700 rounded-lg text-sm text-slate-300 hover:bg-slate-700 transition flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                    Heatmap
                </button>
            </div>
        </div>

        <!-- Map Container -->
        <div class="relative">
            <div id="noc-gis-map" class="w-full h-[600px] rounded-lg border border-slate-700 overflow-hidden"></div>

            <!-- Map Legend -->
            <div id="map-legend" class="absolute bottom-4 right-4 bg-slate-950/95 border border-slate-700 rounded-lg p-3 shadow-lg z-20 max-h-[300px] overflow-y-auto">
                <div class="flex items-center gap-2 mb-2">
                    <h4 class="text-xs font-bold text-slate-300 uppercase tracking-wider">Legend</h4>
                    <button @click="toggleLegend()" class="text-slate-500 hover:text-slate-300">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 15l7-7 7 7"/></svg>
                    </button>
                </div>
                <div id="legend-items" class="space-y-1 text-xs">
                    <div class="flex items-center gap-2" x-show="layerVisibility.zones">
                        <div class="w-3 h-3 rounded-full border-2 border-blue-400"></div>
                        <span class="text-slate-300">Zones</span>
                        <span class="text-slate-500 font-mono">{{ gisData.zones?.length || 0 }}</span>
                    </div>
                    <div class="flex items-center gap-2" x-show="layerVisibility.subzones">
                        <div class="w-3 h-3 rounded-full border-2 border-cyan-400"></div>
                        <span class="text-slate-300">Subzones</span>
                        <span class="text-slate-500 font-mono">{{ gisData.subzones?.length || 0 }}</span>
                    </div>
                    <div class="flex items-center gap-2" x-show="layerVisibility.branches">
                        <div class="w-3 h-3 rounded-full border-2 border-indigo-400"></div>
                        <span class="text-slate-300">Branches</span>
                        <span class="text-slate-500 font-mono">{{ gisData.branches?.length || 0 }}</span>
                    </div>
                    <div class="flex items-center gap-2" x-show="layerVisibility.distribution_boxes">
                        <div class="w-3 h-3 rounded-full border-2 border-amber-400"></div>
                        <span class="text-slate-300">Distribution Boxes</span>
                        <span class="text-slate-500 font-mono">{{ gisData.distribution_boxes?.length || 0 }}</span>
                    </div>
                    <div class="flex items-center gap-2" x-show="layerVisibility.olts">
                        <div class="w-3 h-3 rounded-full border-2 border-purple-400"></div>
                        <span class="text-slate-300">OLTs</span>
                        <span class="text-slate-500 font-mono">{{ gisData.olts?.length || 0 }}</span>
                    </div>
                    <div class="flex items-center gap-2" x-show="layerVisibility.onus">
                        <div class="w-2 h-2 rounded-full bg-emerald-400"></div>
                        <span class="text-slate-300">ONUs (Provisioned)</span>
                        <span class="text-slate-500 font-mono">{{ gisData.onus?.length || 0 }}</span>
                    </div>
                </div>
            </div>

            <!-- Info Panel -->
            <div id="map-info-panel" class="absolute top-4 left-4 bg-slate-950/95 border border-slate-700 rounded-lg p-3 shadow-lg z-20 min-w-[280px] max-w-[350px] hidden" x-show="selectedFeature">
                <div class="flex items-center justify-between mb-2">
                    <h4 class="text-sm font-bold text-slate-200" x-text="selectedFeature.type"></h4>
                    <button @click="selectedFeature = null" class="text-slate-500 hover:text-slate-300">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
                <div class="space-y-1 text-xs text-slate-300">
                    <div class="font-mono text-white" x-text="selectedFeature.name"></div>
                    <div class="flex items-center gap-1" x-show="selectedFeature.code">
                        <span class="text-slate-500">Code:</span>
                        <span class="font-mono" x-text="selectedFeature.code"></span>
                    </div>
                    <div class="flex items-center gap-1" x-show="selectedFeature.status">
                        <span class="text-slate-500">Status:</span>
                        <span :class="selectedFeature.status === 'active' ? 'text-emerald-400' : 'text-rose-400'" x-text="selectedFeature.status"></span>
                    </div>
                    <div class="flex items-center gap-1 font-mono" x-show="selectedFeature.latitude && selectedFeature.longitude">
                        <span class="text-slate-500">Lat:</span>
                        <span x-text="selectedFeature.latitude"></span>
                        <span class="text-slate-500">Lng:</span>
                        <span x-text="selectedFeature.longitude"></span>
                    </div>
                    <div class="pt-2 border-t border-slate-800 flex gap-2" x-show="selectedFeature.actions">
                        <button @click="navigateToResource(selectedFeature)" class="flex-1 px-2 py-1 bg-emerald-900/40 text-emerald-300 border border-emerald-800 rounded text-xs hover:bg-emerald-900/60 transition">View Details</button>
                        <button @click="centerOnFeature(selectedFeature)" class="flex-1 px-2 py-1 bg-slate-800 text-slate-300 border border-slate-600 rounded text-xs hover:bg-slate-700 transition">Center Map</button>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- GIS Data Summary Cards -->
    <section class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-slate-900/80 border border-slate-800 rounded-xl p-4 shadow">
            <div class="flex items-center justify-between">
                <div>
                    <div class="text-xs text-slate-400 uppercase font-semibold">Zones</div>
                    <div class="text-2xl font-bold text-white mt-1" x-text="gisData.zones?.length || 0"></div>
                </div>
                <div class="w-10 h-10 rounded-lg bg-blue-900/40 border border-blue-800 flex items-center justify-center">
                    <svg class="w-5 h-5 text-blue-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                </div>
            </div>
        </div>

        <div class="bg-slate-900/80 border border-slate-800 rounded-xl p-4 shadow">
            <div class="flex items-center justify-between">
                <div>
                    <div class="text-xs text-slate-400 uppercase font-semibold">Subzones</div>
                    <div class="text-2xl font-bold text-white mt-1" x-text="gisData.subzones?.length || 0"></div>
                </div>
                <div class="w-10 h-10 rounded-lg bg-cyan-900/40 border border-cyan-800 flex items-center justify-center">
                    <svg class="w-5 h-5 text-cyan-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 18.657A8 8 0 016.343 7.343S7 9 9 10c0-2 .5-5 2.986-7C14 5 16.09 5.777 17.656 7.343A7.975 7.975 0 0120 13a7.975 7.975 0 01-2.343 5.657z"/></svg>
                </div>
            </div>
        </div>

        <div class="bg-slate-900/80 border border-slate-800 rounded-xl p-4 shadow">
            <div class="flex items-center justify-between">
                <div>
                    <div class="text-xs text-slate-400 uppercase font-semibold">Branches</div>
                    <div class="text-2xl font-bold text-white mt-1" x-text="gisData.branches?.length || 0"></div>
                </div>
                <div class="w-10 h-10 rounded-lg bg-indigo-900/40 border border-indigo-800 flex items-center justify-center">
                    <svg class="w-5 h-5 text-indigo-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/></svg>
                </div>
            </div>
        </div>

        <div class="bg-slate-900/80 border border-slate-800 rounded-xl p-4 shadow">
            <div class="flex items-center justify-between">
                <div>
                    <div class="text-xs text-slate-400 uppercase font-semibold">Distribution Boxes</div>
                    <div class="text-2xl font-bold text-white mt-1" x-text="gisData.distribution_boxes?.length || 0"></div>
                </div>
                <div class="w-10 h-10 rounded-lg bg-amber-900/40 border border-amber-800 flex items-center justify-center">
                    <svg class="w-5 h-5 text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
                </div>
            </div>
        </div>
    </section>

    <!-- Geographic Hierarchy Table -->
    <section class="bg-slate-900/80 border border-slate-800 rounded-xl p-6 shadow-lg">
        <h3 class="text-lg font-bold text-slate-200 mb-4">Geographic Hierarchy (Zone → Subzone → Branch → Box)</h3>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-slate-300">
                <thead class="text-xs uppercase bg-slate-950/50 text-slate-500 border-b border-slate-800">
                    <tr>
                        <th class="py-3 px-4">Zone</th>
                        <th class="py-3 px-4">Subzone</th>
                        <th class="py-3 px-4">Branch</th>
                        <th class="py-3 px-4">Distribution Box</th>
                        <th class="py-3 px-4">Ports</th>
                        <th class="py-3 px-4">Utilization</th>
                        <th class="py-3 px-4">Coordinates</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800/50" id="hierarchy-table-body">
                    @php
                        $boxes = $topologyData['gis_data']['distribution_boxes'] ?? collect();
                        $branches = $topologyData['gis_data']['branches']->keyBy('branch_id') ?? collect();
                        $subzones = $topologyData['gis_data']['subzones']->keyBy('subzone_id') ?? collect();
                        $zones = $topologyData['gis_data']['zones']->keyBy('zone_id') ?? collect();
                    @endphp
                    @foreach($boxes as $box)
                        @php
                            $branch = $branches->get($box->branch_id);
                            $subzone = $branch ? $subzones->get($branch->subzone_id) : null;
                            $zone = $subzone ? $zones->get($subzone->zone_id) : null;
                        @endphp
                        <tr class="hover:bg-slate-900/50 transition-colors cursor-pointer"
                            @click="selectFeature({{ json_encode([
                                'type' => 'Distribution Box',
                                'name' => $box->name,
                                'code' => $box->code,
                                'status' => $box->status,
                                'latitude' => $box->latitude,
                                'longitude' => $box->longitude,
                                'actions' => true,
                            ]) }})">
                            <td class="py-3 px-4 text-blue-300 font-medium">{{ $zone->name ?? 'N/A' }}</td>
                            <td class="py-3 px-4 text-cyan-300">{{ $subzone->name ?? 'N/A' }}</td>
                            <td class="py-3 px-4 text-indigo-300">{{ $branch->name ?? 'N/A' }}</td>
                            <td class="py-3 px-4 font-mono text-white">{{ $box->name }}</td>
                            <td class="py-3 px-4 font-mono text-slate-400">{{ $box->used_ports }} / {{ $box->total_ports }}</td>
                            <td class="py-3 px-4">
                                <div class="w-24 h-2 bg-slate-800 rounded-full overflow-hidden">
                                    <div class="h-full {{ $box->utilization_percentage > 80 ? 'bg-rose-400' : ($box->utilization_percentage > 60 ? 'bg-amber-400' : 'bg-emerald-400') }} transition-all duration-300"
                                         style="width: {{ min(100, $box->utilization_percentage) }}%"></div>
                                </div>
                                <span class="text-xs text-slate-500 ml-1">{{ number_format($box->utilization_percentage, 1) }}%</span>
                            </td>
                            <td class="py-3 px-4 text-xs font-mono text-slate-500">
                                {{ $box->latitude ? number_format($box->latitude, 6) : 'N/A' }},
                                {{ $box->longitude ? number_format($box->longitude, 6) : 'N/A' }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
</div>

@push('scripts')
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-sA+oV1J7e8YzC5pDWOc+gXoYaN5JcKvFqMlO8fF9Q1k=" crossorigin="" />
@endpush