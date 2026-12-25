# Rasamuthu ERP Mobile

Android app for Rasamuthu ERP sales representatives (CodePlay Studios). It is a client of the existing Laravel ERP API; all pricing, tax, credit, stock and accounting rules stay on the server.

Prototype for client demonstration and testing. Not for production use yet.

## What it does

- Sign in with ERP credentials, device registration and approval status
- Dashboard with figures from the server
- Assigned customers: search, details, balance, credit check, outstanding and previous invoices
- Product catalogue: search, categories, server price, eligibility, stock by warehouse
- Sales invoices: create, server price and discount checks, submit through mobile sync (created and posted by the server, exactly once), history and invoice preview
- GPS tracking with visible notification, local queue and safe upload
- Collections: shown as unavailable; the backend lacks the required APIs

See `docs/MOBILE_IMPLEMENTATION_REPORT.md` for the exact status of each feature.

## Requirements

- Flutter 3.41.x (stable), Dart 3.11
- Android SDK 36, JDK 17+
- The Laravel backend running and reachable from the phone or emulator

## Configure the backend URL

The URL is set at build time. Nothing is hard-coded.

| Target | Command |
|---|---|
| Android emulator, backend on the same PC | `flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8000/api/v1` |
| Physical phone on the same Wi-Fi | `flutter run --dart-define=API_BASE_URL=http://192.168.1.20:8000/api/v1` (use the PC's LAN IP) |
| Staging | `flutter run --dart-define=API_BASE_URL=https://staging.example.lk/api/v1` |

For the emulator and a phone, start Laravel so it listens beyond localhost:

```
cd D:\React\Rasamuthu\backend
php artisan serve --host=0.0.0.0 --port=8000
```

Allow port 8000 through the Windows firewall for the phone case.

Plain HTTP works in **debug builds only** (`android/app/src/debug/AndroidManifest.xml`). Release builds require HTTPS; use HTTPS for staging and production.

Optional build values: `GPS_INTERVAL_SECONDS` (default 60), `GPS_REQUEST_SECONDS` (default 10), `GPS_DISTANCE_FILTER_METERS` (default 0).

## Backend setup for a demo (development or demo database only)

1. A user with the `sales_representative` role, linked to a sales representative record (`sales_representatives.user_id`).
2. Sign in on the phone once. The app registers the device and shows its **device id**.
3. An administrator approves it and assigns the representative:
   `POST /api/v1/mobile/devices/{device_id}/approve` with `{"sales_representative_id": <integer id>}` (needs `mobile.devices.manage`).
4. Customers assigned to that representative, prices on the price list, approved tax rates, stock in a sellable warehouse, and an open accounting period.

Never point a test build at production business data.

## Build a debug APK

```
flutter build apk --debug --dart-define=API_BASE_URL=http://10.0.2.2:8000/api/v1
```

Output: `build/app/outputs/flutter-apk/app-debug.apk`. Install with `adb install -r build/app/outputs/flutter-apk/app-debug.apk`.

The URL is compiled into the APK, so build again with another `API_BASE_URL` for a phone on Wi-Fi or for staging.

## Tests

```
flutter analyze
flutter test
```

Tests use mocked HTTP responses (`test/support/fake_api.dart`) and a temporary SQLite file. The app itself never uses mock data.

## Documentation

| File | Content |
|---|---|
| `docs/MOBILE_BACKEND_API_AUDIT.md` | Every backend endpoint used, permissions, payloads, gaps |
| `docs/MOBILE_ARCHITECTURE.md` | Structure, session, API client, persistence |
| `docs/INVOICE_WORKFLOW.md` | Invoice steps, payload, exactly-once rules |
| `docs/GPS_TRACKING_DESIGN.md` | Permissions, sampling, upload, privacy approvals |
| `docs/TESTING_REPORT.md` | What was tested and what was not |
| `docs/LOCAL_DEMO_SETUP.md` | Local demo backend (PHP 8.4, MySQL 8.4, demo data) used for live testing |
| `docs/MOBILE_IMPLEMENTATION_REPORT.md` | Final status |
