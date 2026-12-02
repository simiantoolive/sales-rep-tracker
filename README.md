# Sales Rep Tracker

A Laravel 13 + PostgreSQL backend and admin reporting portal for ingesting field sales representative GPS pings during shifts, processing daily movement summaries, and serving Stop Reports and Zone Visit Reports.

---

## Implemented Features

- **Role-based authentication:**
  - `UserRole` PHP enum (`rep`, `admin`) enforced by a PostgreSQL `CHECK` constraint and defaulting to `rep`.
  - **API:** Laravel Sanctum Bearer token login (`POST /api/v1/auth/login` with rate limiting and generic invalid-credentials responses), current user (`GET /api/v1/auth/user`), and token revocation on logout (`POST /api/v1/auth/logout`).
  - **Admin Web Portal:** Session-based login (`/login`) with CSRF protection, session regeneration on login, session invalidation on logout, and server-side `can:admin` authorization on all report pages.
- **Shift lifecycle (reps only):**
  - `POST /api/v1/shifts/start` and `POST /api/v1/shifts/end` using server UTC time.
  - Multiple completed shifts per day are allowed (no fixed working hours); at most one active shift per rep is enforced atomically by a PostgreSQL partial unique index (`shifts_one_active_per_user`).
- **Batch GPS ingestion (reps only):**
  - `POST /api/v1/shifts/{shift}/locations` accepts batches up to 500 readings, verifies shift ownership and shift time boundaries (including delayed uploads for completed shifts), deduplicates safe retries by `(user_id, reading_id)`, rejects conflicting `reading_id` reuse with `409 Conflict`, and atomically increments `rep_day_revisions` + marks matching summaries stale only when new rows are inserted.
- **Asynchronous shift-day processing:**
  - `ShiftDayProcessor` reads raw pings chronologically, detects stops (`>= 15 min` within `50 m` using an anti-drift centroid check), builds contiguous stop/move segments with no missing time or distance intervals, and writes `rep_day_summaries` + `rep_day_segments` transactionally using a revision snapshot so concurrent uploads never leave an outdated summary marked fresh.
  - Scheduled command `tracking:dispatch-processing` (every minute) dispatches queued `ProcessShiftDay` jobs (`WithoutOverlapping`) for missing, outdated, or stale summaries.
- **Admin reports (API + Leaflet/OpenStreetMap UI):**
  - **Stop Report:** `GET /api/v1/reps/{user}/stops?date=YYYY-MM-DD` and `/reports/stops` (rep selector, date picker, stop table, interactive map with route polylines and numbered markers).
  - **Zone Report:** `GET /api/v1/zones/visits?date=YYYY-MM-DD&polygon=...` and `/reports/zones` (interactive polygon drawing/clearing on Leaflet map, querying the Zone Report API directly via Sanctum stateful session).

---

## Architecture & Tracking Tables

```mermaid
flowchart LR
    Rep["Rep Mobile Client (Sanctum Token)"] -->|"POST /api/v1/shifts/{shift}/locations"| Ingest["LocationIngestor (single DB tx)"]
    Ingest --> Pings[("location_pings")]
    Ingest --> Rev[("rep_day_revisions (revision++)")]
    Ingest -.->|"marks is_stale = true"| Sum[("rep_day_summaries")]
    Sched["Schedule: tracking:dispatch-processing (every minute)"] -->|"missing / behind / stale"| Job["ProcessShiftDay (Queue + WithoutOverlapping)"]
    Job --> Proc["ShiftDayProcessor (reads revision before pings)"]
    Proc --> Pings
    Proc --> Sum
    Proc --> Seg[("rep_day_segments")]
    Admin["Admin (API Token or Web Session)"] --> StopAPI["Stop Report API & /reports/stops"]
    Admin --> ZoneAPI["Zone Report API & /reports/zones"]
    StopAPI -->|"fresh summary"| Sum
    StopAPI -->|"stale / missing fallback"| Pings
    ZoneAPI -->|"raw timestamped pings"| Pings
```

| Table | Purpose | Key Constraints & Indexes |
|---|---|---|
| `users` | Accounts with `role` (`rep` or `admin`) | `CHECK (role IN ('rep', 'admin'))`, default `rep` |
| `shifts` | Rep working shifts (`started_at`, nullable `ended_at` in UTC) | Partial unique `(user_id) WHERE ended_at IS NULL`; `UNIQUE (id, user_id)` for composite ownership FKs; `CHECK (ended_at IS NULL OR ended_at >= started_at)` |
| `location_pings` | Raw GPS readings (`reading_id`, lat/lng `decimal(9,6)`, `recorded_at`, `received_at`, `accuracy_meters`, `speed_mps`) | Composite FK `(shift_id, user_id) -> shifts(id, user_id)` `ON DELETE RESTRICT`; `UNIQUE (user_id, reading_id)`; coordinate & non-negative `CHECK`s; indexes on `(user_id, recorded_at)`, `(shift_id, recorded_at)`, `(recorded_at)` |
| `rep_day_revisions` | Monotonic revision counter per `(shift_id, tracked_on)` incremented only during ingestion | Composite FK to `shifts(id, user_id)` `ON DELETE RESTRICT`; `UNIQUE (shift_id, tracked_on)`; index `(user_id, tracked_on)` |
| `rep_day_summaries` | Processed summary per `(shift_id, tracked_on)` (`ping_count`, `distance_meters`, `track_polyline`, `is_stale`, `source_revision`, `processed_at`) | Composite FK to `shifts(id, user_id)` `ON DELETE RESTRICT`; `UNIQUE (shift_id, tracked_on)`; index `(user_id, tracked_on)` |
| `rep_day_segments` | Ordered `stop` / `move` segments belonging to a summary | FK `rep_day_summary_id` `ON DELETE CASCADE`; `UNIQUE (rep_day_summary_id, sequence)`; `CHECK (type IN ('stop', 'move'))`; time-order & coordinate `CHECK`s |

---

## Requirements

- **PHP 8.3+** with `pdo_pgsql`, `pgsql`, `mbstring`, `openssl`, `fileinfo`, `ctype`, `json`, `tokenizer`, `xml`, `curl`, `zip` (verified on PHP 8.3.37)
- **Composer 2** (verified on 2.9.2)
- **PostgreSQL 16+** (verified on PostgreSQL 16.11)
- **No Node build step required:** the admin UI uses Blade templates and loads Leaflet 1.9.4 + OpenStreetMap tiles from public CDNs in the browser.

---

## Local Setup

1. **Install PHP dependencies:**
   ```bash
   composer install
   cp .env.example .env
   php artisan key:generate
   ```

2. **Create dedicated PostgreSQL user and two databases** (development + separate test database):
   ```sql
   CREATE ROLE sales_rep_tracker LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD 'choose-a-local-password';
   CREATE DATABASE sales_rep_tracker OWNER sales_rep_tracker ENCODING 'UTF8';
   CREATE DATABASE sales_rep_tracker_test OWNER sales_rep_tracker ENCODING 'UTF8';
   ```
   *(On Windows, you may also run `powershell -ExecutionPolicy Bypass -File .\scripts\setup-postgres.ps1`.)*

3. **Configure `.env`** with your local PostgreSQL host, port (standard `5432`, or your local PostgreSQL port), database `sales_rep_tracker`, user `sales_rep_tracker`, and password.
   - `phpunit.xml` forces `DB_CONNECTION=pgsql` and `DB_DATABASE=sales_rep_tracker_test`, and `tests/TestCase.php` aborts if a test run ever points at a database whose name does not end in `_test`.

4. **Migrate and seed local demo data:**
   ```bash
   php artisan migrate --seed
   ```
   In `local` and `testing` environments, `DatabaseSeeder` runs `DemoUserSeeder` and `DemoMovementSeeder`, creating 1 admin, 2 reps, 3 previous days of completed shifts per rep, 2,166 raw GPS readings (30 s interval), and calculated `rep_day_revisions`, `rep_day_summaries`, and `rep_day_segments`. Demo seeders refuse to run in `production` or `staging`, and re-running is safe without creating duplicates or altering existing accounts.

5. **Start the local services** (three terminals):
   ```bash
   # Terminal 1 — HTTP server (http://127.0.0.1:8000)
   php artisan serve --host=127.0.0.1 --port=8000

   # Terminal 2 — Queue worker (processes ProcessShiftDay jobs)
   php artisan queue:work --tries=3 --backoff=10,30,60

   # Terminal 3 — Scheduler (runs tracking:dispatch-processing every minute)
   php artisan schedule:work
   ```

   **Standard Linux production cron entry** (do not modify local Windows Task Scheduler):
   ```cron
   * * * * * cd /path-to-project && php artisan schedule:run >> /dev/null 2>&1
   ```

---

## Local Demo Credentials (Development Only)

All local demo accounts use the password **`demo-password-local-only`** and `@example.test` addresses:

| Role | Name | Email |
|---|---|---|
| `admin` | Avery Quinn | `admin@example.test` |
| `rep` | Jordan Pike | `jordan.rep@example.test` |
| `rep` | Casey Lund | `casey.rep@example.test` |

- **Admin web UI:** open `http://127.0.0.1:8000/login` and sign in as `admin@example.test`.

---

## API Authentication & Report Examples

### 1. Obtain an Admin Sanctum Token
```bash
curl -s -X POST http://127.0.0.1:8000/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{"email":"admin@example.test","password":"demo-password-local-only","device_name":"curl"}'
```

### 2. Stop Report — `GET /api/v1/reps/{user}/stops?date=YYYY-MM-DD`
Requires an `admin` Sanctum token (or authenticated admin web session). `{user}` must be a `rep`.
```bash
curl -s "http://127.0.0.1:8000/api/v1/reps/2/stops?date=2026-12-01" \
  -H "Authorization: Bearer <ADMIN_TOKEN>" \
  -H "Accept: application/json"
```
Returns `data.rep`, `data.date`, `data.timezone`, chronologically ordered `data.stops` (`shift_id`, `latitude`, `longitude`, `arrived_at`, `departed_at`, local times, `duration_seconds`, `point_count`), and `data.routes` (`shift_id`, `track_polyline`, `ping_count`, `distance_meters`, `source`: `"summary"` or `"live"`).

### 3. Zone Report — `GET /api/v1/zones/visits?date=YYYY-MM-DD&polygon=...`
- **Polygon format:** URL-encoded JSON array of `[lat, lng]` numeric pairs (3–50 distinct vertices; optional closing vertex auto-stripped; must be non-degenerate and non-self-intersecting).
```bash
curl -s --get "http://127.0.0.1:8000/api/v1/zones/visits" \
  --data-urlencode "date=2026-12-01" \
  --data-urlencode "polygon=[[12.973,77.593],[12.973,77.598],[12.978,77.598],[12.978,77.593]]" \
  -H "Authorization: Bearer <ADMIN_TOKEN>" \
  -H "Accept: application/json"
```
Returns `data.visitors` sorted by `total_seconds` descending, with `user_id`, `name`, `email`, `total_seconds`, `visit_count`, `first_entered_at`, `last_exited_at`, and local timestamps.

### Additional Endpoints (Rep Role)
- `POST /api/v1/shifts/start` — starts a shift (`201`, or `409` if already active).
- `POST /api/v1/shifts/end` — ends the active shift (`200`, or `409` if none active).
- `POST /api/v1/shifts/{shift}/locations` — ingests a batch of GPS readings (`201` on new inserts, `200` on duplicate-only retry, `409` on conflicting `reading_id`).
- `GET /api/v1/auth/user`, `POST /api/v1/auth/logout`, `GET /api/v1/admin/users` (admin only).

---

## Storage, Indexing & Historical Lookup Strategy

- **Raw history is retained:** `location_pings` is the append-only source of truth; derived `rep_day_summaries` and `rep_day_segments` are stored *alongside* raw pings to accelerate repeated historical Stop Report reads and map rendering. Because raw rows are kept, total database size grows linearly with reps × days rather than shrinking automatically.
- **Write efficiency:** readings are uploaded in batches (up to 500 per request) and inserted in bulk via `insertOrIgnore` backed by `UNIQUE (user_id, reading_id)` and composite `(shift_id, user_id)` foreign-key ownership checks.
- **Read efficiency:**
  - **Stop Report** reads precomputed `rep_day_summaries` + `rep_day_segments` (with Douglas–Peucker simplified polylines) whenever `is_stale = false` and `source_revision >= rep_day_revisions.revision`, falling back to live calculation from indexed `(shift_id, recorded_at)` raw pings if a summary is missing or stale.
  - **Zone Report** uses an indexed date + bounding-box prefilter on `location_pings` (`recorded_at`, `latitude`, `longitude`) to narrow candidate shifts, then loads each candidate shift's ordered raw pings for that date so outside boundary-neighbouring points are available for entry/exit interpolation.
- **Future scale options (not implemented here):** PostgreSQL monthly range partitioning on `location_pings(recorded_at)`, archiving old raw partitions to object storage (e.g. Parquet/S3) while keeping summaries hot, and PostGIS `geography` + GiST indexing for arbitrary spatial queries.

---

## Assumptions, Estimation Methods & Known Limitations

- **Stop detection (`StopDetector`):** every point in a candidate window must stay within `50 m` of the window's centroid (checked on every expansion to prevent centroid drift during slow walking), with no consecutive gap `> 300 s`, for at least `900 s` (15 min). Walking points within 50 m immediately entering/leaving a stop are absorbed into the stop window. Adjacent stop/move segments share exact boundary timestamps so no time or distance intervals are dropped.
- **Distance calculation:** Haversine distance summed along movement segments; stationary jitter inside stops contributes `0.00 m`.
- **Zone time estimation (`ZoneVisitCalculator`):** movement between consecutive raw pings is linearly interpolated to estimate boundary crossing times; gaps `> 300 s` are excluded rather than assumed inside the zone; overlapping/adjacent intervals across visits and shifts for the same rep are merged before summing. Reported durations are estimates derived from discrete GPS samples, not continuous exact ground truth.
- **Midnight crossings:** `tracked_on` is computed in `config('tracking.business_timezone')` (default `UTC`). Each business date is processed independently over its half-open UTC interval `[startUtc, endExclusiveUtc)`, so a single stop spanning midnight is split across two dates.
- **Known limitations:**
  - **Bounding-box prefilter edge case:** a track segment that slices across a tiny polygon without any ping falling inside the polygon's bounding box would be skipped by the prefilter.
  - **Token expiry:** Sanctum tokens currently have `expiration => null` (no automatic expiry/pruning).
  - **Summary freshness delay:** newly uploaded pings are queued by the 1-minute scheduler (`StopReportService` falls back to live calculation in the meantime so reports never return stale data).
  - **Browser map assets:** Leaflet CSS/JS and OpenStreetMap tiles load from public CDNs.
  - **Automated browser verification:** Chrome DevTools remote debugging was unavailable in the local environment during final checks, so web login, CSRF, role guards, HTML rendering, and stateful Sanctum Zone API calls were verified via Laravel feature tests (`AdminReportPagesTest`) rather than a live headless Chrome run.

---

## Testing

Run the full PHPUnit suite against the separate `sales_rep_tracker_test` PostgreSQL database:

```bash
php artisan test --compact
```

Run the code formatter check:

```bash
vendor/bin/pint --dirty --format agent
```

**Latest verified test run:** `207 passed (1,135 assertions)` on PostgreSQL (`sales_rep_tracker_test`), Pint passed.
