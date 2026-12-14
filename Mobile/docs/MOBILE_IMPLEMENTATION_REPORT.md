# Mobile Implementation Report – Rasamuthu ERP Sales Representative App

Prepared by CodePlay Studios · 2026-12-12

Status labels used in this report:
- **Tested live**: exercised on the Android emulator against the real Laravel backend with a local, isolated demo database, and also covered by automated tests that use mock HTTP responses.
- **Tested (mocks)**: covered by automated tests only.
- **UI only**: a screen exists, but no business behaviour is behind it.
- **Blocked by backend**: needs a backend endpoint or permission that does not exist yet (see `MOBILE_BACKEND_API_AUDIT.md`).
- **Planned**: designed but not built.

Live testing was done on 2026-12-12 against a local demo backend (`LOCAL_DEMO_SETUP.md`, `TESTING_REPORT.md` section 6). Nothing has been tested on a physical phone or against staging or production.

## 1. Flutter version
Flutter 3.41.4 stable, Dart 3.11.1. Main packages: Riverpod 2.6, go_router 17, Dio 5, flutter_secure_storage 11, sqflite, geolocator 14, permission_handler 12.0.1, flutter_map 8.4.

## 2. Modules

| Module | Status |
|---|---|
| Authentication (login, token restore, logout, 401 handling) | Tested live |
| Device registration and approval gate (pending/blocked/view-only) | Tested live (pending, approval). Blocked and view-only modes: mocks only. |
| Dashboard (today's sales count/total, assigned customers, outstanding) | Tested live. Values come only from the API; today's collections show "Not available". |
| Customers (list, search, detail, balance, credit check, outstanding invoices) | Tested live |
| Products (search, categories, detail, price, eligibility, stock per warehouse) | Tested live |
| Sales invoice creation (draft, server checks, submit through the sync outbox) | Tested live |
| Invoice history and detail (server totals, tax lines, copy as text) | Tested live (copy as text: mocks only) |
| GPS tracking (consent, foreground service, local queue, batch upload, today's map) | Tested live on the emulator. Not yet on a physical phone. |
| Collections / receipts | UI only. Blocked by backend (G9–G11). |
| Offline master-data cache / delta sync | Planned. Blocked by backend (G13). |
| Profile / More (device info, connection test, permissions, sign-out) | Sign-out tested live (token revoked on the server); the rest is untested |

## 3. API endpoints integrated
All paths are relative to `API_BASE_URL` (`…/api/v1`). Each one is an existing route in `routes/api.php`.

- `POST auth/login`, `GET auth/me`, `POST auth/logout`
- `POST mobile/devices`, `POST mobile/sync` (types `sales_invoice`, `gps_points`)
- `GET master-data/customers`, `GET master-data/customers/{id}`, `GET master-data/customers/{id}/transactions`
- `GET commercial/customers/{id}/credit-check`, `GET commercial/products/{id}/eligibility`
- `GET master-data/products`, `GET master-data/products/{id}`, `GET master-data/product-categories`, `GET master-data/warehouses`
- `GET inventory/balances`
- `GET pricing/price-lookup`, `POST pricing/discount-check`
- `POST tax/calculate`. This is used only if the user has `tax.view`; the sales rep role does not, so reps see tax only on the posted invoice.
- `GET sales/invoices`, `GET sales/invoices/{id}`

## 4. Features blocked by missing backend endpoints
Full details and proposed contracts are in `MOBILE_BACKEND_API_AUDIT.md`, section "Gaps".

- G1: `auth/me` has no sales representative profile.
- G2/G3/G4: no device list, device approval needs an integer representative id, and there is no web screen for approval.
- G5: no receivables or ageing endpoint scoped to the rep. The outstanding figure is the sum of unpaid invoices from the invoice list.
- G6: no "my vehicle warehouse" endpoint. The rep chooses from the sellable warehouses.
- G7: no tax preview for reps.
- G9/G10/G11: no payment-method or cash/bank-account lookup, no receipts list, and no deposit-slip upload. **Collections are blocked.**
- G12: reps cannot read their own route history from the server. The map shows points stored on the device only.
- G13: no master-data delta download, so there is no offline catalogue.
- G14: no dashboard or collections summary endpoint.

Security observations reported to the backend team, with no backend change made:
- Invoice `show` is not row-scoped. **IDOR confirmed live**: a second rep could read the first rep's invoice by id.
- Cost fields (`standard_cost`, `average_unit_cost`, `total_value`) are exposed to the sales rep role (confirmed live). The app never displays them.
- G15: a `duplicate` sync acknowledgement has no `server_id`; the app handles it. G16: there is no API or command to create the company record. See audit section 6.

## 5. Authentication and device approval
- Sanctum bearer token. The token and its expiry are stored in `flutter_secure_storage` (Android Keystore). The password is never stored.
- On start, the app restores the session through `auth/me`. A token that has expired locally is thrown away, and any 401 signs the user out.
- On first login the device is registered (`mobile/devices`) with a stable `android-<ULID>` identifier. Until an administrator approves it, the user sees a gate screen with the device id to copy, a "check again" button, and an optional view-only mode. Invoices and GPS uploads require an active device.

## 6. GPS tracking behaviour
- Tracking starts only when the user presses Start, after an explanation screen and the Android permission prompt. It never starts silently.
- It runs as a foreground service with a permanent notification, "Rasamuthu ERP: location tracking on". `ACCESS_BACKGROUND_LOCATION` is not requested.
- The default interval is 60 s (adjustable from 15 to 900 s), with a 25 m distance filter. Points are saved to SQLite first and uploaded in batches of 200 as `gps_points` through `mobile/sync`. Each point has a ULID, so a re-upload is idempotent on the server.
- Tracking stops when the user presses Stop or signs out. Failed uploads stay queued for the next attempt.
- The map shows only points stored on the device for today (see G12). No route history is invented.
- Location comes from Android's LocationManager (`forceLocationManager`), so tracking does not depend on Google Play Services or the "Google Location Accuracy" setting (found in live testing). If the location stream fails, it is resumed automatically every 15 s while tracking is on.
- Live result: 5 simulated route points were recorded at a 30 s interval and stored by the server in `gps_locations` for REP001. Stop removed the foreground notification.

## 7. Invoice creation test results
- Automated, with mocks: 7 draft tests and 9 outbox tests pass. These cover price from the server, quantity, discount and credit blocks, the stock warning, a payload without prices, double-tap protection, retries reusing the same id and bytes, `duplicate` counting as confirmed, and rejected invoices not being retried.
- The app submits through `mobile/sync` (`sales_invoice`), which creates and posts the invoice on the server. The app does not use `POST sales/invoices`, because the rep cannot post or cancel drafts, and using both paths could create duplicate invoices.
- **Live (local demo backend):** INV-2026-000001 (credit, 5% discount, standard-rated plus exempt lines) was posted with the server's tax and totals. A quantity above stock was rejected by the server with nothing posted. An offline invoice was saved, then posted exactly once after reconnecting (INV-2026-000002). The discount limit, missing price and credit checks all blocked submission as expected. Two outbox bugs were found and fixed (duplicate send on double-tap Retry; a `duplicate` reply wiping the stored id).

## 8. Collections status
**Blocked by backend.** The screen says the feature is not available yet and records nothing. To build it, the app needs G9 (payment methods and cash/bank account lookup), G10 (a receipts list) and, for cheques or bank deposits, G11 (slip upload). The `customer_receipt` sync handler already exists on the server.

## 9. Offline support status
- Implemented: an exactly-once outbox for invoices and a GPS point queue, both in SQLite. Pending invoices are listed separately and are never shown as confirmed. They are retried when the app resumes or the invoice list opens.
- Not implemented: offline browsing of customers and products, or creating invoices without a connection. Prices and checks must come from the server at the time of sale, and there is no delta download (G13).

## 10. Automated test results
64 of 64 passed (4 new regression tests for the bugs found in live testing). `flutter analyze` reports 0 errors, 0 warnings and 6 style infos. See `TESTING_REPORT.md`.

## 11. Android build results
`flutter build apk --debug` succeeded with AGP 8.11.1 and Kotlin 2.2.20, after pinning `permission_handler` to 12.0.1. The APK installs and runs on a Pixel 7 API 36 emulator and was used for the full live test. No release build or signing has been done.

## 12. APK location
`D:\React\Rasamuthu\Mobile\build\app\outputs\flutter-apk\app-debug.apk`. It was built with `API_BASE_URL=http://10.0.2.2:8000/api/v1`, which is the host machine as seen from the Android emulator.

## 13. Backend configuration for testing
A ready-made local demo backend (portable PHP 8.4 and MySQL 8.4, demo data loaded through the API) is described in `LOCAL_DEMO_SETUP.md`. General steps:

1. Use a development or demo database, never production records.
2. Start the API so the emulator or phone can reach it: `php artisan serve --host=0.0.0.0 --port=8000`.
3. Create a test user with the **sales_representative** role, linked to a sales representative who has assigned customers, prices and stock.
4. Log in once from the app. The device then appears as `pending`. Approve it with the representative's integer id (G3; there is currently no UI, so use tinker or the API as an admin).
5. Rebuild for another host if needed: `flutter build apk --debug --dart-define=API_BASE_URL=http://<LAN-IP>:8000/api/v1`. Staging and production must use `https://`. Cleartext HTTP is allowed in debug builds, and in release builds only when `API_BASE_URL` itself is `http://` (see `android/app/build.gradle.kts`).

## Next steps
1. Test on a physical phone (background, Doze, real GPS) and choose a map tile provider for production.
2. The backend team builds G1, G3/G4, G5, G9–G11, and fixes the IDOR and cost exposure.
3. After that: collections module, offline catalogue, release signing.
