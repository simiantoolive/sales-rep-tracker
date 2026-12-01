<x-layout :title="$salesRep->name.' · '.$day->toDateString()">
    @push('head')
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
        <style>
            .toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
            .toolbar h1 { margin: 0; font-size: 22px; }
            .toolbar form { display: flex; gap: 8px; align-items: center; }
            .toolbar input, .toolbar button { font: inherit; padding: 6px 10px; border: 1px solid var(--line); border-radius: 6px; background: #fff; }
            .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 16px; }
            .stat { padding: 12px 16px; }
            .stat strong { display: block; font-size: 20px; }
            .layout { display: grid; grid-template-columns: 360px 1fr; gap: 16px; min-height: 620px; }
            #map { height: 100%; min-height: 620px; border-radius: 10px; }
            .timeline { max-height: 620px; overflow-y: auto; padding: 8px 0; }
            .timeline ol { list-style: none; margin: 0; padding: 0; }
            .timeline li { padding: 10px 16px; border-left: 4px solid transparent; cursor: pointer; }
            .timeline li:hover { background: #f3f6fa; }
            .timeline li.stop { border-left-color: var(--stop); }
            .timeline li.move { border-left-color: var(--accent); }
            .timeline .time { font-variant-numeric: tabular-nums; font-weight: 600; }
            .empty { padding: 24px; }
            @media (max-width: 900px) { .layout { grid-template-columns: 1fr; } }
        </style>
    @endpush

    <div class="toolbar">
        <div>
            <h1>{{ $salesRep->name }} <span class="muted">· {{ $salesRep->employee_code }}</span></h1>
            <span class="pill">{{ $analysis->source === 'summary' ? 'Processed summary' : 'Live from raw pings' }}</span>
        </div>
        <form method="GET" action="{{ route('sales-reps.day', $salesRep) }}">
            <a href="{{ route('sales-reps.day', ['salesRep' => $salesRep, 'date' => $previousDate]) }}">&larr; Prev</a>
            <input type="date" name="date" value="{{ $day->toDateString() }}">
            <button type="submit">Go</button>
            <a href="{{ route('sales-reps.day', ['salesRep' => $salesRep, 'date' => $nextDate]) }}">Next &rarr;</a>
        </form>
    </div>

    <div class="stats">
        <div class="card stat"><span class="muted">First – last ping</span><strong>{{ $firstPing ? $firstPing.' – '.$lastPing : '—' }}</strong></div>
        <div class="card stat"><span class="muted">Est. distance moved</span><strong>{{ number_format($analysis->distanceMeters / 1000, 2) }} km</strong></div>
        <div class="card stat"><span class="muted">Stops (≥ {{ config('tracking.stop_min_duration_minutes') }} min)</span><strong>{{ $stopCount }}</strong></div>
        <div class="card stat"><span class="muted">In-shift pings analysed</span><strong>{{ number_format($analysis->pingCount) }}</strong></div>
    </div>

    @if ($timeline === [])
        <div class="card empty muted">No location data recorded for this day.</div>
    @else
        <div class="layout">
            <div class="card timeline">
                <ol>
                    @foreach ($timeline as $index => $segment)
                        <li class="{{ $segment['type'] }}" data-segment="{{ $index }}">
                            <div class="time">{{ $segment['from'] }} – {{ $segment['to'] }}</div>
                            @if ($segment['type'] === $stopType)
                                <div>Stopped for {{ $segment['duration'] }}</div>
                                <div class="muted">{{ number_format($segment['lat'], 5) }}, {{ number_format($segment['lng'], 5) }}</div>
                            @else
                                <div>Moving · {{ number_format($segment['distance_meters']) }} m</div>
                                <div class="muted">{{ $segment['duration'] }}</div>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </div>
            <div class="card"><div id="map"></div></div>
        </div>
    @endif

    @push('scripts')
        @if ($timeline !== [])
            <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
            <script>
                const track = @js($analysis->track);
                const segments = @js($timeline);

                const map = L.map('map');
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; OpenStreetMap contributors',
                }).addTo(map);

                const trackLine = L.polyline(track.map(point => [point.lat, point.lng]), { color: '#2563eb', weight: 4, opacity: 0.8 }).addTo(map);
                map.fitBounds(trackLine.getBounds(), { padding: [24, 24] });

                if (track.length > 0) {
                    L.circleMarker([track[0].lat, track[0].lng], { radius: 7, color: '#16a34a', fillOpacity: 1 }).addTo(map).bindTooltip('Start');
                    const last = track[track.length - 1];
                    L.circleMarker([last.lat, last.lng], { radius: 7, color: '#111827', fillOpacity: 1 }).addTo(map).bindTooltip('End');
                }

                const layers = segments.map(segment => {
                    if (segment.type === 'stop') {
                        return L.circle([segment.lat, segment.lng], { radius: {{ config('tracking.stop_radius_meters') }}, color: '#dc2626', fillOpacity: 0.25 })
                            .addTo(map)
                            .bindPopup(`<strong>Stop</strong><br>${segment.from} – ${segment.to}<br>${segment.duration}`);
                    }

                    return L.polyline(segment.path.map(point => [point.lat, point.lng]), { color: '#2563eb', weight: 1, opacity: 0 }).addTo(map);
                });

                let highlighted = null;
                document.querySelectorAll('[data-segment]').forEach(item => {
                    item.addEventListener('click', () => {
                        const segment = segments[item.dataset.segment];
                        const layer = layers[item.dataset.segment];

                        if (highlighted) {
                            highlighted.setStyle({ opacity: 0, weight: 1 });
                            highlighted = null;
                        }

                        if (segment.type === 'stop') {
                            map.setView([segment.lat, segment.lng], 18);
                            layer.openPopup();
                        } else if (segment.path.length > 1) {
                            map.closePopup();
                            layer.setStyle({ color: '#f59e0b', opacity: 1, weight: 6 });
                            highlighted = layer;
                            map.fitBounds(layer.getBounds(), { padding: [40, 40] });
                        }
                    });
                });
            </script>
        @endif
    @endpush
</x-layout>
