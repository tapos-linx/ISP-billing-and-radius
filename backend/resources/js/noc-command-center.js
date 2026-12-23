/**
 * NOC Command Center - Alpine.js Components
 * 
 * Handles interactive functionality for the NOC Command Center Filament page:
 * - Tab management
 * - Real-time data updates
 * - Alarm acknowledgment
 * - Node drain/announce actions
 */

// Initialize Alpine.js components for NOC Command Center
document.addEventListener('alpine:init', () => {
    // Main NOC Command Center component
    Alpine.data('nocCommandCenter', () => ({
        activeTab: 'topology',
        topologyData: {},
        selectedRegion: '',
        selectedDiagram: 'anycast_mesh',
        alarmRefreshInterval: 0,
        refreshTimer: null,

        init() {
            // Listen for Livewire events
            this.$watch('activeTab', (value) => {
                this.$dispatch('noc-tab-changed', { tab: value });
            });

            // Set up alarm auto-refresh
            this.setupAlarmRefresh();
        },

        setupAlarmRefresh() {
            if (this.alarmRefreshInterval > 0) {
                this.refreshTimer = setInterval(() => {
                    this.$dispatch('refreshAlarmsTable');
                }, this.alarmRefreshInterval);
            }
        },

        setAlarmRefreshInterval(interval) {
            this.alarmRefreshInterval = interval;
            if (this.refreshTimer) {
                clearInterval(this.refreshTimer);
            }
            this.setupAlarmRefresh();
        },

        switchTab(tab) {
            this.activeTab = tab;
        },

        viewNodeTelemetry(nodeCode) {
            this.$dispatch('view-node-telemetry', { nodeCode });
        },

        drainNode(nodeCode) {
            if (confirm(`Withdraw BGP route for ${nodeCode}? This will drain traffic from this node.`)) {
                this.$dispatch('drain-node', { nodeCode });
            }
        },

        announceNode(nodeCode) {
            if (confirm(`Re-announce BGP route for ${nodeCode}? This will restore traffic to this node.`)) {
                this.$dispatch('announce-node', { nodeCode });
            }
        },

        acknowledgeAlarm(alarmId) {
            this.$dispatch('acknowledge-alarm', { alarmId });
        },

        destroy() {
            if (this.refreshTimer) {
                clearInterval(this.refreshTimer);
            }
        },
    }));

    // GIS Map component
    Alpine.data('gisMap', () => ({
        map: null,
        layers: {},
        layerVisibility: {
            zones: true,
            subzones: true,
            branches: true,
            distribution_boxes: true,
            olts: true,
            onus: true,
        },
        selectedLayer: 'all',
        selectedFeature: null,
        heatmapEnabled: false,
        gisData: {},

        initMap(gisData = {}) {
            this.gisData = gisData;

            // Initialize Leaflet map
            this.map = L.map('noc-gis-map', {
                center: [23.8103, 90.4125], // Dhaka default
                zoom: 11,
                zoomControl: true,
                attributionControl: false,
            });

            // Add dark tile layer (CartoDB Dark Matter)
            L.tileLayer('https://{s}.basemaps.cartocdn.com/dark_all/{z}/{x}/{y}{r}.png', {
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors &copy; <a href="https://carto.com/attributions">CARTO</a>',
                subdomains: 'abcd',
                maxZoom: 19,
            }).addTo(this.map);

            // Add zoom control to top-right
            L.control.zoom({ position: 'topright' }).addTo(this.map);

            // Add scale control
            L.control.scale({ position: 'bottomleft', metric: true, imperial: false }).addTo(this.map);

            // Load all layers
            this.loadAllLayers();

            // Fit bounds to data if available
            this.fitBounds();
        },

        loadAllLayers() {
            const layerStyles = {
                zones: { color: '#3b82f6', fillColor: '#3b82f6', radius: 12, weight: 2 },
                subzones: { color: '#06b6d4', fillColor: '#06b6d4', radius: 10, weight: 2 },
                branches: { color: '#6366f1', fillColor: '#6366f1', radius: 8, weight: 2 },
                distribution_boxes: { color: '#f59e0b', fillColor: '#f59e0b', radius: 6, weight: 2 },
                olts: { color: '#a855f7', fillColor: '#a855f7', radius: 8, weight: 2 },
                onus: { color: '#22c55e', fillColor: '#22c55e', radius: 4, weight: 1 },
            };

            // Zones
            this.layers.zones = L.layerGroup();
            (this.gisData.zones || []).forEach(zone => {
                if (zone.latitude && zone.longitude) {
                    const marker = L.circleMarker([zone.latitude, zone.longitude], {
                        ...layerStyles.zones,
                        fillOpacity: 0.3,
                    }).bindTooltip(`<strong>${zone.name}</strong><br>Code: ${zone.code}<br>Status: ${zone.status}`, { direction: 'top' });
                    marker.zoneData = { type: 'Zone', ...zone };
                    marker.on('click', (e) => this.onFeatureClick(e, marker.zoneData));
                    marker.addTo(this.layers.zones);
                }
            });

            // Subzones
            this.layers.subzones = L.layerGroup();
            (this.gisData.subzones || []).forEach(sz => {
                if (sz.latitude && sz.longitude) {
                    const marker = L.circleMarker([sz.latitude, sz.longitude], {
                        ...layerStyles.subzones,
                        fillOpacity: 0.4,
                    }).bindTooltip(`<strong>${sz.name}</strong><br>Code: ${sz.code}<br>Status: ${sz.status}`, { direction: 'top' });
                    marker.subzoneData = { type: 'Subzone', ...sz };
                    marker.on('click', (e) => this.onFeatureClick(e, marker.subzoneData));
                    marker.addTo(this.layers.subzones);
                }
            });

            // Branches
            this.layers.branches = L.layerGroup();
            (this.gisData.branches || []).forEach(branch => {
                if (branch.latitude && branch.longitude) {
                    const marker = L.circleMarker([branch.latitude, branch.longitude], {
                        ...layerStyles.branches,
                        fillOpacity: 0.5,
                    }).bindTooltip(`<strong>${branch.name}</strong><br>Code: ${branch.code}<br>Status: ${branch.status}`, { direction: 'top' });
                    marker.branchData = { type: 'Branch', ...branch };
                    marker.on('click', (e) => this.onFeatureClick(e, marker.branchData));
                    marker.addTo(this.layers.branches);
                }
            });

            // Distribution Boxes
            this.layers.distribution_boxes = L.layerGroup();
            (this.gisData.distribution_boxes || []).forEach(box => {
                if (box.latitude && box.longitude) {
                    const utilization = box.total_ports > 0 ? (box.used_ports / box.total_ports) * 100 : 0;
                    const color = utilization > 80 ? '#f43f5e' : (utilization > 60 ? '#f59e0b' : '#22c55e');
                    const marker = L.circleMarker([box.latitude, box.longitude], {
                        ...layerStyles.distribution_boxes,
                        color: color,
                        fillColor: color,
                        fillOpacity: 0.7,
                    }).bindTooltip(`<strong>${box.name}</strong><br>Code: ${box.code}<br>Ports: ${box.used_ports}/${box.total_ports} (${utilization.toFixed(1)}%)<br>Status: ${box.status}`, { direction: 'top' });
                    marker.boxData = { type: 'Distribution Box', ...box, utilization };
                    marker.on('click', (e) => this.onFeatureClick(e, marker.boxData));
                    marker.addTo(this.layers.distribution_boxes);
                }
            });

            // OLTs - Place at their associated zone/subzone/branch coordinates
            this.layers.olts = L.layerGroup();
            this.placeOltsOnMap(layerStyles);

            // ONUs - Place at their associated distribution box/branch coordinates
            this.layers.onus = L.layerGroup();
            this.placeOnusOnMap(layerStyles);

            // Add all layers to map by default
            Object.values(this.layers).forEach(layer => layer.addTo(this.map));

            // Add layer control
            const overlays = {
                'Zones': this.layers.zones,
                'Subzones': this.layers.subzones,
                'Branches': this.layers.branches,
                'Distribution Boxes': this.layers.distribution_boxes,
                'OLTs': this.layers.olts,
                'ONUs': this.layers.onus,
            };
            L.control.layers(null, overlays, { position: 'topright', collapsed: false }).addTo(this.map);
        },

        placeOltsOnMap(layerStyles) {
            // OLTs don't have direct lat/long, associate via zone/branch
            const zones = (this.gisData.zones || []).reduce((acc, z) => { acc[z.zone_id] = z; return acc; }, {});
            const subzones = (this.gisData.subzones || []).reduce((acc, sz) => { acc[sz.subzone_id] = sz; return acc; }, {});
            const branches = (this.gisData.branches || []).reduce((acc, b) => { acc[b.branch_id] = b; return acc; }, {});

            (this.gisData.olts || []).forEach(olt => {
                // Try to find coordinates via zone/subzone/branch association
                let lat = null, lng = null, locationSource = 'Unknown';

                // For now, place OLTs at a default location or skip
                // In a real implementation, OLTs would be associated with a branch/zone
                // We'll use the first zone's coordinates as fallback
                if (Object.keys(zones).length > 0) {
                    const firstZone = Object.values(zones)[0];
                    lat = firstZone.latitude;
                    lng = firstZone.longitude;
                    locationSource = `Zone: ${firstZone.name} (fallback)`;
                }

                if (lat && lng) {
                    const marker = L.circleMarker([lat, lng], {
                        ...layerStyles.olts,
                        fillOpacity: 0.6,
                    }).bindTooltip(`<strong>${olt.name}</strong> (${olt.olt_id})<br>Vendor: ${olt.vendor}<br>IP: ${olt.ip_address}<br>Status: ${olt.status}<br>Location: ${locationSource}`, { direction: 'top' });
                    marker.oltData = { type: 'OLT', ...olt, locationSource };
                    marker.on('click', (e) => this.onFeatureClick(e, marker.oltData));
                    marker.addTo(this.layers.olts);
                }
            });
        },

        placeOnusOnMap(layerStyles) {
            // ONUs don't have direct lat/long, associate via distribution box/branch
            const boxes = (this.gisData.distribution_boxes || []).reduce((acc, b) => { acc[b.box_id] = b; return acc; }, {});
            const branches = (this.gisData.branches || []).reduce((acc, b) => { acc[b.branch_id] = b; return acc; }, {});

            (this.gisData.onus || []).slice(0, 200).forEach(onu => {
                let lat = null, lng = null, locationSource = 'Unknown';

                // Try to find coordinates via distribution box -> branch
                // Note: ONU model doesn't have box_id directly, would need to join through OLT -> branch
                // For now, use first branch coordinates as fallback
                if (Object.keys(branches).length > 0) {
                    const firstBranch = Object.values(branches)[0];
                    lat = firstBranch.latitude;
                    lng = firstBranch.longitude;
                    locationSource = `Branch: ${firstBranch.name} (fallback)`;
                }

                if (lat && lng) {
                    // Add small random offset to prevent overlapping
                    const offsetLat = lat + (Math.random() - 0.5) * 0.01;
                    const offsetLng = lng + (Math.random() - 0.5) * 0.01;

                    const marker = L.circleMarker([offsetLat, offsetLng], {
                        ...layerStyles.onus,
                        fillOpacity: 0.8,
                    }).bindTooltip(`<strong>ONU: ${onu.serial_number}</strong><br>OLT: ${onu.olt_id}<br>Status: ${onu.status}<br>Rx: ${onu.rx_power_dbm} dBm<br>Tx: ${onu.tx_power_dbm} dBm<br>Location: ${locationSource}`, { direction: 'top' });
                    marker.onuData = { type: 'ONU', ...onu, locationSource };
                    marker.on('click', (e) => this.onFeatureClick(e, marker.onuData));
                    marker.addTo(this.layers.onus);
                }
            });
        },

        onFeatureClick(e, data) {
            this.selectedFeature = data;
            this.$nextTick(() => {
                const panel = document.getElementById('map-info-panel');
                if (panel) panel.classList.remove('hidden');
            });
        },

        updateMapLayers() {
            Object.entries(this.layers).forEach(([key, layer]) => {
                if (this.selectedLayer === 'all' || this.selectedLayer === key) {
                    if (!this.map.hasLayer(layer)) layer.addTo(this.map);
                    this.layerVisibility[key] = true;
                } else {
                    if (this.map.hasLayer(layer)) this.map.removeLayer(layer);
                    this.layerVisibility[key] = false;
                }
            });
        },

        fitBounds() {
            const allMarkers = [];
            Object.values(this.layers).forEach(layer => {
                layer.eachLayer(marker => {
                    if (marker.getLatLng) allMarkers.push(marker.getLatLng());
                });
            });

            if (allMarkers.length > 0) {
                const bounds = L.latLngBounds(allMarkers);
                this.map.fitBounds(bounds, { padding: [50, 50] });
            }
        },

        toggleHeatmap() {
            this.heatmapEnabled = !this.heatmapEnabled;
            console.log('Heatmap toggled:', this.heatmapEnabled);
        },

        toggleLegend() {
            const items = document.getElementById('legend-items');
            if (items) items.classList.toggle('hidden');
        },

        centerOnFeature(feature) {
            if (feature.latitude && feature.longitude) {
                this.map.setView([feature.latitude, feature.longitude], 15);
            }
        },

        navigateToResource(feature) {
            console.log('Navigate to:', feature);
            // Example: window.location.href = `/admin/distribution-boxes/${feature.box_id}/edit`;
        },

        selectFeature(feature) {
            this.selectedFeature = feature;
            this.$nextTick(() => {
                const panel = document.getElementById('map-info-panel');
                if (panel) panel.classList.remove('hidden');
            });
        },
    }));

    // Diagram Menu component
    Alpine.data('diagramMenu', () => ({
        selectedDiagram: 'anycast_mesh',
        diagramMeta: { title: '', description: '', stats: {} },
        diagramLegend: '',
        topologyData: {},
        cytoscape: null,
        minimapCtx: null,

        initDiagrams(topologyData = {}) {
            this.topologyData = topologyData;
            this.renderDiagram();
        },

        async renderDiagram() {
            const container = document.getElementById('diagram-canvas');
            container.innerHTML = '<div class="w-full h-full flex items-center justify-center"><div class="text-slate-500">Loading diagram...</div></div>';

            // Load Cytoscape.js dynamically
            if (typeof cytoscape === 'undefined') {
                await this.loadCytoscape();
            }

            // Destroy existing instance
            if (this.cytoscape) {
                this.cytoscape.destroy();
            }

            // Render selected diagram
            switch (this.selectedDiagram) {
                case 'anycast_mesh':
                    this.renderAnycastMesh();
                    break;
                case 'olt_onu_tree':
                    this.renderOltOnuTree();
                    break;
                case 'network_device_mesh':
                    this.renderNetworkDeviceMesh();
                    break;
                case 'geographic_hierarchy':
                    this.renderGeographicHierarchy();
                    break;
                case 'alarm_correlation':
                    this.renderAlarmCorrelation();
                    break;
                case 'fiber_span_topology':
                    this.renderFiberSpanTopology();
                    break;
                case 'capacity_heatmap':
                    this.renderCapacityHeatmap();
                    break;
                case 'service_path':
                    this.renderServicePath();
                    break;
            }
        },

        loadCytoscape() {
            return new Promise((resolve) => {
                const script = document.createElement('script');
                script.src = 'https://unpkg.com/cytoscape@3.28.1/dist/cytoscape.min.js';
                script.onload = () => {
                    // Also load dagre for hierarchical layout
                    const dagreScript = document.createElement('script');
                    dagreScript.src = 'https://unpkg.com/dagre@0.8.5/dist/dagre.min.js';
                    dagreScript.onload = () => {
                        const cytoscapeDagre = document.createElement('script');
                        cytoscapeDagre.src = 'https://unpkg.com/cytoscape-dagre@2.5.0/cytoscape-dagre.min.js';
                        cytoscapeDagre.onload = () => {
                            cytoscape.use(window.dagre);
                            resolve();
                        };
                        document.head.appendChild(cytoscapeDagre);
                    };
                    document.head.appendChild(dagreScript);
                };
                document.head.appendChild(script);
            });
        },

        renderAnycastMesh() {
            const nodes = this.topologyData.anycast?.nodes || [];
            const elements = [];

            nodes.forEach(node => {
                elements.push({
                    group: 'nodes',
                    data: {
                        id: node.node_code,
                        label: node.node_code,
                        pop: node.pop_name,
                        region: node.region,
                        vip: node.vip_ipv4,
                        physical: node.physical_ip,
                        latency: node.auth_latency_ms,
                        replLag: node.replication_lag_seconds,
                        announced: node.is_announced,
                        status: node.status,
                    },
                    classes: node.is_announced ? 'announced' : 'draining',
                });
            });

            const regions = {};
            nodes.filter(n => n.is_announced).forEach(node => {
                if (!regions[node.region]) regions[node.region] = [];
                regions[node.region].push(node);
            });

            Object.values(regions).forEach(regionNodes => {
                for (let i = 0; i < regionNodes.length; i++) {
                    for (let j = i + 1; j < regionNodes.length; j++) {
                        elements.push({
                            group: 'edges',
                            data: {
                                id: `edge-${regionNodes[i].node_code}-${regionNodes[j].node_code}`,
                                source: regionNodes[i].node_code,
                                target: regionNodes[j].node_code,
                                type: 'bgp_mesh',
                            },
                        });
                    }
                }
            });

            const announcedNodes = nodes.filter(n => n.is_announced);
            for (let i = 0; i < announcedNodes.length; i++) {
                for (let j = i + 1; j < announcedNodes.length; j++) {
                    if (announcedNodes[i].region !== announcedNodes[j].region) {
                        elements.push({
                            group: 'edges',
                            data: {
                                id: `edge-inter-${announcedNodes[i].node_code}-${announcedNodes[j].node_code}`,
                                source: announcedNodes[i].node_code,
                                target: announcedNodes[j].node_code,
                                type: 'inter_region',
                            },
                        });
                    }
                }
            }

            this.initCytoscape(elements, {
                title: 'Anycast RADIUS Mesh Topology',
                description: 'BGP Anycast mesh with health-based route withdrawal. Green = Announced, Red = Draining.',
                stats: {
                    nodes: nodes.length,
                    edges: elements.filter(e => e.group === 'edges').length,
                    regions: Object.keys(regions).length,
                },
            });
        },

        renderOltOnuTree() {
            const olts = this.topologyData.olts || [];
            const elements = [];

            olts.forEach(olt => {
                elements.push({
                    group: 'nodes',
                    data: {
                        id: `olt-${olt.olt_id}`,
                        label: `${olt.name} (${olt.olt_id})`,
                        type: 'olt',
                        vendor: olt.vendor,
                        ip: olt.ip_address,
                        status: olt.status,
                        activeOnus: olt.active_onus,
                        totalOnus: olt.total_onus,
                        utilization: olt.utilization_pct,
                    },
                    classes: 'olt-node',
                });

                for (let i = 0; i < Math.min(olt.active_onus, 20); i++) {
                    const onuId = `onu-${olt.olt_id}-${i}`;
                    elements.push({
                        group: 'nodes',
                        data: {
                            id: onuId,
                            label: `ONU-${i+1}`,
                            type: 'onu',
                            parentOlt: olt.olt_id,
                        },
                        classes: 'onu-node',
                    });

                    elements.push({
                        group: 'edges',
                        data: {
                            id: `edge-${olt.olt_id}-${onuId}`,
                            source: `olt-${olt.olt_id}`,
                            target: onuId,
                            type: 'pon',
                        },
                    });
                }
            });

            this.initCytoscape(elements, {
                title: 'OLT/ONU Tree Topology',
                description: 'GPON hierarchy showing OLT chassis with provisioned ONU children. Shows utilization per OLT.',
                stats: {
                    nodes: elements.filter(e => e.group === 'nodes').length,
                    edges: elements.filter(e => e.group === 'edges').length,
                    regions: olts.length,
                    utilization: olts.length > 0 ? Math.round(olts.reduce((a, b) => a + b.utilization_pct, 0) / olts.length) : 0,
                },
            }, 'dagre');
        },

        renderNetworkDeviceMesh() {
            const devices = this.topologyData.network_devices || [];
            const elements = [];

            devices.forEach(device => {
                elements.push({
                    group: 'nodes',
                    data: {
                        id: device.device_id,
                        label: device.name,
                        type: device.device_type,
                        ip: device.ip_address,
                        status: device.status,
                        latency: device.icmp_latency_ms,
                        loss: device.packet_loss_percent,
                        cpu: device.cpu_utilization_percent,
                        ram: device.ram_utilization_percent,
                    },
                    classes: `device-node status-${device.status}`,
                });
            });

            for (let i = 0; i < devices.length; i++) {
                for (let j = i + 1; j < Math.min(i + 3, devices.length); j++) {
                    elements.push({
                        group: 'edges',
                        data: {
                            id: `edge-${devices[i].device_id}-${devices[j].device_id}`,
                            source: devices[i].device_id,
                            target: devices[j].device_id,
                            type: 'network_link',
                        },
                    });
                }
            }

            this.initCytoscape(elements, {
                title: 'Network Device Mesh',
                description: 'SNMP/ICMP monitored devices with real-time telemetry. Edge = online, Amber = degraded, Red = offline.',
                stats: {
                    nodes: devices.length,
                    edges: elements.filter(e => e.group === 'edges').length,
                    regions: 1,
                },
            });
        },

        renderGeographicHierarchy() {
            const gis = this.topologyData.gis_data || {};
            const elements = [];

            (gis.zones || []).forEach(zone => {
                elements.push({
                    group: 'nodes',
                    data: {
                        id: `zone-${zone.zone_id}`,
                        label: zone.name,
                        type: 'zone',
                        code: zone.code,
                        status: zone.status,
                    },
                    classes: 'zone-node',
                });
            });

            (gis.subzones || []).forEach(sz => {
                elements.push({
                    group: 'nodes',
                    data: {
                        id: `subzone-${sz.subzone_id}`,
                        label: sz.name,
                        type: 'subzone',
                        code: sz.code,
                        status: sz.status,
                        parent: `zone-${sz.zone_id}`,
                    },
                    classes: 'subzone-node',
                });

                elements.push({
                    group: 'edges',
                    data: {
                        id: `edge-zone-${sz.zone_id}-subzone-${sz.subzone_id}`,
                        source: `zone-${sz.zone_id}`,
                        target: `subzone-${sz.subzone_id}`,
                        type: 'hierarchy',
                    },
                });
            });

            (gis.branches || []).forEach(branch => {
                elements.push({
                    group: 'nodes',
                    data: {
                        id: `branch-${branch.branch_id}`,
                        label: branch.name,
                        type: 'branch',
                        code: branch.code,
                        status: branch.status,
                        parent: `subzone-${branch.subzone_id}`,
                    },
                    classes: 'branch-node',
                });

                elements.push({
                    group: 'edges',
                    data: {
                        id: `edge-subzone-${branch.subzone_id}-branch-${branch.branch_id}`,
                        source: `subzone-${branch.subzone_id}`,
                        target: `branch-${branch.branch_id}`,
                        type: 'hierarchy',
                    },
                });
            });

            (gis.distribution_boxes || []).slice(0, 50).forEach(box => {
                elements.push({
                    group: 'nodes',
                    data: {
                        id: `box-${box.box_id}`,
                        label: box.name,
                        type: 'distribution_box',
                        code: box.code,
                        status: box.status,
                        utilization: box.utilization_percentage,
                        parent: `branch-${box.branch_id}`,
                    },
                    classes: 'box-node',
                });

                elements.push({
                    group: 'edges',
                    data: {
                        id: `edge-branch-${box.branch_id}-box-${box.box_id}`,
                        source: `branch-${box.branch_id}`,
                        target: `box-${box.box_id}`,
                        type: 'hierarchy',
                    },
                });
            });

            this.initCytoscape(elements, {
                title: 'Geographic Hierarchy (Zone → Subzone → Branch → Box)',
                description: 'Multi-level geographic hierarchy showing network infrastructure placement. Color-coded by utilization.',
                stats: {
                    nodes: elements.filter(e => e.group === 'nodes').length,
                    edges: elements.filter(e => e.group === 'edges').length,
                    regions: (gis.zones || []).length,
                },
            }, 'dagre');
        },

        renderAlarmCorrelation() {
            const elements = [
                { group: 'nodes', data: { id: 'root-1', label: 'OLT-DHK-01 Down', type: 'root_cause', severity: 'critical', time: '2026-12-16 10:30' }, classes: 'alarm-root' },
                { group: 'nodes', data: { id: 'alarm-1', label: 'ONU-1 LOS', type: 'los', severity: 'critical', suppressedBy: 'root-1' }, classes: 'alarm-suppressed' },
                { group: 'nodes', data: { id: 'alarm-2', label: 'ONU-2 LOS', type: 'los', severity: 'critical', suppressedBy: 'root-1' }, classes: 'alarm-suppressed' },
                { group: 'nodes', data: { id: 'alarm-3', label: 'ONU-3 High Latency', type: 'high_latency', severity: 'major', suppressedBy: 'root-1' }, classes: 'alarm-suppressed' },
                { group: 'edges', data: { id: 'e1', source: 'root-1', target: 'alarm-1', type: 'suppresses' } },
                { group: 'edges', data: { id: 'e2', source: 'root-1', target: 'alarm-2', type: 'suppresses' } },
                { group: 'edges', data: { id: 'e3', source: 'root-1', target: 'alarm-3', type: 'suppresses' } },
            ];

            this.initCytoscape(elements, {
                title: 'Alarm Correlation Tree',
                description: 'Root cause analysis with alarm suppression. Red = Root Cause, Orange = Suppressed Alarms.',
                stats: {
                    nodes: elements.filter(e => e.group === 'nodes').length,
                    edges: elements.filter(e => e.group === 'edges').length,
                    regions: 1,
                },
            }, 'dagre');
        },

        renderFiberSpanTopology() {
            const elements = [
                { group: 'nodes', data: { id: 'olt-1', label: 'OLT-DHK-01', type: 'olt' }, classes: 'olt-node' },
                { group: 'nodes', data: { id: 'splitter-1', label: 'Splitter 1:32', type: 'splitter' }, classes: 'splitter-node' },
                { group: 'nodes', data: { id: 'span-1', label: 'Fiber Span A\n1.2km', type: 'fiber_span', distance: '1.2km', loss: '3.2dB' }, classes: 'span-node' },
                { group: 'nodes', data: { id: 'fault-1', label: 'FAULT: Fiber Cut\n@ 1.4km (Reflection 100%)', type: 'fault' }, classes: 'fault-node' },
                { group: 'edges', data: { id: 'e1', source: 'olt-1', target: 'splitter-1', type: 'fiber' } },
                { group: 'edges', data: { id: 'e2', source: 'splitter-1', target: 'span-1', type: 'fiber' } },
                { group: 'edges', data: { id: 'e3', source: 'span-1', target: 'fault-1', type: 'fault_link' } },
            ];

            this.initCytoscape(elements, {
                title: 'Fiber Span Topology (OTDR Physics Engine)',
                description: 'Optical fiber spans with OTDR fault localization. Distance calculated from round-trip reflection delay (d = c·t / 2n).',
                stats: {
                    nodes: elements.filter(e => e.group === 'nodes').length,
                    edges: elements.filter(e => e.group === 'edges').length,
                    regions: 1,
                },
            });
        },

        renderCapacityHeatmap() {
            const olts = this.topologyData.olts || [];
            const elements = [];

            olts.forEach(olt => {
                const color = olt.utilization_pct > 80 ? '#f43f5e' : (olt.utilization_pct > 60 ? '#f59e0b' : '#22c55e');
                elements.push({
                    group: 'nodes',
                    data: {
                        id: `olt-${olt.olt_id}`,
                        label: `${olt.name}\n${olt.utilization_pct.toFixed(1)}%`,
                        type: 'olt',
                        utilization: olt.utilization_pct,
                        color: color,
                    },
                    classes: 'capacity-node',
                });
            });

            this.initCytoscape(elements, {
                title: 'Capacity Utilization Heatmap',
                description: 'OLT utilization percentage. Red >80%, Amber 60-80%, Green <60%.',
                stats: {
                    nodes: elements.length,
                    edges: 0,
                    regions: olts.length,
                    utilization: olts.length > 0 ? Math.round(olts.reduce((a, b) => a + b.utilization_pct, 0) / olts.length) : 0,
                },
            }, 'grid');
        },

        renderServicePath() {
            const elements = [
                { group: 'nodes', data: { id: 'subscriber', label: 'Subscriber\n(CPE)', type: 'subscriber' }, classes: 'subscriber-node' },
                { group: 'nodes', data: { id: 'onu', label: 'ONU\n(GPON)', type: 'onu' }, classes: 'onu-node' },
                { group: 'nodes', data: { id: 'olt', label: 'OLT\n(Chassis)', type: 'olt' }, classes: 'olt-node' },
                { group: 'nodes', data: { id: 'aggregation', label: 'Aggregation\nSwitch', type: 'aggregation' }, classes: 'aggregation-node' },
                { group: 'nodes', data: { id: 'core', label: 'Core\nRouter', type: 'core' }, classes: 'core-node' },
                { group: 'nodes', data: { id: 'radius', label: 'Anycast\nRADIUS', type: 'radius' }, classes: 'radius-node' },
                { group: 'nodes', data: { id: 'internet', label: 'Internet\nGateway', type: 'internet' }, classes: 'internet-node' },

                { group: 'edges', data: { id: 'e1', source: 'subscriber', target: 'onu', type: 'ethernet', latency: '1ms' } },
                { group: 'edges', data: { id: 'e2', source: 'onu', target: 'olt', type: 'gpon', latency: '2ms' } },
                { group: 'edges', data: { id: 'e3', source: 'olt', target: 'aggregation', type: 'uplink', latency: '1ms' } },
                { group: 'edges', data: { id: 'e4', source: 'aggregation', target: 'core', type: 'backbone', latency: '3ms' } },
                { group: 'edges', data: { id: 'e5', source: 'core', target: 'radius', type: 'radius_auth', latency: '<10ms' } },
                { group: 'edges', data: { id: 'e6', source: 'radius', target: 'internet', type: 'access', latency: '5ms' } },
            ];

            this.initCytoscape(elements, {
                title: 'End-to-End Service Path',
                description: 'Complete data path from subscriber CPE to Internet gateway via Anycast RADIUS AAA. Latency budget per hop shown.',
                stats: {
                    nodes: elements.filter(e => e.group === 'nodes').length,
                    edges: elements.filter(e => e.group === 'edges').length,
                    regions: 1,
                },
            }, 'dagre');
        },

        initCytoscape(elements, meta, layout = 'cose') {
            const container = document.getElementById('diagram-canvas');

            const styles = [
                { selector: 'node', style: { 'label': 'data(label)', 'text-valign': 'center', 'text-halign': 'center', 'font-size': '10px', 'font-family': 'monospace', 'color': '#e2e8f0', 'text-outline-width': 2, 'text-outline-color': '#0f172a', 'background-color': '#1e293b', 'border-width': 2, 'border-color': '#334155', 'width': 'label', 'height': 'label', 'padding': '8px', 'min-width': '60px', 'min-height': '30px' } },
                { selector: 'edge', style: { 'width': 1.5, 'line-color': '#475569', 'target-arrow-shape': 'triangle', 'target-arrow-color': '#475569', 'curve-style': 'bezier', 'label': 'data(label)', 'font-size': '8px', 'color': '#94a3b8' } },
                { selector: '.announced', style: { 'background-color': '#064e3b', 'border-color': '#22c55e', 'border-width': 3 } },
                { selector: '.draining', style: { 'background-color': '#7f1d1d', 'border-color': '#f43f5e', 'border-width': 3 } },
                { selector: '.olt-node', style: { 'background-color': '#4c1d95', 'border-color': '#a855f7', 'shape': 'rectangle' } },
                { selector: '.onu-node', style: { 'background-color': '#064e3b', 'border-color': '#22c55e', 'shape': 'ellipse', 'width': 40, 'height': 40 } },
                { selector: '.device-node.status-online', style: { 'background-color': '#064e3b', 'border-color': '#22c55e' } },
                { selector: '.device-node.status-degraded', style: { 'background-color': '#78350f', 'border-color': '#f59e0b' } },
                { selector: '.device-node.status-offline', style: { 'background-color': '#7f1d1d', 'border-color': '#f43f5e' } },
                { selector: '.zone-node', style: { 'background-color': '#1e3a5f', 'border-color': '#3b82f6', 'shape': 'rectangle' } },
                { selector: '.subzone-node', style: { 'background-color': '#155e75', 'border-color': '#06b6d4', 'shape': 'round-rectangle' } },
                { selector: '.branch-node', style: { 'background-color': '#312e81', 'border-color': '#6366f1', 'shape': 'diamond' } },
                { selector: '.box-node', style: { 'background-color': '#78350f', 'border-color': '#f59e0b', 'shape': 'hexagon' } },
                { selector: '.alarm-root', style: { 'background-color': '#7f1d1d', 'border-color': '#f43f5e', 'border-width': 4, 'shape': 'octagon' } },
                { selector: '.alarm-suppressed', style: { 'background-color': '#78350f', 'border-color': '#f59e0b', 'shape': 'vee' } },
                { selector: '.fault-node', style: { 'background-color': '#7f1d1d', 'border-color': '#f43f5e', 'border-width': 4, 'shape': 'star' } },
                { selector: '.span-node', style: { 'background-color': '#1e3a5f', 'border-color': '#3b82f6', 'shape': 'rectangle' } },
                { selector: '.splitter-node', style: { 'background-color': '#312e81', 'border-color': '#6366f1', 'shape': 'diamond' } },
                { selector: '.capacity-node', style: { 'background-color': 'data(color)', 'border-color': 'data(color)', 'shape': 'rectangle' } },
                { selector: '.subscriber-node', style: { 'background-color': '#1e3a5f', 'border-color': '#3b82f6', 'shape': 'round-rectangle' } },
                { selector: '.aggregation-node', style: { 'background-color': '#312e81', 'border-color': '#6366f1', 'shape': 'rectangle' } },
                { selector: '.core-node', style: { 'background-color': '#4c1d95', 'border-color': '#a855f7', 'shape': 'rectangle' } },
                { selector: '.radius-node', style: { 'background-color': '#064e3b', 'border-color': '#22c55e', 'shape': 'octagon' } },
                { selector: '.internet-node', style: { 'background-color': '#1e3a5f', 'border-color': '#3b82f6', 'shape': 'round-rectangle' } },
                { selector: 'edge[type="bgp_mesh"]', style: { 'line-color': '#22c55e', 'target-arrow-color': '#22c55e', 'line-style': 'solid', 'width': 2 } },
                { selector: 'edge[type="inter_region"]', style: { 'line-color': '#06b6d4', 'target-arrow-color': '#06b6d4', 'line-style': 'dashed', 'width': 1.5 } },
                { selector: 'edge[type="pon"]', style: { 'line-color': '#a855f7', 'target-arrow-color': '#a855f7', 'width': 2 } },
                { selector: 'edge[type="network_link"]', style: { 'line-color': '#64748b', 'target-arrow-color': '#64748b', 'width': 1 } },
                { selector: 'edge[type="hierarchy"]', style: { 'line-color': '#64748b', 'target-arrow-color': '#64748b', 'width': 1.5, 'line-style': 'dotted' } },
                { selector: 'edge[type="suppresses"]', style: { 'line-color': '#f59e0b', 'target-arrow-color': '#f59e0b', 'width': 2, 'line-style': 'dashed' } },
                { selector: 'edge[type="fiber"]', style: { 'line-color': '#3b82f6', 'target-arrow-color': '#3b82f6', 'width': 2 } },
                { selector: 'edge[type="fault_link"]', style: { 'line-color': '#f43f5e', 'target-arrow-color': '#f43f5e', 'width': 3, 'line-style': 'dashed' } },
                { selector: 'edge[type="ethernet"]', style: { 'line-color': '#3b82f6', 'target-arrow-color': '#3b82f6', 'label': 'data(latency)', 'width': 2 } },
                { selector: 'edge[type="gpon"]', style: { 'line-color': '#a855f7', 'target-arrow-color': '#a855f7', 'label': 'data(latency)', 'width': 2 } },
                { selector: 'edge[type="uplink"]', style: { 'line-color': '#6366f1', 'target-arrow-color': '#6366f1', 'label': 'data(latency)', 'width': 2 } },
                { selector: 'edge[type="backbone"]', style: { 'line-color': '#8b5cf6', 'target-arrow-color': '#8b5cf6', 'label': 'data(latency)', 'width': 2 } },
                { selector: 'edge[type="radius_auth"]', style: { 'line-color': '#22c55e', 'target-arrow-color': '#22c55e', 'label': 'data(latency)', 'width': 3 } },
                { selector: 'edge[type="access"]', style: { 'line-color': '#3b82f6', 'target-arrow-color': '#3b82f6', 'label': 'data(latency)', 'width': 2 } },
                { selector: ':selected', style: { 'border-width': 4, 'border-color': '#fbbf24', 'z-index': 9999 } },
            ];

            this.cytoscape = cytoscape({
                container: container,
                elements: elements,
                style: styles,
                layout: {
                    name: layout,
                    animate: true,
                    animationDuration: 500,
                    fit: true,
                    padding: 50,
                    ...(layout === 'dagre' && { rankDir: 'TB', nodeSep: 80, rankSep: 100, edgeSep: 20 }),
                    ...(layout === 'grid' && { rows: Math.ceil(Math.sqrt(elements.filter(e => e.group === 'nodes').length)), cols: Math.ceil(Math.sqrt(elements.filter(e => e.group === 'nodes').length)) }),
                    ...(layout === 'cose' && { nodeRepulsion: 4000, idealEdgeLength: 100, edgeElasticity: 0.5, nestingFactor: 1.2, gravity: 80, numIter: 1000 }),
                },
                zoomingEnabled: true,
                userZoomingEnabled: true,
                panzoom: true,
                boxSelectionEnabled: true,
                selectionType: 'single',
            });

            this.diagramMeta = meta;
            this.generateLegend(elements);

            this.cytoscape.on('tap', 'node', (e) => {
                const node = e.target;
                console.log('Node clicked:', node.data());
            });

            this.cytoscape.on('tap', (e) => {
                if (e.target === this.cytoscape) {
                    this.cytoscape.elements().unselect();
                }
            });

            this.updateMinimap();
        },

        generateLegend(elements) {
            const nodeTypes = [...new Set(elements.filter(e => e.group === 'nodes').map(e => e.classes))];
            const legends = nodeTypes.map(cls => {
                const colorMap = {
                    'announced': { color: '#22c55e', label: 'Announced (BGP Active)' },
                    'draining': { color: '#f43f5e', label: 'Draining (Withdrawn)' },
                    'olt-node': { color: '#a855f7', label: 'OLT Chassis' },
                    'onu-node': { color: '#22c55e', label: 'ONU (Provisioned)' },
                    'device-node status-online': { color: '#22c55e', label: 'Device Online' },
                    'device-node status-degraded': { color: '#f59e0b', label: 'Device Degraded' },
                    'device-node status-offline': { color: '#f43f5e', label: 'Device Offline' },
                    'zone-node': { color: '#3b82f6', label: 'Zone' },
                    'subzone-node': { color: '#06b6d4', label: 'Subzone' },
                    'branch-node': { color: '#6366f1', label: 'Branch' },
                    'box-node': { color: '#f59e0b', label: 'Distribution Box' },
                    'alarm-root': { color: '#f43f5e', label: 'Root Cause Alarm' },
                    'alarm-suppressed': { color: '#f59e0b', label: 'Suppressed Alarm' },
                    'fault-node': { color: '#f43f5e', label: 'Fiber Fault' },
                    'span-node': { color: '#3b82f6', label: 'Fiber Span' },
                    'splitter-node': { color: '#6366f1', label: 'Splitter' },
                    'subscriber-node': { color: '#3b82f6', label: 'Subscriber CPE' },
                    'aggregation-node': { color: '#6366f1', label: 'Aggregation Switch' },
                    'core-node': { color: '#a855f7', label: 'Core Router' },
                    'radius-node': { color: '#22c55e', label: 'Anycast RADIUS' },
                    'internet-node': { color: '#3b82f6', label: 'Internet Gateway' },
                };
                const info = colorMap[cls] || { color: '#64748b', label: cls };
                return `<div class="flex items-center gap-2"><div class="w-3 h-3 rounded border-2" style="border-color: ${info.color}"></div><span class="text-xs text-slate-300">${info.label}</span></div>`;
            }).join('');

            this.diagramLegend = legends;
        },

        updateMinimap() {
            if (!this.cytoscape) return;
            const canvas = document.getElementById('minimap-canvas');
            if (!canvas) return;
            const ctx = canvas.getContext('2d');
            const cy = this.cytoscape;

            ctx.clearRect(0, 0, 192, 192);
            ctx.fillStyle = '#0f172a';
            ctx.fillRect(0, 0, 192, 192);

            const bounds = cy.elements().boundingBox();
            const scaleX = 192 / bounds.w;
            const scaleY = 192 / bounds.h;
            const scale = Math.min(scaleX, scaleY) * 0.9;
            const offsetX = (192 - bounds.w * scale) / 2 - bounds.x1 * scale;
            const offsetY = (192 - bounds.h * scale) / 2 - bounds.y1 * scale;

            cy.nodes().forEach(node => {
                const pos = node.position();
                const x = pos.x * scale + offsetX;
                const y = pos.y * scale + offsetY;
                const classes = node.classes();
                let color = '#64748b';
                if (classes.includes('announced')) color = '#22c55e';
                else if (classes.includes('draining')) color = '#f43f5e';
                else if (classes.includes('olt-node')) color = '#a855f7';
                else if (classes.includes('onu-node')) color = '#22c55e';
                else if (classes.includes('fault-node')) color = '#f43f5e';

                ctx.beginPath();
                ctx.arc(x, y, 2, 0, Math.PI * 2);
                ctx.fillStyle = color;
                ctx.fill();
            });
        },

        exportDiagram() {
            if (!this.cytoscape) return;
            const svg = this.cytoscape.svg({ scale: 2, full: true, bg: '#0f172a' });
            const blob = new Blob([svg], { type: 'image/svg+xml' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `noc-diagram-${this.selectedDiagram}-${new Date().toISOString().slice(0,10)}.svg`;
            a.click();
            URL.revokeObjectURL(url);
        },

        toggleFullscreen() {
            const container = document.getElementById('diagram-canvas');
            if (!document.fullscreenElement) {
                container.requestFullscreen().catch(err => console.error(err));
            } else {
                document.exitFullscreen();
            }
        },
    }));
});

// Initialize Alpine.js if not already initialized
if (typeof Alpine !== 'undefined') {
    Alpine.start();
}