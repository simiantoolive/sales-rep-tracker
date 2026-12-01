# Sales Rep Tracker

A Laravel 13 service that ingests, processes and queries daily GPS logs for field sales representatives.

It answers two questions:

1. **Stop Report**: where did a rep stay put (moved less than 50 m) for 15 minutes or longer on a given day?
2. **Zone Report**: which reps entered a given area on a given day, and how long did each spend inside it?

It also includes a **day view** page: a timeline of the rep's stops and movements next to their track on a Leaflet + OpenStreetMap map (no API key needed).

---

## Contents

- [Quick start](#quick-start)
- [API](#api)
- [Architecture](#architecture)
- [Continuous tracking vs. storage optimisation](#continuous-tracking-vs-storage-optimisation)
- [Algorithms](#algorithms)
- [Configuration](#configuration)
- [Testing](#testing)
- [Assumptions](#assumptions)
- [Production notes & next steps](#production-notes--next-steps)

---

## Quick start

### Requirements

- PHP **8.3+** with the extensions `pdo_sqlite` (or `pdo_pgsql`), `mbstring`, `openssl`, `fileinfo`, `curl`, `zip`
- Composer 2
- No Node build step is needed. The UI uses plain Blade, and Leaflet loads from a CDN.

### Setup

```bash
git clone <repo-url> sales-rep-tracker
cd sales-rep-tracker
composer install
cp .env.example .env
php artisan key:generate

# SQLite (zero config)
touch database/database.sqlite          # PowerShell: New-Item database/database.sqlite
php artisan migrate --seed

php artisan serve
```

Open <http://127.0.0.1:8000>. The seeder creates **5 reps with two days of realistic tracks** (yesterday and today until now, one ping every 30 seconds). Yesterday is already processed into summaries; today is served live from raw pings.

### Using PostgreSQL instead

```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=sales_rep_tracker
DB_USERNAME=postgres
DB_PASSWORD=secret
```

The code only uses portable query-builder features, so it runs unchanged on SQLite, PostgreSQL and MySQL.

### Background work

```bash
php artisan queue:work         # rebuilds days that received late (offline) uploads
php artisan schedule:work      # runs nightly processing at 00:30 in the business timezone
php artisan tracking:process-day 2026-11-30   # process a day manually (defaults to yesterday)
```

---

## API

All endpoints are versioned under `/api/v1` and return JSON. Timestamps in responses are ISO-8601 in the business timezone (`TRACKING_TIMEZONE`).

### 1. Stop Report

```
GET /api/v1/sales-reps/{salesRep}/stops?date=YYYY-MM-DD
```

```bash
curl "http://127.0.0.1:8000/api/v1/sales-reps/1/stops?date=2026-11-30"
```

```json
{
  "data": [
    {
      "latitude": 6.90219,
      "longitude": 79.8582,
      "arrived_at": "2026-11-30T09:14:00+05:30",
      "departed_at": "2026-11-30T09:43:00+05:30",
      "duration_seconds": 1740,
      "duration_human": "29m",
      "ping_count": 59
    }
  ],
  "meta": {
    "sales_rep": { "id": 1, "name": "Nimal Perera", "employee_code": "REP-0001" },
    "date": "2026-11-30",
    "timezone": "Asia/Colombo",
    "criteria": { "radius_meters": 50, "min_duration_minutes": 15 },
    "ping_count": 1020,
    "source": "summary"
  }
}
```

`meta.source` is `summary` when the day was served from processed data, or `live` when it was computed from raw pings (today, or a day that received late data and is waiting to be rebuilt).

### 2. Zone Report

```
GET /api/v1/zones/visits?date=YYYY-MM-DD&polygon=lat,lng;lat,lng;lat,lng[;...]
```

The zone is a polygon of 3–200 vertices, written as `lat,lng` pairs separated by `;`. It is closed automatically, and concave shapes are supported.

```bash
curl "http://127.0.0.1:8000/api/v1/zones/visits?date=2026-11-30&polygon=6.9007,79.8567;6.9007,79.8597;6.9037,79.8597;6.9037,79.8567"
```

```json
{
  "data": [
    {
      "sales_rep": { "id": 1, "name": "Nimal Perera", "employee_code": "REP-0001" },
      "first_entered_at": "2026-11-30T09:12:30+05:30",
      "last_seen_inside_at": "2026-11-30T09:45:00+05:30",
      "entries": 1,
      "pings_inside": 66,
      "total_seconds": 1980,
      "total_time_human": "33m"
    }
  ],
  "meta": { "date": "2026-11-30", "timezone": "Asia/Colombo", "polygon": [ { "lat": 6.9007, "lng": 79.8567 } ] }
}
```

Results are sorted by time inside, longest first.

### 3. Ingestion (devices → server)

```
POST /api/v1/sales-reps/{salesRep}/locations
```

```json
{
  "pings": [
    { "latitude": 6.9271, "longitude": 79.8612, "recorded_at": "2026-12-01T09:00:00+05:30", "accuracy_meters": 6.5, "speed_mps": 1.2 }
  ]
}
```

Response `201`: `{ "data": { "received": 1, "stored": 1, "duplicates": 0 } }`

- Accepts batches of up to 1000 pings, so devices can buffer while offline and flush later.
- **Idempotent**: a unique key on `(sales_rep_id, recorded_at)` plus an insert-or-ignore write means a retried batch never creates duplicates.

### 4. Web pages

| URL | Description |
|---|---|
| `/` | Rep list with links to each rep's last tracked day |
| `/sales-reps/{id}/day?date=YYYY-MM-DD` | Day view: stats, timeline (stops and movements), Leaflet map with the track and stop radii. Clicking a timeline entry focuses it on the map. |

---

## Architecture

```mermaid
flowchart LR
    D["Rep device"] -->|"POST batch (idempotent)"| I["LocationIngestor"]
    I --> P[("location_pings<br/>raw, append-only")]
    I -->|"late data for a past day"| Q["ProcessRepDay job"]
    S["Scheduler 00:30<br/>tracking:process-day"] --> R
    Q --> R["RepDayProcessor"]
    R -->|"TrackLoader → DayAnalyzer"| SUM[("rep_day_summaries<br/>+ rep_day_segments<br/>encoded polylines")]
    API1["GET stops"] --> DRS["DayReportService"]
    WEB["Day view"] --> DRS
    DRS -->|"fresh summary"| SUM
    DRS -->|"today / stale"| P
    API2["GET zones/visits"] --> Z["ZoneVisitCalculator"]
    Z -->|"bbox prefilter + exact polygon"| P
```

| Layer | Classes |
|---|---|
| HTTP | `Api\V1\{LocationIngest,StopReport,ZoneVisit}Controller`, Form Requests, API Resources, `SalesRep(Day)Controller` + Blade |
| Domain services (`app/Services/Tracking`) | `LocationIngestor`, `TrackLoader`, `StopDetector`, `DayAnalyzer` → `DayAnalysis`, `RepDayProcessor`, `DayReportService`, `ZoneVisitCalculator` |
| Geo utilities (`app/Support/Geo`) | `GeoMath` (haversine, point-in-polygon, bbox), `TrackSimplifier` (Douglas–Peucker), `Polyline` (Google encoded polyline) |
| Time | `App\Support\TrackingDay`: converts between business days and UTC storage |
| Background | `ProcessRepDay` (unique queued job), `tracking:process-day` command (scheduled nightly) |

### Data model

| Table | Purpose | Notes |
|---|---|---|
| `sales_reps` | The field team | `employee_code`, `device_id` unique |
| `location_pings` | **Raw source of truth** | `decimal(9,6)` coords (~0.1 m), UTC `recorded_at`, `accuracy_meters`, `speed_mps`. Unique `(sales_rep_id, recorded_at)` (dedupe and the per-rep day lookup index), index `(recorded_at, latitude, longitude)` for the zone bounding-box prefilter |
| `rep_day_summaries` | One row per rep per day | ping count, distance, first/last ping, **whole-day track as an encoded polyline**, `is_stale` flag |
| `rep_day_segments` | Ordered timeline of `stop` / `move` segments | stops keep centroid and duration; moves keep distance and an encoded, simplified path |

---

## Continuous tracking vs. storage optimisation

Management needs a complete record with **zero data loss**, but a rep pinging every 30 seconds produces ~1,000 rows per shift. That is ~250k rows per rep per year, and it grows linearly with the team. The design separates the two concerns:

### 1. Never lose data (write path)
- **Append-only raw log.** Every accepted ping is stored as-is, including low-accuracy fixes. Filtering happens at analysis time and never at write time, so the analysis can be improved later and re-run over the full history.
- **Idempotent batch ingest.** Devices buffer offline and retry freely. The unique key turns duplicates into no-ops instead of errors or double counts.
- **Late data is reconciled automatically.** When pings arrive for a day that was already processed, that summary is marked `is_stale`, readers fall back to raw data straight away, and a unique `ProcessRepDay` job rebuilds the day in the background.

### 2. Make reads cheap (read path)
- **Process once, read many times.** A nightly job compresses each rep-day into one summary row plus ~15–20 segment rows, so reports never re-scan ~1,000 points.
- **Track compression.** Paths are simplified with Douglas–Peucker (5 m tolerance) and stored as Google encoded polylines at 6-decimal precision.

  Measured on the seeded data, one rep-day of **1,020 raw pings (~60–80 KB with indexes)** becomes **one ~2.4 KB polyline plus ~1–1.5 KB of segment paths**, about **95% smaller**, and displays identically on the map.
- **Lean reads of raw data.** When raw data is needed (today, stale days, zone queries), `TrackLoader` reads three columns through the base query builder with no Eloquent hydration. It uses the `(sales_rep_id, recorded_at)` index.
- **Indexed spatial prefilter.** Zone queries first narrow down reps with an indexed date and bounding-box query, then run the exact polygon test only on those reps' tracks.

### 3. Scaling the raw log (next steps)
Raw pings remain the source of truth, so the expected production path is:
- **Partition `location_pings` by month** (PostgreSQL declarative partitioning) so old data can be detached or archived cheaply.
- Move partitions older than *N* months to **cold storage** (e.g. Parquet in S3). Summaries and segments stay hot for historical lookups, and raw data can be reloaded if a day ever needs to be re-analysed.
- At larger scale, use **PostGIS** (`geography(Point)` + GiST index, `ST_Within`) or **TimescaleDB** (hypertables with native compression) instead of the portable bounding-box prefilter.

---

## Algorithms

### Stop detection (`StopDetector`)
Runs over the day's ordered pings and grows a cluster while each next ping is within **50 m of the cluster's running centroid**. A centroid is used instead of the first ping so that GPS jitter around a shop does not break the stop.
- If the cluster spans **≥ 15 minutes** (first to last ping), it becomes a stop, and scanning continues after it.
- Otherwise the window slides forward by one ping, so a stop is found even if it starts partway through a short cluster.
- This is linear in practice: walking clusters break after a few pings, and qualifying clusters are skipped in one jump.

Edge cases covered by tests: exactly 15:00 counts as a stop and 14:00 does not; 20 m jitter does not break a stop; slow drift beyond 50 m is not a stop; short pauses between walks are not stops.

### Day timeline (`DayAnalyzer`)
The time between stops becomes **move** segments. Each move runs from the last ping of the previous stop to the first ping of the next stop, with its distance (sum of haversine legs) and a simplified path. Total distance is the sum of the move distances, so GPS jitter inside stops does not inflate it.

### Zone time (`ZoneVisitCalculator`)
1. **Prefilter**: reps with any ping on that day inside the polygon's bounding box (indexed query).
2. **Exact test**: ray-casting point-in-polygon on each candidate's ordered track.
3. **Time accounting** for each pair of consecutive pings:
   - both inside → add the full interval;
   - the pair crosses the boundary → add **half** the interval (unbiased estimate of the crossing time);
   - intervals are **capped at 10 minutes**, so a device that goes silent inside a zone does not inflate the total.
4. It also reports the number of separate entries, the first entry time, and the last time the rep was seen inside.

---

## Configuration

All tunables live in `config/tracking.php` and can be overridden in `.env`:

| Key | Default | Meaning |
|---|---|---|
| `TRACKING_TIMEZONE` | `UTC` (`.env.example`: `Asia/Colombo`) | Timezone that defines a business "day" |
| `TRACKING_STOP_RADIUS_METERS` | `50` | Stop radius |
| `TRACKING_STOP_MIN_DURATION_MINUTES` | `15` | Minimum stop length |
| `TRACKING_MAX_ACCURACY_METERS` | `100` | Pings with worse accuracy are stored but ignored by the analysis |
| `TRACKING_ZONE_MAX_GAP_MINUTES` | `10` | Cap on the time credited between two pings |
| `TRACKING_SIMPLIFY_TOLERANCE_METERS` | `5` | Douglas–Peucker tolerance |
| `TRACKING_INGEST_MAX_BATCH` | `1000` | Maximum pings per ingest request |

---

## Testing

```bash
php artisan test --compact
```

There are 45 tests (unit and feature) covering:
- **Unit**: haversine, convex and concave point-in-polygon, polyline encoding against Google's reference vector, Douglas–Peucker, stop detection edge cases, timeline building.
- **Feature**: Stop Report (live vs. summary source, other days and other reps ignored, inaccurate fixes ignored, business-timezone day boundaries, validation, 404), Zone Report (time inside with boundary halves, multiple entries, gap cap, sorting, validation), ingestion (idempotency, late data marks the day stale and queues a rebuild, validation), the processing command (idempotent re-runs, defaults to yesterday), and the web pages.

Code style is checked with Laravel Pint (`vendor/bin/pint`).

---

## Assumptions

The brief says to make assumptions where details are missing and note them here:

1. **"Day"** means the calendar day in a configurable business timezone (`TRACKING_TIMEZONE`). Pings are stored in UTC.
2. **"Moved less than 50 m"** is measured from the cluster's running centroid, not from the first ping. This is more robust to GPS noise.
3. **Stop duration** runs from the first to the last ping inside the radius. It is not extended to the first ping outside it, which errs on the side of not over-reporting.
4. **Gaps inside a stop** (e.g. the phone sleeping in a shop) do not break the stop. Stops are judged on location, not ping density.
5. **Zone format**: a polygon passed as `lat,lng;lat,lng;…` in the query string. It must have at least 3 vertices, is closed implicitly, is planar (fine at city scale), and must not cross the antimeridian.
6. **Zone time** is estimated from consecutive pings: crossing intervals count half, and gaps are capped at 10 minutes. If a rep passes through a zone entirely between two pings, that visit cannot be observed and is not counted.
7. **Low-accuracy fixes** (> 100 m) are kept for completeness but excluded from all analysis.
8. **Ping timestamps** come from the device and have one-second resolution. Two pings from the same rep in the same second are treated as the same ping. Timestamps more than 5 minutes in the future are rejected.
9. **Authentication** is out of scope for the exercise. In production, devices would authenticate with per-device tokens (e.g. Laravel Sanctum), the rep would be derived from the token instead of the URL, and report endpoints would be restricted to managers.
10. **Rep management** (CRUD) is out of scope. Reps are created by the seeder or factories.

---

## Production notes & next steps

- Authentication: device tokens via Sanctum, plus manager roles and policies on the report endpoints.
- PostgreSQL partitioning and cold-storage archival of raw pings; PostGIS for spatial indexes (see [Scaling the raw log](#3-scaling-the-raw-log-next-steps)).
- Optional server-side ingest buffering (queue or Redis stream) if write volume ever exceeds what direct batched inserts can handle.
- Cache zone reports for past days. Past days rarely change, and late data could invalidate the cache with the same mechanism as `is_stale`.
- Show live positions on the day view for the current day, via polling or Reverb websockets.
