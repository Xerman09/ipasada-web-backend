import L from 'leaflet';

const BRAND = {
    navy: '#0F1E36',
    amber: '#F59E0B',
    emerald: '#10B981',
    sky: '#0284C7',
    crimson: '#DC2626',
};

const DEFAULT_CENTER = [14.0697, 121.3253];

/** Escapes user-typed text (names, addresses) before it goes into popup HTML. */
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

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
        .bindTooltip(`${esc(t.name)}${t.toda_code ? ' · ' + esc(t.toda_code) : ''}`)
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
    }).bindTooltip(`SOS · ${esc(s.status)}${s.reporter ? ' · ' + esc(s.reporter) : ''}`);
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
                    .bindTooltip(esc(d.name))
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

    /**
     * Live operations map: on-duty drivers (coloured by on trip / in queue / online), active trip
     * stops, terminal queues and open SOS alerts. Polls the feed every 10 seconds; links in the
     * popups use URL templates with __ID__ in place of the id.
     */
    Alpine.data('liveOpsMap', ({ feedUrl, initial, links = {} }) => ({
        data: initial,
        toda: '',
        updatedAt: new Date(),
        error: null,
        map: null,
        layers: {},
        fitted: false,
        show: { drivers: true, trips: true, terminals: true, sos: true },
        init() {
            this.map = baseMap(this.$refs.map, DEFAULT_CENTER, 14);
            ['terminals', 'trips', 'drivers', 'sos'].forEach((k) => (this.layers[k] = L.layerGroup().addTo(this.map)));
            this.draw();
            this.$watch('toda', () => {
                this.fitted = false;
                this.refresh();
            });
            this.$watch('show', () => this.applyVisibility(), { deep: true });
            setInterval(() => this.refresh(), 10000);
        },
        link(kind, id) {
            return links[kind] && id ? links[kind].replace('__ID__', id) : null;
        },
        async refresh() {
            try {
                const url = new URL(feedUrl, window.location.origin);
                if (this.toda) url.searchParams.set('toda', this.toda);
                const res = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                if (!res.ok) throw new Error(String(res.status));
                this.data = await res.json();
                this.updatedAt = new Date();
                this.error = null;
                this.draw();
            } catch (e) {
                this.error = 'Could not refresh. Retrying in 10 seconds.';
            }
        },
        applyVisibility() {
            Object.entries(this.show).forEach(([k, on]) => (on ? this.layers[k].addTo(this.map) : this.layers[k].remove()));
        },
        draw() {
            const d = this.data;
            const bounds = [];
            Object.values(this.layers).forEach((l) => l.clearLayers());

            d.terminals.forEach((t) => {
                terminalLayer(t).addTo(this.layers.terminals);
                L.marker([t.lat, t.lng], {
                    icon: L.divIcon({ className: '', html: `<span style="background:${BRAND.navy};color:#fff;border-radius:9999px;padding:1px 7px;font:600 11px sans-serif;white-space:nowrap">${Number(t.queue)} in queue</span>`, iconAnchor: [-8, 22] }),
                    interactive: false,
                }).addTo(this.layers.terminals);
                bounds.push([t.lat, t.lng]);
            });

            d.trips.forEach((trip) =>
                trip.stops.forEach((s) => {
                    const ride = this.link('ride', s.booking_id);
                    const html = `<b>${esc(trip.driver ?? 'Driver')}</b>${trip.plate ? ' · ' + esc(trip.plate) : ''}<br>${s.boarded ? 'On board, going to ' : 'Pickup, then '}${esc(s.dropoff.address ?? 'a pinned drop-off')}${ride ? `<br><a href="${ride}">Open ride</a>` : ''}`;
                    if (!s.boarded) {
                        L.circleMarker([s.pickup.lat, s.pickup.lng], { radius: 6, color: BRAND.navy, weight: 2, fillColor: '#FFFFFF', fillOpacity: 1 }).bindPopup(html).addTo(this.layers.trips);
                    }
                    L.circleMarker([s.dropoff.lat, s.dropoff.lng], { radius: 6, color: BRAND.navy, weight: 2, fillColor: BRAND.sky, fillOpacity: 1 }).bindPopup(html).addTo(this.layers.trips);
                    const driver = d.drivers.find((x) => x.id === trip.driver_id);
                    if (driver) {
                        L.polyline([[driver.lat, driver.lng], s.boarded ? [s.dropoff.lat, s.dropoff.lng] : [s.pickup.lat, s.pickup.lng]], { color: BRAND.sky, weight: 2, dashArray: '6 6' }).addTo(this.layers.trips);
                    }
                }),
            );

            const colour = { ON_TRIP: BRAND.sky, IN_QUEUE: BRAND.amber, ONLINE: BRAND.emerald };
            const label = { ON_TRIP: 'On a trip', IN_QUEUE: 'In queue', ONLINE: 'Online' };
            d.drivers.forEach((x) => {
                const conduct = this.link('conduct', x.profile_id);
                L.circleMarker([x.lat, x.lng], { radius: 8, color: '#FFFFFF', weight: 2, fillColor: colour[x.state], fillOpacity: 1 })
                    .bindPopup(`<b>${esc(x.name)}</b>${x.toda ? ' · ' + esc(x.toda) + (x.body_number ? ' ' + esc(x.body_number) : '') : ''}<br>${label[x.state]} · seen ${x.seen_seconds_ago}s ago${conduct ? `<br><a href="${conduct}">Conduct record</a>` : ''}`)
                    .addTo(this.layers.drivers);
                bounds.push([x.lat, x.lng]);
            });

            d.sos.forEach((s) => {
                const html = `<b>SOS · ${esc(s.status.toLowerCase())}</b><br>${esc(s.reporter ?? 'Someone')} · ${s.minutes_ago} min ago${links.sos ? `<br><a href="${links.sos}">Open SOS command center</a>` : ''}`;
                sosMarker(s).bindPopup(html).addTo(this.layers.sos);
                bounds.push([s.lat, s.lng]);
            });

            if (!this.fitted && bounds.length > 1) {
                this.map.fitBounds(bounds, { padding: [32, 32], maxZoom: 16 });
                this.fitted = true;
            }
        },
        focus(lat, lng) {
            this.map.flyTo([lat, lng], 17);
        },
    }));

    /** Busiest pickup spots: a circle per spot, sized by how many bookings started there. */
    Alpine.data('spotsMap', ({ spots = [] } = {}) => ({
        init() {
            const map = baseMap(this.$refs.map, spots[0] ? [spots[0].lat, spots[0].lng] : DEFAULT_CENTER, 14);
            const max = Math.max(1, ...spots.map((s) => s.total));
            spots.forEach((s, i) =>
                L.circleMarker([s.lat, s.lng], { radius: 6 + 16 * (s.total / max), color: BRAND.navy, weight: 1, fillColor: BRAND.amber, fillOpacity: 0.7 })
                    .bindTooltip(`#${i + 1} · ${Number(s.total)} bookings<br>${esc(s.label)}`)
                    .addTo(map),
            );
            if (spots.length > 1) map.fitBounds(spots.map((s) => [s.lat, s.lng]), { padding: [24, 24], maxZoom: 16 });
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

    /**
     * Phase 21, Book a ride: the dispatcher books for a walk-in (pickup = the chosen terminal) or a
     * caller (pickup pinned on the map). Clicks place the pin chosen by `pinning`; a landmark from
     * the list sets the drop-off. Shows a fare preview, and polls today's bookings every 10 s.
     */
    Alpine.data('assistedBooking', ({ terminals = [], landmarks = [], quoteUrl, feedUrl, feed = [], old = {} }) => ({
        channel: old.channel ?? 'WALK_IN',
        terminalId: old.terminal_id ?? terminals[0]?.id ?? '',
        pickup: old.pickup_latitude ? { lat: +old.pickup_latitude, lng: +old.pickup_longitude } : null,
        dropoff: old.dropoff_latitude ? { lat: +old.dropoff_latitude, lng: +old.dropoff_longitude } : null,
        dropoffAddress: old.dropoff_address ?? '',
        landmarkId: '',
        pinning: 'dropoff',
        fare: null,
        feed,
        map: null,
        markers: {},
        init() {
            const first = terminals[0];
            this.map = baseMap(this.$refs.map, first ? [first.lat, first.lng] : DEFAULT_CENTER, 15);
            terminals.forEach((t) => terminalLayer({ ...t, radius: 40 }).addTo(this.map));
            this.map.on('click', (e) => {
                const at = { lat: +e.latlng.lat.toFixed(7), lng: +e.latlng.lng.toFixed(7) };
                if (this.channel === 'HOTLINE' && this.pinning === 'pickup') {
                    this.pickup = at;
                    this.pinning = 'dropoff';
                } else {
                    this.dropoff = at;
                    this.landmarkId = '';
                }
            });
            ['channel', 'terminalId', 'pickup', 'dropoff'].forEach((k) => this.$watch(k, () => this.redraw()));
            this.$watch('channel', (c) => (this.pinning = c === 'HOTLINE' && !this.pickup ? 'pickup' : 'dropoff'));
            this.$watch('landmarkId', (id) => {
                const l = landmarks.find((x) => x.id === id);
                if (!l) return;
                this.dropoff = { lat: l.lat, lng: l.lng };
                this.dropoffAddress = l.name;
                this.map.panTo([l.lat, l.lng]);
            });
            this.redraw();
            setInterval(() => this.refresh(), 10000);
        },
        start() {
            if (this.channel === 'HOTLINE') return this.pickup;
            const t = terminals.find((x) => x.id === this.terminalId);
            return t ? { lat: t.lat, lng: t.lng } : null;
        },
        pin(key, at, color) {
            if (!at) {
                if (this.markers[key]) this.markers[key].remove();
                delete this.markers[key];
                return;
            }
            if (!this.markers[key]) {
                this.markers[key] = L.circleMarker([at.lat, at.lng], { radius: 9, color: '#FFFFFF', weight: 3, fillColor: color, fillOpacity: 1 })
                    .bindTooltip(key === 'pickup' ? 'Pickup' : 'Drop-off')
                    .addTo(this.map);
            }
            this.markers[key].setLatLng([at.lat, at.lng]);
        },
        redraw() {
            this.pin('pickup', this.channel === 'HOTLINE' ? this.pickup : null, BRAND.sky);
            this.pin('dropoff', this.dropoff, BRAND.emerald);
            this.quote();
        },
        async quote() {
            const from = this.start();
            if (!from || !this.dropoff) return (this.fare = null);
            try {
                const res = await fetch(quoteUrl, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '' },
                    body: JSON.stringify({ pickup_latitude: from.lat, pickup_longitude: from.lng, dropoff_latitude: this.dropoff.lat, dropoff_longitude: this.dropoff.lng }),
                });
                this.fare = res.ok ? (await res.json()).fare : null;
            } catch {
                this.fare = null;
            }
        },
        async refresh() {
            try {
                const res = await fetch(feedUrl, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                if (res.ok) this.feed = await res.json();
            } catch {
                /* keep the last list */
            }
        },
    }));

    /** Boundary / restriction editor: click to add vertices, undo and clear. Emits [[lat,lng],...]. `others` are drawn grey for context. */
    Alpine.data('polygonPicker', ({ points = [], others = [] } = {}) => ({
        points,
        map: null,
        shape: null,
        get json() {
            return JSON.stringify(this.points);
        },
        init() {
            this.map = baseMap(this.$refs.map, points[0] ?? others[0]?.points?.[0] ?? DEFAULT_CENTER, 15);
            others.forEach((o) =>
                L.polygon(o.points, { color: '#94A3B8', weight: 1, fillOpacity: 0.15, interactive: false }).bindTooltip(esc(o.name)).addTo(this.map),
            );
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

    /** Phase 25: read-only town map of road restrictions (red when in force) over the TODA service areas. */
    Alpine.data('areasMap', ({ restrictions = [], boundaries = [] } = {}) => ({
        init() {
            const map = baseMap(this.$refs.map, DEFAULT_CENTER, 14);
            const bounds = [];
            boundaries.forEach((b) => {
                if (b.points.length < 3) return;
                L.polygon(b.points, { color: BRAND.sky, weight: 2, fillOpacity: 0.04 }).bindTooltip(esc(b.name)).addTo(map);
                bounds.push(...b.points);
            });
            restrictions.forEach((r) => {
                if (r.points.length < 3) return;
                const color = r.in_force ? BRAND.crimson : '#94A3B8';
                L.polygon(r.points, { color, weight: 2, fillColor: color, fillOpacity: 0.35 })
                    .bindTooltip(`${esc(r.name)}${r.reason ? ' · ' + esc(r.reason) : ''}${r.in_force ? '' : ' (not in force)'}`)
                    .addTo(map);
                bounds.push(...r.points);
            });
            if (bounds.length) map.fitBounds(bounds, { padding: [24, 24] });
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
