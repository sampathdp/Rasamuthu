# GPS Tracking Design

## Principles

- Transparent: the representative grants permission after an explanation, and a persistent notification is visible whenever the tracking service runs.
- Automatic: tracking runs 07:30 to 20:30 (server setting) except on days off set by the office. There is no Stop button; signing out ends it.
- Runs while the app is closed: with "Allow all the time", an alarm starts `TrackingService`, which runs the Dart app without a screen (`TrackingEngine`). It also restarts after a reboot, and every 15 minutes if Android closed it.
- Limits: force-stopping the app stops alarms until it is opened again. Some phone makers also need the app set to "unrestricted" battery use.
- No silent loss: points are written to SQLite first and removed only after the server acknowledges them.

## Backend contract

There is no dedicated GPS endpoint; points go through mobile sync (`GpsPointsSyncHandler`):

```
POST /api/v1/mobile/sync           X-Device-Id: <device_identifier>
items[].type = "gps_points"
items[].payload.points[] = {
  client_point_id  (26-char ULID, unique per device)
  latitude, longitude
  accuracy_meters  (0–100000, optional)
  speed_mps        (0–200, optional)
  heading_degrees  (integer 0–359, optional)
  event_type       ("track")
  recorded_at      (ISO-8601 UTC)
}
```

The server stores points with `INSERT IGNORE` on (device, client_point_id), so re-sending a point after a lost reply never duplicates it. There is no tracking-session reference in the API, so the app sends none.

Out-of-range optional values are omitted rather than clamped. Up to 200 points are sent per item (server maximum `ERP_SYNC_MAX_GPS_POINTS`, default 500).

## Permission flow

| State | What the app shows | Action |
|---|---|---|
| Not asked / denied | Explanation sheet: what is recorded, why, when it runs, the notification, no background permission | "Continue" requests "While using the app" |
| Permanently denied | Red notice | "Open app settings" |
| Location services off | Red notice | "Open location settings" |
| Granted | Green notice | Start is allowed |
| Device not approved | Warning | Start refused with a message |
| Role without `mobile.sync` | Message | Start refused |

On Android 13+ the app also requests notification permission when tracking starts, so the tracking notification is visible.

Manifest permissions: `ACCESS_FINE_LOCATION`, `ACCESS_COARSE_LOCATION`, `ACCESS_BACKGROUND_LOCATION`, `FOREGROUND_SERVICE`, `FOREGROUND_SERVICE_LOCATION`, `POST_NOTIFICATIONS`, `RECEIVE_BOOT_COMPLETED`, `SCHEDULE_EXACT_ALARM` / `USE_EXACT_ALARM`, `WAKE_LOCK`, `REQUEST_IGNORE_BATTERY_OPTIMIZATIONS`, `INTERNET`. Google Play restricts several of these; the app is distributed as an APK.

## Sampling and battery

- Interval selectable in the app: 30 s, 1 min (default), 2 min, 5 min; stored in shared preferences. Default can be changed at build time with `--dart-define=GPS_INTERVAL_SECONDS=...`.
- The interval controls how often a point is saved. Positions are requested from Android every 10 s (`GPS_REQUEST_SECONDS`) so the satellite receiver stays on: with widely spaced requests Android may switch it off between them, and without mobile data the phone then often gets no position. This uses more battery.
- Distance filter 0 (`GPS_DISTANCE_FILTER_METERS`): `GpsFilter` decides what is movement and needs a second position after an arrival.
- An approved device stays approved when the approval check gets no answer (no connection, server unavailable), so tracking continues. A check that failed is repeated every minute.
- The controller drops fixes that arrive sooner than 80 % of the interval, even if the platform delivers faster.
- When the app's screen closes, the geolocator plugin stops position updates without an error. The app requests them again at once, and every minute checks for a stream that has been silent for 90 s and restarts it.
- A wake lock is held while the tracking service runs, so points are recorded with the screen off.
- Upload runs every 2 × interval (between 60 s and 10 min) while tracking, plus on Start and once on Stop.

## Upload and failure handling

1. Each accepted fix is stored with a new ULID `client_point_id`, `uploaded = 0`.
2. Upload takes the oldest waiting points (≤200), sends one `gps_points` item.
3. `processed` / `duplicate`: points marked `uploaded = 1`.
4. `rejected`: points marked `uploaded = -1` and the error is shown (they cannot succeed unchanged).
5. Network error, 5xx or `failed`: points stay waiting; connection shown as offline; next upload retries.
6. Uploaded points older than 2 days are deleted locally; the server keeps the record.

On Stop, collection ends at once and one final upload of already-recorded points is attempted. If it fails, the waiting points are uploaded only when the representative taps "Upload waiting points" or starts tracking again. Nothing new is collected while tracking is off.

## Screen

Location tab: tracking status, connection status, latitude, longitude, accuracy, last fix time, last upload time, waiting count, Start / Stop, Upload waiting points, interval chips, and a map of **today's points recorded on this phone** (shown only when points exist; OpenStreetMap tiles need a connection).

Server route history (`GET gps/route-history`, `gps.view`) is not used by the phone; only the caller's own matched geometry (`gps/my-route`) is fetched.

Invoices submitted while tracking carry the latest fix if it is less than 5 minutes old.

## Business approvals required before production

- Written employee notice and consent for location tracking (also flagged in the backend's `OFFLINE_SYNC_DESIGN.md`).
- Policy on when tracking must be on (working hours, routes), and whether a representative may stop it.
- Retention period: the backend purges after `ERP_GPS_RETENTION_DAYS` (default 365). The business should confirm this value.
- Who may view route history (`gps.view`).
- OpenStreetMap's public tile server is for light use; production should use a tile provider under contract.

## Route quality: filtering, direction, road matching

### On-phone filtering (`domain/gps_filter.dart`)
Every fix passes `GpsFilter` before it is queued. The last accepted point is the reference.

| Rule | Default |
|---|---|
| Invalid coordinates, `0,0`, negative accuracy | rejected |
| Accuracy worse than | 100 m rejected |
| Timestamp not after the reference | rejected |
| Implied speed above 60 m/s (and > 60 m away) | rejected as a jump |
| Within `max(35 m, accuracy)` capped at 60 m | stationary: not saved, not uploaded |
| Outside that radius | needs 2 consecutive agreeing fixes; a fix with accuracy <= 25 m and speed >= 2 m/s counts at once |

Tracking never pauses while stationary. Stationary and rejected fixes only update the on-screen "last fix"; the in-memory counters (`GpsFilter.counters`) are not persisted. After an app restart the first fix is always accepted. No stationary heartbeat is sent: it would need a server field to avoid looking like movement.

### Direction (`domain/heading_estimator.dart`)
Course over ground from the device when speed >= 1 m/s, otherwise bearing between positions at least `max(15 m, accuracy)` apart. Fixes worse than 50 m never change it. Smoothing takes the shortest way round 0/360. Compass heading is not used. No heading means no arrow; a stationary phone keeps its last heading and the marker is dimmed.

### Road matching (backend, separate from sync)
`php artisan erp:gps-match-routes` (scheduled every 5 minutes) builds derived geometry in `gps_route_matches`; `gps_locations` is never changed.

- Provider is configured by `ERP_GPS_MATCH_PROVIDER` (`none` default, or `osrm`) and `ERP_GPS_MATCH_URL`. **Use a self-hosted OSRM** with a Sri Lanka OpenStreetMap extract; do not point production at the public demo server.
- Data sent to the provider: coordinates, timestamps and accuracy of one stretch (<= 100 points). Nothing identifies the representative. A self-hosted server stores nothing.
- Stretches split at gaps > 10 min or 100 points. Open stretches wait 10 min after the last point. A stretch is matched once and cached; late-uploaded points inside it cause that stretch only to be rematched.
- Confidence below 0.5 or fewer than 70% of points placed on a road: stored as `unmatched` with a reason and no geometry. Viewers draw raw points there.
- Consecutive points that no match covers (tracking gaps, sparse points) get an estimated road route in `gps_route_links`, returned as `matched_route.links`. The ERP map draws them; the phone ignores them.
- If the provider is down, nothing is written and the next run retries. Sync, invoices and tracking are unaffected.
- `GET gps/history` (ERP, `gps.view`) now returns `matched_route`; `GET gps/my-route?date=` (`mobile.sync`) returns the caller's own only. The phone shows the raw route when it cannot fetch it.

### Map tiles
`--dart-define=MAP_TILE_URL=...` replaces the default public OpenStreetMap tile server, which is for light use only. Use a contracted tile provider in production and keep the attribution.

### Additions
- **Restart:** the last saved point (if under 6 h old) seeds the stationary filter, so restarting the app is not read as movement.
- **Diagnostics:** daily counts of stationary and unreliable fixes are kept in shared preferences (counts only, no coordinates, written every 20 events and on Stop) and shown on the Location screen.
- **Status card:** tracking active/inactive, GPS signal (good <= 25 m, fair <= 50 m, poor; no signal after 3 intervals or 3 min), moving/stationary, last update, last successful upload, pending count.
- **Matched route offline:** the last matched route fetched for today is kept on the phone and shown when the server cannot be reached. If no direction is known, the arrow uses the direction of the nearest matched road (within 30 m); device or position-based heading always wins.
- **Server:** points stamped more than 10 minutes in the future are ignored at ingestion (a phone clock running ahead cannot corrupt history). OSRM set-up: `docs/deployment/OSRM_SETUP.md` (in the repo root `docs/`).
