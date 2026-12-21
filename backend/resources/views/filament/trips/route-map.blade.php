{{-- WAFFRLI (2026-12-20) — a driver trip's stops on a map (Leaflet, self-hosted).
     Markers: start/office (blue), stores (orange), customers (green), end (gray).
     Dashed lines join consecutive stops: estimates between stops, NOT the GPS path
     (no full GPS route is retained). --}}
@php
    /** @var \App\Models\DriverTrip $record */
    $record = $getRecord();
    $stops = collect($record->stops ?? [])->filter(fn ($s) => isset($s['lat'], $s['lng']) && is_numeric($s['lat']) && is_numeric($s['lng']))
        ->map(fn ($s) => ['type' => $s['type'], 'order_id' => $s['order_id'] ?? null, 'lat' => (float) $s['lat'], 'lng' => (float) $s['lng'], 'at' => $s['at'] ?? null])->values();
    $config = [
        'stops' => $stops,
        'office' => $record->office_lat !== null ? [(float) $record->office_lat, (float) $record->office_lng] : null,
        'tileUrl' => config('waffrli.driver_map.tile_url'),
        'tileAttribution' => config('waffrli.driver_map.tile_attribution'),
        'leafletCss' => asset('vendor/leaflet/leaflet.css'),
        'leafletJs' => asset('vendor/leaflet/leaflet.js'),
        'labels' => [
            'start' => __('admin.trips.start'), 'office' => __('admin.trips.office'),
            'store' => __('admin.fields.store') ?? 'Store', 'customer' => __('admin.resources.customer.singular'), 'end' => __('admin.trips.completed'),
        ],
    ];
@endphp
@if ($stops->isEmpty() && ! $config['office'])
    <p class="text-sm text-gray-500">—</p>
@else
<div
    wire:ignore
    x-data="{
        cfg: {{ \Illuminate\Support\Js::from($config) }},
        init() {
            const boot = () => this.boot();
            if (window.L) { boot(); return; }
            if (! document.querySelector('link[data-leaflet]')) {
                const css = document.createElement('link');
                css.rel = 'stylesheet'; css.href = this.cfg.leafletCss; css.dataset.leaflet = '1';
                document.head.appendChild(css);
            }
            const existing = document.querySelector('script[data-leaflet]');
            if (existing) { existing.addEventListener('load', boot, { once: true }); return; }
            const js = document.createElement('script');
            js.src = this.cfg.leafletJs; js.dataset.leaflet = '1'; js.onload = boot;
            document.head.appendChild(js);
        },
        boot() {
            const map = L.map(this.$refs.map, { scrollWheelZoom: false });
            L.tileLayer(this.cfg.tileUrl, { maxZoom: 19, attribution: this.cfg.tileAttribution }).addTo(map);
            const colors = { start: '#2563eb', office: '#2563eb', store: '#ea580c', customer: '#16a34a', end: '#6b7280' };
            const points = [];
            this.cfg.stops.forEach((s, i) => {
                const p = [s.lat, s.lng];
                points.push(p);
                L.circleMarker(p, { radius: 8, color: colors[s.type] || '#6b7280', fillOpacity: 0.85 })
                    .bindTooltip((i + 1) + '. ' + (this.cfg.labels[s.type] || s.type) + (s.order_id ? ' #' + s.order_id : ''), { permanent: false })
                    .addTo(map);
            });
            if (this.cfg.office) {
                L.marker(this.cfg.office).bindTooltip(this.cfg.labels.office).addTo(map);
                points.push(this.cfg.office);
            }
            if (this.cfg.stops.length > 1) {
                L.polyline(this.cfg.stops.map((s) => [s.lat, s.lng]), { color: '#64748b', weight: 3, dashArray: '6 6' }).addTo(map);
            }
            if (points.length === 1) { map.setView(points[0], 14); } else { map.fitBounds(points, { padding: [24, 24] }); }
            setTimeout(() => map.invalidateSize(), 150);
        },
    }"
>
    <div x-ref="map" class="w-full rounded-lg" style="height: 360px"></div>
</div>
@endif
