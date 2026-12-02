<x-layout title="Zone Report" :leaflet="true">
    <div class="page-header">
        <div>
            <h1>Zone Report</h1>
            <div class="muted">Draw a polygon on the map to find representatives who entered the zone and their total time inside (Timezone: {{ $timezone }})</div>
        </div>
        <span class="badge badge-demo">Demo Data Available</span>
    </div>

    <div class="card">
        <div class="form-row">
            <div class="field">
                <label for="zone-date">Business Date</label>
                <input id="zone-date" type="date" value="{{ $selectedDate }}" required>
            </div>
            <button type="button" id="btn-submit-zone" class="btn btn-primary">Check Zone Visits</button>
            <button type="button" id="btn-clear-zone" class="btn btn-secondary">Clear Polygon</button>
            <button type="button" id="btn-demo-zone" class="btn btn-secondary">Load Demo Zone (Dev)</button>
        </div>
        <p class="muted" style="margin: 0.65rem 0 0;">
            Click on the map to place polygon vertices (3 to {{ $maxVertices }} points). Click <strong>Clear Polygon</strong> to start over or replace the zone.
        </p>
    </div>

    <div id="zone-error" class="alert alert-error" role="alert" style="display:none;"></div>

    <div class="grid-2">
        <div class="card">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                <h2 style="margin:0; font-size:1.05rem;">Zone Map</h2>
                <span id="vertex-count" class="muted">0 vertices</span>
            </div>
            <div id="zone-map" class="map-box" aria-label="Interactive zone polygon map"></div>
        </div>

        <div class="card">
            <h2 style="margin:0 0 0.75rem; font-size:1.05rem;">Visitors</h2>
            <div id="zone-status" class="alert alert-empty">
                Draw a polygon (at least 3 vertices) or click <strong>Load Demo Zone (Dev)</strong>, then click <strong>Check Zone Visits</strong>.
            </div>
            <div id="zone-results-wrap" class="table-wrap" style="display:none;">
                <table>
                    <thead>
                        <tr>
                            <th>Representative</th>
                            <th>Visits</th>
                            <th>Total Time Inside</th>
                            <th>Window ({{ $timezone }})</th>
                        </tr>
                    </thead>
                    <tbody id="zone-results-body"></tbody>
                </table>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const apiUrl = @json($apiUrl);
            const maxVertices = @json($maxVertices);
            const demoZone = @json($demoZone);

            const map = L.map('zone-map').setView([12.9755, 77.5955], 14);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; OpenStreetMap contributors',
            }).addTo(map);

            let vertices = [];
            let vertexMarkers = [];
            let polygonLayer = null;

            const errorBox = document.getElementById('zone-error');
            const statusBox = document.getElementById('zone-status');
            const resultsWrap = document.getElementById('zone-results-wrap');
            const resultsBody = document.getElementById('zone-results-body');
            const vertexCount = document.getElementById('vertex-count');

            function showError(message) {
                errorBox.textContent = message;
                errorBox.style.display = 'block';
            }

            function hideError() {
                errorBox.style.display = 'none';
                errorBox.textContent = '';
            }

            function formatDuration(totalSeconds) {
                const hours = Math.floor(totalSeconds / 3600);
                const mins = Math.floor((totalSeconds % 3600) / 60);
                const secs = totalSeconds % 60;
                if (hours > 0) {
                    return hours + 'h ' + mins + 'm ' + String(secs).padStart(2, '0') + 's';
                }
                return mins + 'm ' + String(secs).padStart(2, '0') + 's';
            }

            function redraw() {
                vertexMarkers.forEach(function (m) { map.removeLayer(m); });
                vertexMarkers = [];

                if (polygonLayer) {
                    map.removeLayer(polygonLayer);
                    polygonLayer = null;
                }

                vertices.forEach(function (pt) {
                    const marker = L.circleMarker(pt, {
                        radius: 5,
                        color: '#2563eb',
                        fillColor: '#fff',
                        fillOpacity: 1,
                        weight: 2,
                    }).addTo(map);
                    vertexMarkers.push(marker);
                });

                if (vertices.length >= 3) {
                    polygonLayer = L.polygon(vertices, {
                        color: '#2563eb',
                        fillColor: '#3b82f6',
                        fillOpacity: 0.2,
                        weight: 2,
                    }).addTo(map);
                } else if (vertices.length === 2) {
                    polygonLayer = L.polyline(vertices, { color: '#2563eb', weight: 2, dashArray: '4 4' }).addTo(map);
                }

                vertexCount.textContent = vertices.length + ' ' + (vertices.length === 1 ? 'vertex' : 'vertices');
            }

            map.on('click', function (e) {
                hideError();
                if (vertices.length >= maxVertices) {
                    showError('Maximum of ' + maxVertices + ' vertices reached. Clear the polygon to draw a new one.');
                    return;
                }
                vertices.push([Number(e.latlng.lat.toFixed(6)), Number(e.latlng.lng.toFixed(6))]);
                redraw();
            });

            document.getElementById('btn-clear-zone').addEventListener('click', function () {
                vertices = [];
                hideError();
                redraw();
                resultsWrap.style.display = 'none';
                resultsBody.innerHTML = '';
                statusBox.textContent = 'Polygon cleared. Click on the map to draw a new zone.';
                statusBox.style.display = 'block';
            });

            document.getElementById('btn-demo-zone').addEventListener('click', function () {
                vertices = demoZone.map(function (pt) { return [pt[0], pt[1]]; });
                hideError();
                redraw();
                if (polygonLayer) {
                    map.fitBounds(polygonLayer.getBounds(), { padding: [40, 40] });
                }
            });

            document.getElementById('btn-submit-zone').addEventListener('click', async function () {
                hideError();
                const date = document.getElementById('zone-date').value;

                if (!date) {
                    showError('Please choose a business date.');
                    return;
                }

                if (vertices.length < 3) {
                    showError('Please draw a polygon with at least 3 vertices.');
                    return;
                }

                statusBox.textContent = 'Querying Zone Report API...';
                statusBox.style.display = 'block';
                resultsWrap.style.display = 'none';

                const params = new URLSearchParams({
                    date: date,
                    polygon: JSON.stringify(vertices),
                });

                try {
                    const response = await fetch(apiUrl + '?' + params.toString(), {
                        method: 'GET',
                        credentials: 'same-origin',
                        headers: { 'Accept': 'application/json' },
                    });

                    const payload = await response.json();

                    if (!response.ok) {
                        const firstError = payload.errors
                            ? Object.values(payload.errors).flat()[0]
                            : (payload.message || 'Unable to fetch zone visits.');
                        showError(firstError);
                        statusBox.style.display = 'none';
                        return;
                    }

                    const visitors = (payload.data && payload.data.visitors) ? payload.data.visitors : [];
                    resultsBody.innerHTML = '';

                    if (visitors.length === 0) {
                        statusBox.textContent = 'No representatives entered this zone on ' + date + '.';
                        statusBox.style.display = 'block';
                        return;
                    }

                    visitors.forEach(function (visitor) {
                        const tr = document.createElement('tr');

                        const nameTd = document.createElement('td');
                        const strong = document.createElement('strong');
                        strong.textContent = visitor.name;
                        nameTd.appendChild(strong);
                        if (visitor.email && visitor.email.endsWith('@example.test')) {
                            const badge = document.createElement('span');
                            badge.className = 'badge badge-demo';
                            badge.style.marginLeft = '0.4rem';
                            badge.textContent = 'Demo';
                            nameTd.appendChild(badge);
                        }
                        const emailDiv = document.createElement('div');
                        emailDiv.className = 'muted';
                        emailDiv.textContent = visitor.email;
                        nameTd.appendChild(emailDiv);

                        const visitsTd = document.createElement('td');
                        visitsTd.textContent = String(visitor.visit_count);

                        const timeTd = document.createElement('td');
                        timeTd.textContent = formatDuration(visitor.total_seconds);

                        const windowTd = document.createElement('td');
                        windowTd.className = 'muted';
                        const startTime = visitor.first_entered_at_local.slice(11, 19);
                        const endTime = visitor.last_exited_at_local.slice(11, 19);
                        windowTd.textContent = startTime + ' – ' + endTime;

                        tr.appendChild(nameTd);
                        tr.appendChild(visitsTd);
                        tr.appendChild(timeTd);
                        tr.appendChild(windowTd);
                        resultsBody.appendChild(tr);
                    });

                    statusBox.style.display = 'none';
                    resultsWrap.style.display = 'block';
                } catch (err) {
                    showError('Network error while contacting the Zone Report API.');
                    statusBox.style.display = 'none';
                }
            });
        });
    </script>
</x-layout>
