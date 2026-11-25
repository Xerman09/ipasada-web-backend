import L from 'leaflet';

const BRAND = {
    navy: '#0F1E36',
    amber: '#F59E0B',
    emerald: '#10B981',
    sky: '#0284C7',
    crimson: '#DC2626',
};

const DEFAULT_CENTER = [14.0697, 121.3253];

export function baseMap(el, center = DEFAULT_CENTER, zoom = 16) {
    const map = L.map(el, { zoomControl: true, attributionControl: true }).setView(center, zoom);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors',
    }).addTo(map);
    // Leaflet measures its container on init; re-measure once Alpine has laid out the page.
    setTimeout(() => map.invalidateSize(), 150);
    return map;
}

function terminalLayer(t) {
    const group = L.layerGroup();
    if (t.lat == null || t.lng == null) return group;
    L.circle([t.lat, t.lng], {
        radius: t.radius ?? 50,
        color: t.is_active === false ? '#94A3B8' : BRAND.amber,
        weight: 2,
        fillOpacity: 0.12,
    }).addTo(group);
    L.circleMarker([t.lat, t.lng], { radius: 6, color: BRAND.navy, fillColor: BRAND.amber, fillOpacity: 1, weight: 2 })
        .bindTooltip(`${t.name}${t.toda_code ? ' · ' + t.toda_code : ''}`)
        .addTo(group);
    return group;
}

function sosMarker(s) {
    return L.circleMarker([s.lat, s.lng], {
        radius: 9,
        color: '#FFFFFF',
        weight: 2,
        fillColor: BRAND.crimson,
        fillOpacity: 1,
    }).bindTooltip(`SOS · ${s.status}${s.reporter ? ' · ' + s.reporter : ''}`);
}

export function registerMapComponents(Alpine) {
    /** Read-only overview map: terminals with geofence circles, optional SOS pins and driver pings. */
    Alpine.data('overviewMap', ({ terminals = [], sos = [], drivers = [] } = {}) => ({
        map: null,
        sosLayer: null,
        init() {
            const first = terminals.find((t) => t.lat != null);
            this.map = baseMap(this.$refs.map, first ? [first.lat, first.lng] : DEFAULT_CENTER, 15);
            const bounds = [];
            terminals.forEach((t) => {
                terminalLayer(t).addTo(this.map);
                if (t.lat != null) bounds.push([t.lat, t.lng]);
            });
            drivers.forEach((d) =>
                L.circleMarker([d.lat, d.lng], { radius: 5, color: '#FFFFFF', weight: 1, fillColor: BRAND.emerald, fillOpacity: 1 })
                    .bindTooltip(d.name)
                    .addTo(this.map),
            );
            this.sosLayer = L.layerGroup().addTo(this.map);
            this.setSos(sos);
            sos.forEach((s) => bounds.push([s.lat, s.lng]));
            if (bounds.length > 1) this.map.fitBounds(bounds, { padding: [32, 32], maxZoom: 16 });

            window.addEventListener('itrike:sos-updated', (e) => this.setSos(e.detail));
            window.addEventListener('itrike:focus', (e) => this.map.flyTo([e.detail.lat, e.detail.lng], 17));
        },
        setSos(list) {
            this.sosLayer.clearLayers();
            list.forEach((s) => sosMarker(s).addTo(this.sosLayer));
        },
    }));

    /** Terminal editor: click to place the centre point, slider sets the geofence radius. */
    Alpine.data('pointPicker', ({ lat = null, lng = null, radius = 50, context = [] } = {}) => ({
        lat,
        lng,
        radius,
        map: null,
        marker: null,
        circle: null,
        init() {
            const center = lat != null ? [lat, lng] : context[0] ?? DEFAULT_CENTER;
            this.map = baseMap(this.$refs.map, center, 17);
            if (context.length > 2) L.polygon(context, { color: BRAND.navy, weight: 1, dashArray: '4 4', fillOpacity: 0.03 }).addTo(this.map);
            this.map.on('click', (e) => {
                this.lat = +e.latlng.lat.toFixed(7);
                this.lng = +e.latlng.lng.toFixed(7);
                this.draw();
            });
            this.$watch('radius', () => this.draw());
            this.draw();
        },
        draw() {
            if (this.lat == null) return;
            const pos = [this.lat, this.lng];
            if (!this.marker) {
                this.marker = L.circleMarker(pos, { radius: 7, color: BRAND.navy, fillColor: BRAND.amber, fillOpacity: 1, weight: 2 }).addTo(this.map);
                this.circle = L.circle(pos, { radius: this.radius, color: BRAND.amber, weight: 2, fillOpacity: 0.15 }).addTo(this.map);
            }
            this.marker.setLatLng(pos);
            this.circle.setLatLng(pos).setRadius(Number(this.radius));
        },
    }));

    /** TODA boundary editor: click to add vertices, undo and clear. Emits [[lat,lng],...]. */
    Alpine.data('polygonPicker', ({ points = [] } = {}) => ({
        points,
        map: null,
        shape: null,
        get json() {
            return JSON.stringify(this.points);
        },
        init() {
            this.map = baseMap(this.$refs.map, points[0] ?? DEFAULT_CENTER, 15);
            this.shape = L.polygon([], { color: BRAND.sky, weight: 2, fillOpacity: 0.12 }).addTo(this.map);
            this.vertexLayer = L.layerGroup().addTo(this.map);
            this.map.on('click', (e) => {
                this.points.push([+e.latlng.lat.toFixed(7), +e.latlng.lng.toFixed(7)]);
                this.draw();
            });
            this.draw();
            if (this.points.length > 2) this.map.fitBounds(this.shape.getBounds(), { padding: [24, 24] });
        },
        undo() {
            this.points.pop();
            this.draw();
        },
        clear() {
            this.points = [];
            this.draw();
        },
        draw() {
            this.shape.setLatLngs(this.points);
            this.vertexLayer.clearLayers();
            this.points.forEach((p) =>
                L.circleMarker(p, { radius: 4, color: BRAND.navy, fillColor: '#FFFFFF', fillOpacity: 1, weight: 2 }).addTo(this.vertexLayer),
            );
        },
    }));

    /** Public share-link tracking map (polls the tracking JSON endpoint). */
    Alpine.data('trackingMap', ({ url, initial }) => ({
        data: initial,
        map: null,
        driver: null,
        init() {
            const { pickup, dropoff } = this.data;
            this.map = baseMap(this.$refs.map, [pickup.lat, pickup.lng], 16);
            L.circleMarker([pickup.lat, pickup.lng], { radius: 7, color: BRAND.navy, fillColor: BRAND.amber, fillOpacity: 1, weight: 2 })
                .bindTooltip('Pickup')
                .addTo(this.map);
            L.circleMarker([dropoff.lat, dropoff.lng], { radius: 7, color: BRAND.navy, fillColor: BRAND.sky, fillOpacity: 1, weight: 2 })
                .bindTooltip('Drop off')
                .addTo(this.map);
            this.map.fitBounds([[pickup.lat, pickup.lng], [dropoff.lat, dropoff.lng]], { padding: [48, 48] });
            this.drawDriver();
            setInterval(() => this.refresh(), 10000);
        },
        async refresh() {
            try {
                const res = await fetch(url, { headers: { Accept: 'application/json' } });
                if (res.ok) {
                    this.data = await res.json();
                    this.drawDriver();
                }
            } catch (e) {
                /* keep last known position */
            }
        },
        drawDriver() {
            const d = this.data.driver_location;
            if (!d) return;
            if (!this.driver) {
                this.driver = L.circleMarker([d.lat, d.lng], { radius: 8, color: '#FFFFFF', weight: 2, fillColor: BRAND.emerald, fillOpacity: 1 })
                    .bindTooltip('Tricycle')
                    .addTo(this.map);
            }
            this.driver.setLatLng([d.lat, d.lng]);
        },
    }));
}
