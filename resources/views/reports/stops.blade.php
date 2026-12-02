<x-layout title="Stop Report" :leaflet="true">
    <div class="page-header">
        <div>
            <h1>Stop Report</h1>
            <div class="muted">Qualifying stops of at least 15 minutes within a 50-metre radius (Timezone: {{ $timezone }})</div>
        </div>
        @if ($isDemoData)
            <span class="badge badge-demo">Demo Data</span>
        @endif
    </div>

    <div class="card">
        <form method="GET" action="{{ route('reports.stops') }}" class="form-row">
            <div class="field">
                <label for="rep">Representative</label>
                <select id="rep" name="rep" required>
                    @forelse ($reps as $rep)
                        <option value="{{ $rep->id }}" @selected((string) $selectedRepId === (string) $rep->id)>
                            {{ $rep->name }} ({{ $rep->email }})
                        </option>
                    @empty
                        <option value="">No representatives found</option>
                    @endforelse
                </select>
            </div>

            <div class="field">
                <label for="date">Business Date</label>
                <input id="date" name="date" type="date" value="{{ $selectedDate }}" required>
            </div>

            <button type="submit" class="btn btn-primary">Load Stop Report</button>
        </form>
    </div>

    @if ($validationError !== null)
        <div class="alert alert-error" role="alert">{{ $validationError }}</div>
    @elseif ($reps->isEmpty())
        <div class="alert alert-empty">No sales representatives exist in the system yet.</div>
    @elseif ($report !== null)
        <div class="grid-2">
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                    <h2 style="margin:0; font-size:1.05rem;">Stops ({{ count($mapStops) }})</h2>
                    <span class="muted">
                        {{ count($mapRoutes) }} shift(s) &middot;
                        {{ collect($mapRoutes)->sum('ping_count') }} pings &middot;
                        {{ number_format(collect($mapRoutes)->sum('distance_meters') / 1000, 2) }} km
                    </span>
                </div>

                @if ($mapStops === [])
                    <div class="alert alert-empty" style="margin-bottom:0;">
                        No qualifying stops (&ge; 15 minutes within 50 m) were recorded for
                        <strong>{{ $selectedRep->name }}</strong> on <strong>{{ $selectedDate }}</strong>.
                    </div>
                @else
                    <p class="muted" style="margin-top:0;">Click a stop row to highlight its marker on the map.</p>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Shift</th>
                                    <th>Arrival ({{ $timezone }})</th>
                                    <th>Departure ({{ $timezone }})</th>
                                    <th>Duration</th>
                                    <th>Coordinates</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($mapStops as $stop)
                                    @php
                                        $mins = intdiv($stop['duration_seconds'], 60);
                                        $secs = $stop['duration_seconds'] % 60;
                                    @endphp
                                    <tr class="clickable" data-stop-index="{{ $loop->index }}">
                                        <td><strong>{{ $stop['number'] }}</strong></td>
                                        <td>#{{ $stop['shift_id'] }}</td>
                                        <td>{{ $stop['arrived_local'] }}</td>
                                        <td>{{ $stop['departed_local'] }}</td>
                                        <td>{{ $mins }}m {{ str_pad((string) $secs, 2, '0', STR_PAD_LEFT) }}s</td>
                                        <td class="muted">{{ number_format($stop['latitude'], 5) }}, {{ number_format($stop['longitude'], 5) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <div class="card">
                <h2 style="margin:0 0 0.75rem; font-size:1.05rem;">Route &amp; Stop Map</h2>
                <div id="stops-map" class="map-box" aria-label="Representative route and stops map"></div>
            </div>
        </div>

        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const routes = @json($mapRoutes);
                const stops = @json($mapStops);

                const map = L.map('stops-map').setView([12.9755, 77.5955], 14);
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; OpenStreetMap contributors',
                }).addTo(map);

                const bounds = [];

                routes.forEach(function (route) {
                    if (route.coordinates && route.coordinates.length > 0) {
                        L.polyline(route.coordinates, { color: '#2563eb', weight: 4, opacity: 0.8 }).addTo(map);
                        route.coordinates.forEach(function (pt) { bounds.push(pt); });
                    }
                });

                const markers = [];

                function makeIcon(num, highlighted) {
                    return L.divIcon({
                        className: '',
                        html: '<div class="stop-marker-icon' + (highlighted ? ' highlighted' : '') + '">' + num + '</div>',
                        iconSize: [26, 26],
                        iconAnchor: [13, 13],
                    });
                }

                function selectStop(index) {
                    document.querySelectorAll('tr[data-stop-index]').forEach(function (row) {
                        row.classList.toggle('selected', Number(row.dataset.stopIndex) === index);
                    });
                    markers.forEach(function (marker, i) {
                        marker.setIcon(makeIcon(stops[i].number, i === index));
                    });
                    if (markers[index]) {
                        markers[index].openPopup();
                        map.panTo(markers[index].getLatLng());
                    }
                }

                stops.forEach(function (stop, index) {
                    const mins = Math.floor(stop.duration_seconds / 60);
                    const secs = String(stop.duration_seconds % 60).padStart(2, '0');
                    const marker = L.marker([stop.latitude, stop.longitude], {
                        icon: makeIcon(stop.number, false),
                    }).addTo(map);

                    marker.bindPopup(
                        '<strong>Stop #' + stop.number + '</strong> (Shift #' + stop.shift_id + ')<br>' +
                        stop.arrived_local + ' &ndash; ' + stop.departed_local + ' (' + mins + 'm ' + secs + 's)'
                    );
                    marker.on('click', function () { selectStop(index); });
                    markers.push(marker);
                    bounds.push([stop.latitude, stop.longitude]);
                });

                document.querySelectorAll('tr[data-stop-index]').forEach(function (row) {
                    row.addEventListener('click', function () {
                        selectStop(Number(row.dataset.stopIndex));
                    });
                });

                if (bounds.length > 0) {
                    map.fitBounds(bounds, { padding: [30, 30] });
                }
            });
        </script>
    @endif
</x-layout>
