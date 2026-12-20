{{-- WAFFRLI operations map. 2026-11-01: drivers at their last STORED position; 2026-11-03: live over Reverb;
     2026-12-16: car markers (state colours, rotation from real successive positions), filters, selected-driver panel,
     follow mode, status-based delivery routes (server side via RoutePlanner, cached; straight-line fallback flagged).
     Leaflet is served from public/vendor/leaflet; tiles and attribution come from config/waffrli.php.
     Stored names never become HTML: markers, tooltips and the panel use textContent / x-text only. --}}
@php
    $cityCenters = \App\Models\City::query()->whereIn('id', array_keys($cities))->get()
        ->mapWithKeys(fn ($c) => [$c->id => [(float) $c->center_lat, (float) $c->center_lng]])->all();
    $stateColours = [
        'available' => '#16a34a',
        'to_store' => '#2563eb',
        'to_customer' => '#9333ea',
        'returning' => '#d97706',
        'offline' => '#6b7280',
        'stale' => '#a3a3a3',
    ];
@endphp
<x-filament-panels::page>
    <script>
        window.waffrliOpsMap = window.waffrliOpsMap || function (config) {
            const CAR = (colour) => '<svg viewBox="0 0 40 40" width="34" height="34" aria-hidden="true">'
                + '<rect x="11" y="4" width="18" height="32" rx="7" fill="' + colour + '" stroke="#fff" stroke-width="2"/>'
                + '<rect x="14" y="10" width="12" height="7" rx="2" fill="#fff" fill-opacity=".85"/>'
                + '<rect x="14" y="24" width="12" height="6" rx="2" fill="#fff" fill-opacity=".6"/>'
                + '<circle cx="15" cy="5.5" r="1.6" fill="#fde68a"/><circle cx="25" cy="5.5" r="1.6" fill="#fde68a"/></svg>';
            // Fixed colours only (from the config), never stored text.
            const safeColour = (c) => /^#[0-9a-fA-F]{6}$/.test(c) ? c : '#6b7280';

            return {
                map: null, layer: null, routeLayer: null, cars: {}, data: config.markers,
                labels: config.labels, selectedId: null, orderId: null, follow: false,
                route: null, routeLoaded: false, lastRouteAt: 0, pending: null, subscribed: false,

                get selected() { return this.selectedId === null ? null : (this.data.find(d => d.id === this.selectedId) ?? null); },
                get currentOrder() { return this.selected ? (this.selected.orders.find(o => o.id === this.orderId) ?? this.selected.orders[0] ?? null) : null; },
                get primaryLeg() { return this.route ? (this.route.legs.find(l => l.kind !== 'preview') ?? null) : null; },

                stateOf(d) { return d.stale ? 'stale' : d.state; },
                colourOf(d) { return safeColour(config.colours[this.stateOf(d)]); },
                stateLabel(d) { return (this.labels.state ?? {})[this.stateOf(d)] ?? ''; },
                formatKm(m) { return (this.labels.km ?? ':count').replace(':count', (m / 1000).toLocaleString(config.locale, { maximumFractionDigits: 1 })); },
                formatMinutes(s) { return (this.labels.minutes ?? ':count').replace(':count', Math.max(1, Math.round(s / 60)).toLocaleString(config.locale)); },

                init() {
                    if (config.realtime) { this.listen(); }
                    const boot = () => {
                        this.map = L.map(this.$refs.map, { scrollWheelZoom: true }).setView([33.5138, 36.2765], 11);
                        L.tileLayer(config.tileUrl, { maxZoom: 19, attribution: config.tileAttribution }).addTo(this.map);
                        this.routeLayer = L.featureGroup().addTo(this.map);
                        this.layer = L.featureGroup().addTo(this.map);
                        // Manual pan/zoom stops following, so the admin keeps control.
                        this.map.on('dragstart', () => { this.follow = false; });
                        // 2026-12-20: the office (default departure and return point).
                        if (config.office) {
                            const el = document.createElement('div'); el.className = 'wf-pin'; el.textContent = '🏢';
                            const tip = document.createElement('span'); tip.textContent = (this.labels.office ?? '') + (config.office.name ? ' — ' + config.office.name : '');
                            L.marker([config.office.lat, config.office.lng], { icon: L.divIcon({ html: el, className: '', iconSize: [26, 26], iconAnchor: [13, 24] }), zIndexOffset: -100 })
                                .bindTooltip(tip, { direction: 'top', offset: [0, -20] }).addTo(this.map);
                        }
                        this.update(this.data, true);
                        window.waffrliDriverMap = this;
                    };
                    if (window.L) { boot(); return; }
                    if (! document.querySelector('link[data-leaflet]')) {
                        const css = document.createElement('link');
                        css.rel = 'stylesheet'; css.href = this.$root.dataset.leafletCss; css.dataset.leaflet = '1';
                        document.head.appendChild(css);
                    }
                    const js = document.createElement('script');
                    js.src = this.$root.dataset.leafletJs; js.onload = boot;
                    document.head.appendChild(js);
                },

                // Live: a GPS report moves that driver's car at once (smoothly) and
                // schedules ONE debounced server re-read (states, permissions, finished
                // deliveries). Status changes re-read the list and the route. Polling
                // (wire:poll) stays the fallback when the socket is unavailable.
                listen() {
                    const subscribe = () => {
                        if (! window.Echo || this.subscribed) { return; }
                        this.subscribed = true;
                        window.Echo.private('admin.drivers-map').listen('.driver.location', (e) => { this.live(e); this.queue(); });
                        window.Echo.private('admin.orders').listen('.order.status_changed', () => { this.queue(true); });
                    };
                    window.Echo ? subscribe() : window.addEventListener('EchoLoaded', subscribe, { once: true });
                },
                queue(statusChanged = false) {
                    if (statusChanged) { this.statusChanged = true; }
                    if (this.pending) { return; }
                    this.pending = setTimeout(() => { this.pending = null; this.$wire.refreshMap(); }, 2500);
                },
                live(e) {
                    const d = this.data.find(x => x.id === e.driver_id);
                    if (! d || typeof e.lat !== 'number' || typeof e.lng !== 'number') { return; }
                    d.lat = e.lat; d.lng = e.lng; d.stale = false; d.updated_at = e.at;
                    this.place(d);
                    if (d.id === this.selectedId) { this.afterMove(d); }
                },

                bearing(a, b) {
                    const r = Math.PI / 180, y = Math.sin((b[1] - a[1]) * r) * Math.cos(b[0] * r);
                    const x = Math.cos(a[0] * r) * Math.sin(b[0] * r) - Math.sin(a[0] * r) * Math.cos(b[0] * r) * Math.cos((b[1] - a[1]) * r);
                    return (Math.atan2(y, x) / r + 360) % 360;
                },
                meters(a, b) {
                    const r = Math.PI / 180, dLat = (b[0] - a[0]) * r, dLng = (b[1] - a[1]) * r;
                    const h = Math.sin(dLat / 2) ** 2 + Math.cos(a[0] * r) * Math.cos(b[0] * r) * Math.sin(dLng / 2) ** 2;
                    return 6371000 * 2 * Math.asin(Math.min(1, Math.sqrt(h)));
                },
                icon(d, heading) {
                    const wrap = document.createElement('div');
                    wrap.className = 'wf-car' + (d.stale ? ' is-stale' : '') + (d.id === this.selectedId ? ' is-selected' : '');
                    wrap.innerHTML = CAR(this.colourOf(d)); // fixed SVG + validated colour only
                    if (heading !== null && heading !== undefined) { wrap.style.transform = 'rotate(' + heading + 'deg)'; }
                    return L.divIcon({ html: wrap, className: '', iconSize: [34, 34], iconAnchor: [17, 17] });
                },
                // Create or move one car. Heading is derived only from two REAL successive
                // positions at least 10 m apart; otherwise the car keeps its last heading.
                place(d) {
                    if (d.lat === null || d.lng === null) { return; }
                    const to = [d.lat, d.lng];
                    let car = this.cars[d.id];
                    if (! car) {
                        const marker = L.marker(to, { icon: this.icon(d, null), keyboard: true, title: '' });
                        const tip = document.createElement('span');
                        tip.textContent = d.name;
                        marker.bindTooltip(tip, { direction: 'top', offset: [0, -16], className: 'wf-tip' });
                        marker.on('click', () => this.select(d.id));
                        marker.addTo(this.layer);
                        car = this.cars[d.id] = { marker, pos: to, heading: null, key: '' };
                    } else {
                        if (this.meters(car.pos, to) >= 10) { car.heading = this.bearing(car.pos, to); }
                        this.glide(car, to);
                    }
                    const key = this.stateOf(d) + '|' + (d.id === this.selectedId) + '|' + car.heading;
                    if (key !== car.key) { car.marker.setIcon(this.icon(d, car.heading)); car.key = key; }
                },
                glide(car, to) {
                    const from = car.marker.getLatLng(), start = performance.now(), ms = 900;
                    if (car.anim) { cancelAnimationFrame(car.anim); }
                    const step = (t) => {
                        const k = Math.min(1, (t - start) / ms);
                        car.marker.setLatLng([from.lat + (to[0] - from.lat) * k, from.lng + (to[1] - from.lng) * k]);
                        if (k < 1) { car.anim = requestAnimationFrame(step); } else { car.anim = null; }
                    };
                    car.anim = requestAnimationFrame(step);
                    car.pos = to;
                },

                update(markers, fit) {
                    if (! this.map) { this.data = markers; return; }
                    this.data = markers;
                    const keep = new Set();
                    markers.forEach(d => { if (d.lat !== null && d.lng !== null) { keep.add(d.id); this.place(d); } });
                    Object.keys(this.cars).forEach(id => {
                        if (! keep.has(Number(id))) { const c = this.cars[id]; if (c.anim) { cancelAnimationFrame(c.anim); } this.layer.removeLayer(c.marker); delete this.cars[id]; }
                    });
                    this.$refs.count.textContent = keep.size;

                    // A driver chosen in the filter is selected automatically.
                    const filtered = this.$wire.driverId ? Number(this.$wire.driverId) : null;
                    if (filtered && this.selectedId !== filtered && markers.some(d => d.id === filtered)) { this.select(filtered, fit); fit = false; }
                    if (this.selectedId !== null && ! this.selected) { this.clearSelection(false); }
                    if (this.selected) {
                        const ids = this.selected.orders.map(o => o.id);
                        if (! ids.includes(this.orderId)) { this.orderId = ids[0] ?? null; this.statusChanged = true; }
                        if (this.statusChanged || (this.route && this.route.status !== (this.currentOrder?.status ?? null))) { this.loadRoute(false); }
                    }
                    this.statusChanged = false;

                    if (fit) {
                        if (keep.size) {
                            this.map.fitBounds(this.layer.getBounds(), { maxZoom: 15, padding: [40, 40] });
                        } else {
                            const city = this.$wire.cityId && config.centers[this.$wire.cityId];
                            this.map.setView(city ?? [33.5138, 36.2765], 11);
                        }
                    }
                },

                select(id, focus = true) {
                    const previous = this.selectedId;
                    this.selectedId = id;
                    [previous, id].forEach(x => { const d = this.data.find(m => m.id === x); if (d && this.cars[x]) { this.cars[x].key = ''; this.place(d); } });
                    this.orderId = this.selected?.orders[0]?.id ?? null;
                    this.loadRoute(true);
                    if (focus) { this.recenter(); }
                },
                clearSelection(resetFilter = true) {
                    const previous = this.selectedId;
                    this.selectedId = null; this.orderId = null; this.route = null; this.routeLoaded = false; this.follow = false;
                    this.routeLayer?.clearLayers();
                    const d = this.data.find(m => m.id === previous);
                    if (d && this.cars[previous]) { this.cars[previous].key = ''; this.place(d); }
                    if (resetFilter && this.$wire.driverId) { this.$wire.set('driverId', null); }
                },
                recenter() {
                    const d = this.selected;
                    if (! d || ! this.map) { return; }
                    const pts = [];
                    if (d.lat !== null) { pts.push([d.lat, d.lng]); }
                    (this.route?.legs ?? []).forEach(l => l.points.forEach(p => pts.push(p)));
                    if (pts.length > 1) { this.map.fitBounds(pts, { maxZoom: 16, padding: [50, 50] }); }
                    else if (pts.length === 1) { this.map.setView(pts[0], Math.max(this.map.getZoom(), 14)); }
                },
                afterMove(d) {
                    if (this.follow && d.lat !== null) { this.map.panTo([d.lat, d.lng], { animate: true }); }
                    // Re-plan only when the driver left the drawn route (and at most every 20 s).
                    const leg = this.primaryLeg;
                    if (leg && ! leg.approximate && Date.now() - this.lastRouteAt > 20000 && this.offRoute([d.lat, d.lng], leg.points) > config.deviationMeters) {
                        this.loadRoute(false);
                    } else if (leg && leg.approximate && Date.now() - this.lastRouteAt > 60000) {
                        this.loadRoute(false);
                    }
                },
                offRoute(p, pts) {
                    let best = Infinity;
                    for (let i = 0; i < pts.length; i++) { best = Math.min(best, this.meters(p, pts[i])); if (best < 15) { break; } }
                    return best;
                },

                async loadRoute(focus) {
                    const order = this.currentOrder;
                    this.routeLayer?.clearLayers();
                    this.route = null; this.routeLoaded = false;
                    // 2026-12-20: returning to the office (no order): route to the office.
                    if (! order && this.selected && this.selected.state === 'returning') {
                        const driverId = this.selected.id;
                        this.lastRouteAt = Date.now();
                        let result;
                        try { result = await this.$wire.officeRoute(driverId); } catch (e) { result = null; }
                        if (! result || this.selectedId !== driverId) { return; }
                        this.route = result; this.routeLoaded = true;
                        this.drawRoute({ status: 'returning', pickup: null, delivery: null });
                        if (focus) { this.recenter(); }
                        return;
                    }
                    if (! order) { return; }
                    this.orderId = order.id;
                    this.lastRouteAt = Date.now();
                    const requested = order.id;
                    let result;
                    try { result = await this.$wire.route(order.id); } catch (e) { result = null; }
                    if (! result || this.orderId !== requested) { return; }
                    this.route = result; this.routeLoaded = true;
                    this.drawRoute(order);
                    if (focus) { this.recenter(); }
                },
                drawRoute(order) {
                    this.routeLayer.clearLayers();
                    const styles = {
                        to_store: { color: '#2563eb', weight: 5, opacity: .9 },
                        to_customer: { color: '#16a34a', weight: 5, opacity: .9 },
                        to_office: { color: '#d97706', weight: 5, opacity: .9 },
                        preview: { color: '#64748b', weight: 3, opacity: .7, dashArray: '6 8' },
                    };
                    (this.route.legs ?? []).forEach(leg => {
                        const style = Object.assign({}, styles[leg.kind] ?? styles.preview);
                        if (leg.approximate && leg.kind !== 'preview') { style.dashArray = '2 8'; style.weight = 4; }
                        L.polyline(leg.points, style).addTo(this.routeLayer);
                    });
                    const pin = (text, at, title) => {
                        const el = document.createElement('div'); el.className = 'wf-pin'; el.textContent = text;
                        const m = L.marker([at.lat, at.lng], { icon: L.divIcon({ html: el, className: '', iconSize: [26, 26], iconAnchor: [13, 24] }) });
                        const tip = document.createElement('span'); tip.textContent = title; m.bindTooltip(tip, { direction: 'top', offset: [0, -20] });
                        m.addTo(this.routeLayer);
                    };
                    // Pickup is de-emphasised once the order is picked up.
                    if (order.pickup && order.status === 'assigned') { pin('🏪', order.pickup, (order.store ?? '') + (order.branch ? ' — ' + order.branch : '')); }
                    if (order.delivery) { pin('🏠', order.delivery, this.labels.drop_off ?? ''); }
                },
            };
        };
    </script>
    <div wire:poll.{{ $refreshSeconds }}s="refreshMap" style="display:flex;flex-direction:column;gap:1rem">
        <x-filament::section>
            <p style="font-size:.875rem;opacity:.8;margin:0">{{ __('admin.driver_map.notice', ['seconds' => $refreshSeconds]) }}</p>
            <p style="font-size:.75rem;margin:.35rem 0 0" data-testid="driver-map-mode">
                @if ($realtime)
                    <x-filament::badge color="success" style="display:inline-flex">{{ __('admin.driver_map.live') }}</x-filament::badge>
                @else
                    <x-filament::badge color="gray" style="display:inline-flex">{{ __('admin.driver_map.polling', ['seconds' => $refreshSeconds]) }}</x-filament::badge>
                @endif
            </p>

            <div style="margin-top:1rem;display:grid;gap:1rem;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));align-items:end">
                {{-- Searchable driver picker (client-side filter of the active drivers list). --}}
                <div
                    style="display:block;font-size:.875rem;position:relative"
                    x-data="{
                        open: false,
                        query: '',
                        drivers: @js($drivers),
                        get selected() { return this.drivers.find(d => d.id === $wire.driverId) ?? null; },
                        get matches() {
                            const q = this.query.trim().toLowerCase();
                            return (q === '' ? this.drivers : this.drivers.filter(d => (d.name ?? '').toLowerCase().includes(q) || (d.phone ?? '').includes(q))).slice(0, 50);
                        },
                        pick(id) { $wire.set('driverId', id); this.open = false; this.query = ''; },
                    }"
                    x-on:click.outside="open = false"
                    data-testid="driver-map-driver"
                >
                    <span style="font-weight:500;display:block;margin-bottom:.25rem">{{ __('admin.driver_map.filter_driver') }}</span>
                    <x-filament::input.wrapper>
                        <x-filament::input
                            type="search"
                            x-on:focus="open = true"
                            x-on:input="open = true"
                            x-model="query"
                            x-bind:placeholder="selected ? selected.name : {{ \Illuminate\Support\Js::from(__('admin.driver_map.all_drivers')) }}"
                            :aria-label="__('admin.driver_map.search_driver')"
                        />
                    </x-filament::input.wrapper>
                    <div x-show="open" x-cloak class="fi-dropdown-panel" style="position:absolute;inset-inline:0;top:100%;z-index:40;max-height:16rem;overflow:auto;margin-top:.25rem;border-radius:.5rem;box-shadow:0 10px 25px rgba(0,0,0,.15);background:var(--wf-map-panel-bg, #fff)">
                        <button type="button" x-on:click="pick(null)" style="display:block;width:100%;text-align:start;padding:.5rem .75rem;font-weight:600">{{ __('admin.driver_map.all_drivers') }}</button>
                        <template x-for="d in matches" :key="d.id">
                            <button type="button" x-on:click="pick(d.id)" style="display:block;width:100%;text-align:start;padding:.4rem .75rem">
                                <span x-text="d.name"></span>
                                <span x-text="d.phone ?? ''" style="opacity:.6;font-size:.75rem;margin-inline-start:.35rem" dir="ltr"></span>
                            </button>
                        </template>
                    </div>
                </div>
                <label style="display:block;font-size:.875rem">
                    <span style="font-weight:500;display:block;margin-bottom:.25rem">{{ __('admin.driver_map.filter_city') }}</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="cityId" data-testid="driver-map-city">
                            <option value="">{{ __('admin.driver_map.all_cities') }}</option>
                            @foreach ($cities as $id => $name)
                                <option value="{{ $id }}">{{ $name }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <label style="display:block;font-size:.875rem">
                    <span style="font-weight:500;display:block;margin-bottom:.25rem">{{ __('admin.driver_map.filter_availability') }}</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="availability" data-testid="driver-map-availability">
                            <option value="">{{ __('admin.driver_map.all_availability') }}</option>
                            <option value="online">{{ __('admin.driver_map.availability.online') }}</option>
                            <option value="offline">{{ __('admin.driver_map.availability.offline') }}</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <label style="display:block;font-size:.875rem">
                    <span style="font-weight:500;display:block;margin-bottom:.25rem">{{ __('admin.driver_map.filter_status') }}</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="status" data-testid="driver-map-status">
                            <option value="">{{ __('admin.driver_map.all_statuses') }}</option>
                            @foreach ($statuses as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                            <option value="none">{{ __('admin.driver_map.status_none') }}</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <label style="display:inline-flex;align-items:center;gap:.5rem;font-size:.875rem;padding-bottom:.6rem">
                    <x-filament::input.checkbox wire:model.live="activeOnly" data-testid="driver-map-active-only" />
                    <span>{{ __('admin.driver_map.active_only') }}</span>
                </label>
            </div>

            <div style="display:flex;flex-wrap:wrap;gap:.5rem 1.1rem;font-size:.75rem;margin-top:1rem" data-testid="driver-map-legend" aria-label="{{ __('admin.driver_map.legend') }}">
                @foreach ($stateColours as $state => $colour)
                    <span style="display:inline-flex;align-items:center;gap:.35rem">
                        <span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:{{ $colour }};{{ $state === 'stale' ? 'opacity:.55;outline:1px dashed #525252' : '' }}"></span>{{ __('admin.driver_map.state.'.$state) }}
                    </span>
                @endforeach
                <span style="display:inline-flex;align-items:center;gap:.35rem"><span style="display:inline-block;width:18px;border-top:3px solid #2563eb"></span>{{ __('admin.driver_map.route_to_store') }}</span>
                <span style="display:inline-flex;align-items:center;gap:.35rem"><span style="display:inline-block;width:18px;border-top:3px solid #16a34a"></span>{{ __('admin.driver_map.route_to_customer') }}</span>
                <span style="display:inline-flex;align-items:center;gap:.35rem"><span style="display:inline-block;width:18px;border-top:3px dashed #64748b"></span>{{ __('admin.driver_map.route_preview') }}</span>
                <span style="display:inline-flex;align-items:center;gap:.35rem"><span style="display:inline-block;width:18px;border-top:3px solid #d97706"></span>{{ __('admin.driver_map.route_to_office') }}</span>
                <span style="display:inline-flex;align-items:center;gap:.35rem">🏢 {{ __('admin.driver_map.office') }}</span>
                <span style="display:inline-flex;align-items:center;gap:.35rem">🏪 {{ __('admin.driver_map.legend_store') }}</span>
                @if ($canSeeCustomer)
                    <span style="display:inline-flex;align-items:center;gap:.35rem">🏠 {{ __('admin.driver_map.legend_home') }}</span>
                @endif
            </div>
        </x-filament::section>

        <div
            wire:ignore
            data-testid="driver-map"
            data-leaflet-js="{{ asset('vendor/leaflet/leaflet.js') }}"
            data-leaflet-css="{{ asset('vendor/leaflet/leaflet.css') }}"
            x-data="waffrliOpsMap(@js([
                'markers' => $markers,
                'labels' => $labels,
                'centers' => $cityCenters,
                'realtime' => $realtime,
                'colours' => $stateColours,
                'tileUrl' => $tileUrl,
                'tileAttribution' => $tileAttribution,
                'deviationMeters' => $deviationMeters,
                'locale' => app()->getLocale(),
                'office' => $office,
            ]))"
            x-on:driver-map-updated.window="update($event.detail.markers, $event.detail.fit)"
            style="display:grid;gap:1rem;grid-template-columns:minmax(0,1fr)"
            class="wf-ops-map"
        >
            <div style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:center;justify-content:space-between;font-size:.875rem">
                <div>{{ __('admin.driver_map.visible') }}: <span x-ref="count" data-testid="driver-map-count">{{ collect($markers)->whereNotNull('lat')->count() }}</span></div>
                <div style="display:flex;gap:.5rem;align-items:center" x-show="selectedId !== null" x-cloak>
                    <label style="display:inline-flex;gap:.35rem;align-items:center">
                        <input type="checkbox" x-model="follow" data-testid="driver-map-follow" />
                        <span>{{ __('admin.driver_map.follow') }}</span>
                    </label>
                    <x-filament::button size="xs" color="gray" x-on:click="recenter()">{{ __('admin.driver_map.recenter') }}</x-filament::button>
                    <x-filament::button size="xs" color="gray" x-on:click="clearSelection()">{{ __('admin.driver_map.clear_driver') }}</x-filament::button>
                </div>
            </div>

            <div style="position:relative">
                <div x-ref="map" class="wf-map-frame" style="height:min(70vh,600px);min-height:360px;z-index:0;border-radius:.75rem;overflow:hidden"></div>

                {{-- Selected driver panel (x-text only). --}}
                <aside
                    x-show="selected" x-cloak
                    data-testid="driver-map-panel"
                    class="fi-section"
                    style="position:absolute;inset-block-start:.75rem;inset-inline-end:.75rem;z-index:500;width:min(320px,calc(100% - 1.5rem));max-height:calc(100% - 1.5rem);overflow:auto;border-radius:.75rem;padding:.9rem 1rem;font-size:.8125rem;box-shadow:0 10px 30px rgba(0,0,0,.25);background:var(--wf-map-panel-bg, #fff)"
                >
                    <template x-if="selected">
                        <div style="display:flex;flex-direction:column;gap:.45rem">
                            <div style="display:flex;justify-content:space-between;gap:.5rem;align-items:start">
                                <div>
                                    <div style="font-weight:700;font-size:.95rem" x-text="selected.name"></div>
                                    <div style="opacity:.7" dir="ltr" x-text="selected.phone ?? ''"></div>
                                </div>
                                <button type="button" x-on:click="clearSelection()" :aria-label="labels.close" style="opacity:.6">✕</button>
                            </div>
                            <div style="display:flex;flex-wrap:wrap;gap:.35rem">
                                <span class="wf-map-chip" :style="'background:' + colourOf(selected) + ';color:#fff'" x-text="stateLabel(selected)"></span>
                                <span class="wf-map-chip" x-text="selected.availability_label"></span>
                            </div>
                            <div>
                                <span style="opacity:.7" x-text="labels.updated + ': '"></span>
                                <span x-text="selected.updated_human ?? labels.no_position"></span>
                                <template x-if="selected.stale && selected.lat !== null">
                                    <div style="color:#dc2626;font-weight:600" x-text="'⚠ ' + labels.last_known"></div>
                                </template>
                            </div>

                            <template x-if="selected.orders.length === 0 && selected.state !== 'returning'">
                                <div style="opacity:.7" x-text="labels.no_active_order"></div>
                            </template>
                            {{-- 2026-12-20: trip, current destination, return to office. --}}
                            <template x-if="selected.trip">
                                <div style="display:flex;flex-direction:column;gap:.25rem">
                                    <div x-show="selected.current_destination"><span style="opacity:.7" x-text="labels.current_destination + ': '"></span><strong x-text="(labels.destination ?? {})[selected.current_destination?.kind] ?? ''"></strong></div>
                                    <div x-show="selected.trip.return_required" style="color:#b45309;font-weight:600" x-text="labels.return_required"></div>
                                    <template x-if="selected.state === 'returning' && primaryLeg">
                                        <div style="border-radius:.5rem;padding:.4rem .55rem;background:rgba(127,127,127,.1)" data-testid="driver-map-office-eta">
                                            <div style="font-weight:600" x-text="labels.route_to_office"></div>
                                            <div x-show="primaryLeg.approximate" style="color:#b45309" x-text="labels.route_approximate"></div>
                                            <div x-show="primaryLeg.distance_m !== null"><span style="opacity:.7" x-text="labels.remaining_distance + ': '"></span><span x-text="(primaryLeg.approximate ? '≈ ' : '') + formatKm(primaryLeg.distance_m)"></span></div>
                                            <div x-show="primaryLeg.duration_s !== null"><span style="opacity:.7" x-text="labels.eta + ': '"></span><span x-text="formatMinutes(primaryLeg.duration_s)"></span></div>
                                        </div>
                                    </template>
                                    <template x-if="selected.state === 'returning' && routeLoaded && ! primaryLeg">
                                        <div style="opacity:.7" x-text="labels.no_route"></div>
                                    </template>
                                    <a x-show="selected.trip.url" :href="selected.trip.url" class="fi-link" style="font-weight:600" x-text="labels.open_trip"></a>
                                </div>
                            </template>
                            <template x-if="selected.orders.length > 1">
                                <label style="display:block">
                                    <span style="opacity:.7" x-text="labels.select_order"></span>
                                    <select x-model.number="orderId" x-on:change="loadRoute(true)" style="width:100%;margin-top:.2rem;border-radius:.375rem;padding:.25rem .4rem;background:transparent;border:1px solid rgba(127,127,127,.35)" data-testid="driver-map-order-select">
                                        <template x-for="o in selected.orders" :key="o.id">
                                            <option :value="o.id" x-text="o.number + ' · ' + o.status_label" :selected="o.id === orderId"></option>
                                        </template>
                                    </select>
                                </label>
                            </template>
                            <template x-if="currentOrder">
                                <div style="display:flex;flex-direction:column;gap:.3rem;border-top:1px solid rgba(127,127,127,.25);padding-top:.45rem">
                                    <div><span style="opacity:.7" x-text="labels.order + ': '"></span><strong x-text="currentOrder.number"></strong></div>
                                    <div><span style="opacity:.7" x-text="labels.status + ': '"></span><span x-text="currentOrder.status_label"></span></div>
                                    <div><span style="opacity:.7" x-text="labels.store + ': '"></span><span x-text="(currentOrder.store ?? '—') + (currentOrder.branch ? ' — ' + currentOrder.branch : '')"></span></div>
                                    <div><span style="opacity:.7" x-text="labels.pickup + ': '"></span><span dir="ltr" x-text="currentOrder.pickup ? currentOrder.pickup.lat.toFixed(5) + ', ' + currentOrder.pickup.lng.toFixed(5) : '—'"></span></div>
                                    <div><span style="opacity:.7" x-text="labels.drop_off + ': '"></span><span dir="ltr" x-text="currentOrder.delivery ? currentOrder.delivery.lat.toFixed(5) + ', ' + currentOrder.delivery.lng.toFixed(5) : labels.hidden_location"></span></div>
                                    <template x-if="primaryLeg">
                                        <div style="border-radius:.5rem;padding:.4rem .55rem;background:rgba(127,127,127,.1)" data-testid="driver-map-eta">
                                            <div style="font-weight:600" x-text="primaryLeg.kind === 'to_store' ? labels.route_to_store : (primaryLeg.kind === 'to_office' ? labels.route_to_office : labels.route_to_customer)"></div>
                                            <div x-show="primaryLeg.approximate" style="color:#b45309" x-text="labels.route_approximate"></div>
                                            <div x-show="primaryLeg.distance_m !== null"><span style="opacity:.7" x-text="labels.remaining_distance + ': '"></span><span x-text="(primaryLeg.approximate ? '≈ ' : '') + formatKm(primaryLeg.distance_m)"></span></div>
                                            <div x-show="primaryLeg.duration_s !== null"><span style="opacity:.7" x-text="labels.eta + ': '"></span><span x-text="formatMinutes(primaryLeg.duration_s)"></span></div>
                                        </div>
                                    </template>
                                    <template x-if="routeLoaded && ! primaryLeg">
                                        <div style="opacity:.7" x-text="labels.no_route"></div>
                                    </template>
                                    <a x-show="currentOrder.url" :href="currentOrder.url" class="fi-link" style="font-weight:600" x-text="labels.open_order"></a>
                                </div>
                            </template>
                            <a x-show="selected.url" :href="selected.url" class="fi-link" style="font-weight:600" x-text="labels.open_driver"></a>
                        </div>
                    </template>
                </aside>
            </div>
        </div>

        <x-filament::section :heading="__('admin.drivers.active_deliveries')">
            @php($active = collect($markers)->filter(fn ($m) => count($m['orders']) > 0))
            @if ($active->isEmpty())
                <p style="font-size:.875rem;opacity:.7;margin:0">{{ __('admin.driver_map.none') }}</p>
            @else
                <div style="overflow-x:auto">
                <table style="width:100%;font-size:.875rem;border-collapse:collapse" data-testid="driver-map-table">
                    <thead>
                        <tr>
                            <th style="text-align:start;padding:.5rem">{{ __('admin.fields.driver') }}</th>
                            <th style="text-align:start;padding:.5rem">{{ __('admin.fields.city') }}</th>
                            <th style="text-align:start;padding:.5rem">{{ __('admin.driver_map.updated') }}</th>
                            <th style="text-align:start;padding:.5rem">{{ __('admin.resources.order.plural') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($active as $driver)
                            <tr style="border-top:1px solid rgba(127,127,127,.25)">
                                <td style="padding:.5rem;vertical-align:top">{{ $driver['name'] }} — <span dir="ltr">{{ $driver['phone'] }}</span></td>
                                <td style="padding:.5rem;vertical-align:top">{{ $driver['city'] }}</td>
                                <td style="padding:.5rem;vertical-align:top">
                                    {{ $driver['updated_human'] ?? __('admin.driver_map.no_position') }}
                                    @if ($driver['stale'])
                                        <x-filament::badge color="danger" style="display:inline-flex;margin-inline-start:.35rem" :tooltip="__('admin.driver_map.stale_hint', ['minutes' => $staleMinutes])">{{ __('admin.driver_map.stale') }}</x-filament::badge>
                                    @endif
                                </td>
                                <td style="padding:.5rem;vertical-align:top">
                                    @foreach ($driver['orders'] as $order)
                                        <div>{{ $order['number'] }} · {{ $order['status_label'] }} · {{ $order['branch'] }}</div>
                                    @endforeach
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                </div>
            @endif
        </x-filament::section>
    </div>

    <style>
        .wf-ops-map { --wf-map-panel-bg: #ffffff; }
        .dark .wf-ops-map, .dark .fi-dropdown-panel { --wf-map-panel-bg: rgb(24 24 27); }
        .wf-map-chip { display:inline-block; border-radius:9999px; padding:.05rem .55rem; font-size:.7rem; font-weight:600; background:rgba(127,127,127,.15); }
        .wf-car { width:34px; height:34px; display:flex; align-items:center; justify-content:center; transition:transform .6s ease; filter: drop-shadow(0 2px 3px rgba(0,0,0,.35)); }
        .wf-car.is-stale { opacity:.45; filter:grayscale(1); }
        .wf-car.is-selected { filter: drop-shadow(0 0 6px rgba(37,99,235,.9)); }
        .wf-pin { font-size:24px; line-height:1; filter: drop-shadow(0 2px 2px rgba(0,0,0,.4)); }
        .leaflet-tooltip.wf-tip { font-weight:600; }
    </style>

</x-filament-panels::page>
