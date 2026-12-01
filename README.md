# Sales Rep Tracker

A Laravel 13 service that ingests, processes and queries the GPS logs that field sales representatives' company phones record during their working shift.

- **Stop Report**: places where a rep stayed within 50 m for 15 minutes or longer on a given day.
- **Zone Report**: which reps entered a polygon on a given day, and an **estimate** of the time each spent inside it.
- **Day view**: a timeline of stops and movements next to the track on a Leaflet + OpenStreetMap map (no API key needed).

Everything is restricted to the configured **working shift** (default 09:00 inclusive to 17:00 exclusive, business timezone). Uploads come from **authenticated devices**, and reports are available only to **authenticated managers**, for their own team.

---

## Contents

- [Quick start (local)](#quick-start-local)
- [Authentication & authorization](#authentication--authorization)
- [Working shift](#working-shift)
- [API](#api)
- [Architecture](#architecture)
- [Consistency: uploads vs. processing](#consistency-uploads-vs-processing)
- [Storage and performance (what is and isn't saved)](#storage-and-performance-what-is-and-isnt-saved)
- [Algorithms and estimation limits](#algorithms-and-estimation-limits)
- [Configuration](#configuration)
- [Testing](#testing)
- [Assumptions](#assumptions)
- [Known limitations](#known-limitations)

---

## Quick start (local)

### Requirements

- PHP **8.3+** with the extensions `pdo_sqlite` (or `pdo_pgsql`), `mbstring`, `openssl`, `fileinfo`, `curl`, `zip`
- Composer 2
- No Node build step is needed. The UI is plain Blade, and Leaflet loads from a CDN.

### 1. Install

```bash
git clone <repo-url> sales-rep-tracker
cd sales-rep-tracker
composer install
cp .env.example .env            # PowerShell: Copy-Item .env.example .env
php artisan key:generate
```

Optionally set a password for the demo manager in your **local** `.env` (never commit it):

```dotenv
DEMO_MANAGER_PASSWORD=choose-a-local-password
```

If it is left empty, the seeder generates a random password and prints it once.

### 2. Database

SQLite (zero config):

```bash
touch database/database.sqlite   # PowerShell: New-Item database/database.sqlite
php artisan migrate --seed
```

The seeder creates the demo manager `manager@example.com`, five reps on that manager's team, and two days of realistic 09:00–17:00 tracks (yesterday, plus today until now). Yesterday is processed into summaries; today is served live from raw pings.

To use PostgreSQL instead, set the connection in `.env` (the code uses only portable query-builder features):

```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=sales_rep_tracker
DB_USERNAME=postgres
DB_PASSWORD=your-local-password
```

### 3. Run the processes

Run these in three terminals:

```bash
php artisan serve          # web + API on http://127.0.0.1:8000
php artisan queue:work     # REQUIRED: rebuilds summaries after late or concurrent uploads
php artisan schedule:work  # REQUIRED: nightly processing (00:30) + stale-day sweep (every 5 min)
```

In production, run `queue:work` under a process supervisor and call `php artisan schedule:run` every minute from cron. Without a queue worker, uploads are still stored and reports stay correct (outdated days are computed live from raw pings), but summaries are not rebuilt until a worker runs.

### 4. Preview

1. Open <http://127.0.0.1:8000> and sign in as `manager@example.com` with the password from step 1, or the one the seeder printed.
2. Click **View day** for a rep to see the timeline and map.

To call the API, issue tokens. Each token is printed once, so store it securely:

```bash
php artisan tracking:issue-manager-token manager@example.com          # reports token
php artisan tracking:register-device REP-0001 PHONE-0001 --name="Galaxy A15"  # device upload token
```

```bash
curl -H "Authorization: Bearer <reports-token>" -H "Accept: application/json" \
  "http://127.0.0.1:8000/api/v1/sales-reps/1/stops?date=2026-11-30"
```

### Admin commands

| Command | Purpose |
|---|---|
| `tracking:create-manager {email} [--name=] [--assign=REP-0001 --assign=REP-0002]` | Create or promote a manager. Prints a generated password once and assigns reps to their team. |
| `tracking:issue-manager-token {email}` | Issue a read-only reports token (`reports:read`) |
| `tracking:register-device {employee_code} {identifier} [--name=]` | Assign a phone to a rep and issue its upload token (`locations:write`). Revokes the device's previous tokens; re-running with another employee code reassigns the phone. |
| `tracking:process-day [Y-m-d] [--rep=ID]` | Build summaries for a day (default: yesterday) |
| `tracking:rebuild-stale` | Queue rebuilds for every outdated or never-built past day (also scheduled every 5 minutes) |

---

## Authentication & authorization

Authentication uses **Laravel Sanctum**, the only dependency added (`laravel/sanctum` ^4.5, first-party). It provides hashed, revocable personal access tokens with abilities, which fits both machine clients (phones) and manager API clients without OAuth. Its `personal_access_tokens` migration is included.

| Actor | How it authenticates | What it can do |
|---|---|---|
| **Device** (company phone, `devices` table, assigned to exactly one rep) | Bearer token with ability `locations:write` | `POST /api/v1/locations` only. **The rep is always derived from the device's assignment**, and any `sales_rep_id` in the payload is ignored. |
| **Manager** (`users.is_manager = true`) | Session login for the web pages; bearer token with ability `reports:read` for the API | Read reports and pages **for reps on their own team** (`sales_reps.manager_id`) |
| Any other user | – | Nothing (403) |

The rules are enforced by route middleware (`auth:sanctum` / `auth`, Sanctum `abilities:`) and `App\Policies\SalesRepPolicy`:
- No or invalid token → `401` (API). Unauthenticated page requests → redirect to `/login`.
- A device token on a report endpoint → `403`. A manager token on the upload endpoint → `403`.
- A non-manager user → `403`.
- A rep on **another manager's team** → `404`, so a manager cannot discover reps outside their team.
- The Zone Report only ever considers the signed-in manager's reps.
- Login is rate-limited (5 per minute per email and IP). Uploads are limited to 120 requests per minute per device.

**Secrets:** `.env` is git-ignored. Tokens and generated passwords are printed once and stored only as hashes. Nothing secret is seeded into source control. Revoking a device is `$device->tokens()->delete()`, or simply re-running `tracking:register-device`.

---

## Working shift

- **Window:** `TRACKING_SHIFT_START` (inclusive) to `TRACKING_SHIFT_END` (exclusive), default **09:00:00 ≤ t < 17:00:00**, in `TRACKING_TIMEZONE`. Overnight shifts are not supported, and the end must be after the start.
- **Eligibility uses the ping's recorded (device) timestamp**, never the upload time. A ping recorded at 16:45 and uploaded at 21:00, or the next morning, is accepted.
- **Out-of-shift pings are rejected, not discarded.** The whole batch is validated before anything is written. If any ping is outside the shift, the request fails with `422` and nothing is stored. Each offending ping gets an error, for example:
  ```json
  { "errors": { "pings.1.recorded_at": ["The pings.1.recorded_at (2026-11-20 17:00:05) is outside the working shift (09:00–17:00 Asia/Colombo). Out-of-shift locations are not accepted."] } }
  ```
- **Every read applies the same window:** Stop Report, Zone Report, processed summaries, the nightly job and the map timeline only read pings inside the shift. Any out-of-shift rows that already exist (e.g. imported before the rule) are ignored consistently.
- **The phone must stop collecting outside the shift.** The backend can reject and ignore data, but it cannot control the device. The mobile app must schedule location collection only between shift start and end in the business timezone. It should still upload buffered in-shift pings later, which the API accepts.

---

## API

All endpoints are under `/api/v1`, return JSON, and require `Accept: application/json` plus a bearer token. Timestamps in responses are ISO-8601 in the business timezone.

### Upload pings (device token)

```
POST /api/v1/locations
```

```json
{
  "pings": [
    { "latitude": 6.9271, "longitude": 79.8612, "recorded_at": "2026-12-01T09:00:00+05:30", "accuracy_meters": 6.5, "speed_mps": 1.2 }
  ]
}
```

Response `201`:

```json
{ "data": { "received": 1, "stored": 1, "duplicates": 0, "conflicts": 0, "conflicting_indexes": [] } }
```

- 1–1000 pings per request (`TRACKING_INGEST_MAX_BATCH`). Every ping must be inside the shift and recorded no more than 5 minutes in the future.
- **Atomic:** all new pings in the batch, and the invalidation of every affected day, are committed in one database transaction. A failure part-way stores nothing, and the device can retry the same batch.
- **Idempotent:** a ping is identified by `(rep, recorded_at to the second)`. Re-sent identical pings are counted as `duplicates`.
- **Conflicts are reported, not hidden:** if a stored second is re-sent with *different* coordinates, the first stored value is kept, and the ping is counted in `conflicts` with its index in `conflicting_indexes`. Two contradictory pings for the same second *within one batch* reject the batch (`422`).

### Stop Report (manager token)

```
GET /api/v1/sales-reps/{salesRep}/stops?date=YYYY-MM-DD
```

```json
{
  "data": [
    {
      "latitude": 6.90219, "longitude": 79.8582,
      "arrived_at": "2026-11-30T09:14:00+05:30", "departed_at": "2026-11-30T09:43:00+05:30",
      "duration_seconds": 1740, "duration_human": "29m", "ping_count": 59
    }
  ],
  "meta": {
    "sales_rep": { "id": 1, "name": "Nimal Perera", "employee_code": "REP-0001" },
    "date": "2026-11-30", "timezone": "Asia/Colombo", "shift": "09:00–17:00 Asia/Colombo",
    "criteria": { "radius_meters": 50, "min_duration_minutes": 15 },
    "ping_count": 960, "source": "summary"
  }
}
```

`meta.source` is `summary` when served from a processed summary that matches the day's latest upload. It is `live` when computed from raw pings: today, never processed, or outdated by a later upload and waiting for its rebuild. `arrived_at`/`departed_at` are the first and last GPS samples inside the stop. The true arrival and departure fall somewhere between those samples and their neighbours.

### Zone Report (manager token)

```
GET /api/v1/zones/visits?date=YYYY-MM-DD&polygon=lat,lng;lat,lng;lat,lng[;...]
```

The polygon must have 3–200 distinct vertices and enclose a non-zero area. It must not self-intersect or span 180° of longitude or more, and the string is limited to 10,000 characters. It is closed implicitly; a repeated closing vertex is allowed. Results cover only the manager's team, sorted by estimated time inside.

```json
{
  "data": [
    {
      "sales_rep": { "id": 1, "name": "Nimal Perera", "employee_code": "REP-0001" },
      "first_entered_at": "2026-11-30T09:12:30+05:30",
      "last_seen_inside_at": "2026-11-30T09:45:00+05:30",
      "entries": 1, "pings_inside": 66,
      "estimated_seconds_inside": 1980, "estimated_time_inside_human": "33m"
    }
  ],
  "meta": { "date": "2026-11-30", "shift": "09:00–17:00 Asia/Colombo", "max_gap_minutes": 10, "estimation": "…", "polygon": [ … ] }
}
```

### Web pages (manager session)

| URL | Description |
|---|---|
| `/login` | Manager sign-in |
| `/` | The manager's reps, with links to each rep's last tracked day |
| `/sales-reps/{id}/day?date=YYYY-MM-DD` | Stats, timeline (stops/movements) and Leaflet map, all limited to the shift |

---

## Architecture

```mermaid
flowchart LR
    D["Device (token)"] -->|"POST batch"| I["LocationIngestor<br/>one transaction"]
    I --> P[("location_pings<br/>raw, append-only")]
    I --> R[("rep_day_revisions<br/>revision++ per affected day")]
    I -->|"after commit, if outdated"| Q["ProcessRepDay job"]
    SW["tracking:rebuild-stale<br/>every 5 min"] --> Q
    N["tracking:process-day<br/>nightly 00:30"] --> PR
    Q --> PR["RepDayProcessor<br/>reads revision, then pings"]
    PR --> S[("rep_day_summaries<br/>+ rep_day_segments<br/>stamped with source_revision")]
    M["Manager (session/token)"] --> API["Stop / Zone / Day view"]
    API --> DRS["DayReportService"]
    DRS -->|"summary.source_revision == revision"| S
    DRS -->|"otherwise"| P
```

| Layer | Classes |
|---|---|
| HTTP | `Api\V1\{LocationIngest,StopReport,ZoneVisit}Controller`, Form Requests (`StoreLocationPingsRequest`, `ZoneVisitRequest`, `StopReportRequest`), `WithinWorkingShift` rule, API Resources, `Auth\LoginController`, `SalesRep(Day)Controller` + Blade |
| Auth | Sanctum tokens on `Device` and `User`, `SalesRepPolicy` |
| Domain (`app/Services/Tracking`) | `LocationIngestor`, `RepDayRevisions`, `RepDayRebuildDispatcher`, `TrackLoader`, `StopDetector`, `DayAnalyzer` → `DayAnalysis`, `RepDayProcessor`, `DayReportService`, `ZoneVisitCalculator` |
| Geo (`app/Support/Geo`) | `GeoMath` (haversine, point-in-polygon, polygon checks), `TrackSimplifier` (Douglas–Peucker), `Polyline` |
| Time | `App\Support\TrackingDay` (business day, shift bounds, UTC ranges) |

| Table | Purpose |
|---|---|
| `sales_reps` | Field team; `manager_id` → `users` |
| `devices` | Phones; `sales_rep_id`, unique `identifier`; tokenable for Sanctum |
| `users` | Managers (`is_manager`) |
| `location_pings` | **Raw source of truth.** Unique `(sales_rep_id, recorded_at)`; index `(recorded_at, latitude, longitude)` for the zone prefilter |
| `rep_day_revisions` | Revision counter per rep and business day |
| `rep_day_summaries` / `rep_day_segments` | Derived day summary, stop/move timeline, encoded polylines; `source_revision` |

---

## Consistency: uploads vs. processing

The problem was that the processor read the pings and then wrote a "fresh" summary. A ping committed in between was missing from the summary, and nothing marked it outdated.

The fix uses a **per-day revision**:

1. **Ingest:** in the same transaction as the inserts, `rep_day_revisions.revision` is incremented for every business day that received new pings.
2. **Process:** `RepDayProcessor` reads the day's revision **before** it reads the pings, then stores the summary with `source_revision = <that revision>`. The write is guarded so that a slower, older run can never overwrite a summary built from a newer revision (`lockForUpdate` + revision comparison).
3. **Read:** a summary is used only while `source_revision == current revision`. Otherwise the day is computed live from raw pings, so a report never omits an accepted upload.
4. **Follow-up rebuilds cannot be lost:**
   - after commit, the ingest queues a rebuild for every affected day that is outdated, including **today** if today was processed manually;
   - after writing, the processor checks the revision again and queues a follow-up if it moved;
   - `ProcessRepDay` is deliberately **not** a unique job. A unique lock held during a running rebuild, or left behind by a failed dispatch, could drop the follow-up. Duplicate jobs are cheap, because a job exits immediately when the summary is already current;
   - if dispatching fails (queue down), the error is reported, the upload still succeeds, and the day stays marked outdated. A retried upload re-requests the rebuild, and the scheduled `tracking:rebuild-stale` sweep recovers anything left over.

`tests/Feature/ConcurrentProcessingTest.php` demonstrates the interleaving deterministically. It injects an upload between the processor's ping read and its summary write. The tests fail if the revision is read after the pings or if the job is made unique (checked by temporarily reintroducing each defect).

---

## Storage and performance (what is and isn't saved)

**Zero data loss means the raw pings are kept.** Summaries are stored *in addition* to them, so **total database storage grows**: it is the raw pings plus a comparatively small derived summary. The earlier claim that storage shrinks by ~95% was wrong and has been removed.

What the design does provide:

| Aspect | Effect |
|---|---|
| **Derived track size** | A processed day of ~960 in-shift pings is stored as one encoded, simplified polyline (~2–2.5 KB) plus ~15–20 segment rows with their own short polylines (~1–1.5 KB). That is a small fraction of the raw rows for the same day, but it is extra storage on top of them. |
| **Total storage** | Raw pings (≈ one row per ping, with two indexes) + revisions (one row per rep-day) + summaries. It grows linearly with reps × days. Reducing it requires the archival options below, not summarisation. |
| **Query performance** | Processed past days are answered from a handful of summary rows instead of re-reading and re-analysing ~1,000 pings. Raw reads (today, outdated days, zone checks) use the `(sales_rep_id, recorded_at)` index and read three columns without Eloquent hydration. The zone report first narrows candidates with an indexed date and bounding-box query, then loads the in-shift track of each candidate rep (one query per candidate). |

To actually reduce storage at scale (not implemented): partition `location_pings` by month (PostgreSQL), move old partitions to cold storage (e.g. Parquet/S3) while keeping summaries hot, or use TimescaleDB compression. PostGIS (`geography` + GiST) would replace the portable bounding-box prefilter.

---

## Algorithms and estimation limits

GPS gives discrete, noisy samples. **Durations, distances and zone times are estimates derived from those samples, not exact measurements.**

### Stop detection (`StopDetector`)
- A cluster of consecutive pings is grown one ping at a time. A ping is accepted only if, after adding it, **every** ping in the cluster is within the radius (50 m) of the cluster's new centroid.
- A cluster spanning ≥ 15 minutes (first to last sample) is a stop. Otherwise the window slides forward by one ping.
- The centroid is checked against the radius minus 0.1 m, so the guarantee also holds for the reported centre, which is rounded to 6 decimals.
- This fixes a confirmed defect: the old check compared each new ping only with the *running* centroid, so slow "creeping" drift could pull the centroid along. One reproduced case reported a stop for a track covering ~196 m in 15 minutes, with the first ping ~148 m from the reported centre.
- Re-measuring is bounded with the triangle inequality, so ordinary days stay roughly linear.
- **Limitation:** clusters are grown greedily from the first ping. A genuine stop whose GPS jitter approaches the full radius (e.g. ±45 m on a 50 m radius) can be split or missed, because an early sub-cluster can momentarily exceed the radius. Jitter up to ~±40 m is detected in tests.

### Timeline and distance (`DayAnalyzer`)
Moves run from the last ping of one stop to the first ping of the next. Distance is the sum of haversine distances between consecutive samples; it is labelled "estimated" in the UI. It under-estimates curved paths between samples, and jitter on moves adds noise. Pings with reported accuracy worse than 100 m are stored but excluded from all analysis.

### Zone time (`ZoneVisitCalculator`)
For each pair of consecutive in-shift samples: both inside → the full interval counts; the pair crosses the boundary → half the interval counts (the crossing time is unknown); every interval is capped at 10 minutes. A single sample inside counts as an entry with 0 s. A pass that happens entirely between two samples cannot be observed. Point-in-polygon treats coordinates as planar (fine at city scale).

---

## Configuration

All tunables are in `config/tracking.php` and can be overridden in `.env`:

| Key | Default | Meaning |
|---|---|---|
| `TRACKING_TIMEZONE` | `UTC` (`.env.example`: `Asia/Colombo`) | Business timezone: defines "day" and the shift |
| `TRACKING_SHIFT_START` / `TRACKING_SHIFT_END` | `09:00` / `17:00` | Shift window (start inclusive, end exclusive, `HH:MM`) |
| `TRACKING_STOP_RADIUS_METERS` | `50` | Stop radius |
| `TRACKING_STOP_MIN_DURATION_MINUTES` | `15` | Minimum stop length |
| `TRACKING_MAX_ACCURACY_METERS` | `100` | Worse fixes are stored but ignored by analysis |
| `TRACKING_ZONE_MAX_GAP_MINUTES` | `10` | Cap on time credited between two samples |
| `TRACKING_SIMPLIFY_TOLERANCE_METERS` | `5` | Douglas–Peucker tolerance for derived tracks |
| `TRACKING_INGEST_MAX_BATCH` | `1000` | Maximum pings per upload |
| `DEMO_MANAGER_PASSWORD` | *(empty)* | Seeder only; random if empty |

---

## Testing

```bash
php artisan test --compact
vendor/bin/pint --format agent
```

The suite has 107 tests. It runs on in-memory SQLite and pins the timezone and shift in `phpunit.xml`. It covers:
- **Stop detection:** creeping drift (the reproduced ~196 m case), slow drift, heavy jitter, exactly 15:00 vs 14:00, and an invariant check that every ping of every stop lies within 50 m of the reported centre.
- **Consistency:** an upload interleaved during processing, a lost upload dispatch, a slower run overwriting newer data, non-unique jobs and no-op rebuilds, today's processed summary followed by more uploads, batches spanning several days, a mid-batch failure followed by a retry (SQLite trigger), dispatch failure and retry, and the stale-day sweep.
- **Auth:** 401 without a token; real device tokens and revocation; device↔manager ability separation; non-managers refused; other teams' reps hidden (404) on the API and the pages; login, logout and throttling; the policy matrix.
- **Shift:** boundary seconds in local time and UTC, delayed uploads, mixed valid/invalid batches with exact messages, configured shifts, and old out-of-shift rows ignored by every report.
- **Zone and validation:** estimated time with boundary halves, gap cap, single sample, sorting, team scoping, closed, degenerate, collinear, self-intersecting, antimeridian and oversized polygons, and impossible dates.

### PostgreSQL

To run the suite against a **separate, disposable** PostgreSQL database (never your working database), set real environment variables. They take precedence over `phpunit.xml`:

```powershell
# create once:  createdb -h 127.0.0.1 -p 5432 -U postgres sales_rep_tracker_test
$env:DB_CONNECTION="pgsql"; $env:DB_HOST="127.0.0.1"; $env:DB_PORT="5432"
$env:DB_DATABASE="sales_rep_tracker_test"; $env:DB_USERNAME="postgres"; $env:DB_PASSWORD="<password>"
php artisan test --compact
```

The partial-failure test uses a SQLite trigger and is skipped on PostgreSQL.

---

## Assumptions

1. A **day** is a calendar day in `TRACKING_TIMEZONE`, and the **shift** sits inside that day (no overnight shifts). Pings are stored in UTC.
2. Shift eligibility is decided by the device's `recorded_at`, truncated to the second, as stored.
3. **"Moved less than 50 m"** means every sample of the stop lies within 50 m of the stop's reported centre.
4. Stop duration runs from the first to the last sample inside the radius. Gaps inside a stop (phone asleep in a shop) do not break it.
5. A ping is identified by `(rep, second)`. The first stored coordinates for a second win, and later contradictory re-sends are reported as `conflicts`.
6. Zone polygons are planar, use `lat,lng;…` order, and must be simple (non-self-intersecting) and not cross the antimeridian.
7. Each device belongs to exactly one rep at a time, and each rep has at most one manager.
8. Rep CRUD is out of scope. Reps come from the seeder or factories, and teams are assigned with `tracking:create-manager --assign`.

## Known limitations

- **Stop detection is greedy:** jitter approaching the full radius can split or hide a genuine stop (see above).
- **Zone report cost:** it loads the in-shift track of each candidate rep separately. That is fine for teams of tens to hundreds, but large fleets would want PostGIS or pre-computed per-day bounding boxes.
- **Concurrency is demonstrated deterministically in-process.** Multi-process load testing against PostgreSQL has not been done.
- **Tokens do not expire by default.** Set `SANCTUM_EXPIRATION` (minutes) or rotate device tokens with `tracking:register-device`.
- Phone-side behaviour (stopping collection outside the shift, buffering offline) is the mobile app's responsibility.
