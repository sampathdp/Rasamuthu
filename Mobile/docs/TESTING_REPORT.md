# Testing Report – Wellawaya ERP Mobile

Date: 2026-12-12
Flutter 3.41.4 (stable) · Dart 3.11.1 · Android SDK 36.1.0 · Windows 11 host

## 1. Summary

| Check | Result |
|---|---|
| `flutter analyze` | 0 errors, 0 warnings, 6 info lints (`use_null_aware_elements`, style only) |
| `flutter test` | **64 / 64 passed**: the original 60, plus 4 regression tests for bugs found in live testing |
| Debug APK build | Succeeded: `build/app/outputs/flutter-apk/app-debug.apk` |
| Emulator launch smoke test | Passed (Pixel 7 API 36 emulator). Details in section 4. |
| Live backend testing | **Done** on the emulator against the real Laravel backend with a local, isolated MySQL 8.4 demo database. Details in section 6; setup in `LOCAL_DEMO_SETUP.md`. |

All automated tests use mock HTTP responses (`test/support/fake_api.dart`, a Dio `HttpClientAdapter`) and a temporary SQLite database (`sqflite_common_ffi`). The real application build contains no mock or fake responses.

## 2. Automated tests

### 2.1 Core (`test/core`)
- `api_client_test.dart`
  - Adds the bearer token and `Accept` header, and unwraps the `data` envelope.
  - Sends the login request without a token.
  - A 401 response calls the unauthenticated handler.
  - A 403 response is a "forbidden" failure and does not end the session.
  - Maps business-rule errors to `ApiException` with their `code` and `details`.
  - Exposes field messages from validation errors.
  - Retries a GET once after a network failure.
  - **Never retries a POST automatically.**
  - Drops null and empty query values, and sends booleans as 1/0.
- `decimal_format_test.dart`: fixed-point `Dec` arithmetic and rounding, rejection of invalid input, and the money, quantity and date formatters.

### 2.2 Authentication and session (`test/features/session_test.dart`)
- Login stores the token in secure storage, **never stores the password**, and registers the device.
- A stored token is restored through `auth/me` when the app starts again.
- A locally expired token is thrown away without calling the server.
- A token revoked on the server (401) ends the session and shows a notice.
- Any 401 during normal use signs the user out.
- Wrong credentials show `INVALID_CREDENTIALS` and the user stays signed out.
- Logout revokes the token on the server and removes it locally. It still clears the local token when offline.
- A user without `mobile.sync` is not registered as a device.

### 2.3 Repositories (`test/features/repositories_test.dart`)
- Customers: the list sends search and paging and parses the resource and `meta`; detail, transaction summary and credit check load correctly; a customer that belongs to another representative returns 404 (the backend enforces the scope).
- Products and pricing: search sends the query and ignores cost fields; prices come from the backend pricing service; a missing price is reported as not found and **is never replaced with a made-up value**; `PRICE_AMBIGUOUS` is shown to the user; stock balance loads per warehouse.
- Invoices: the history list parses the server's totals and statuses; `all()` reads every page.

### 2.4 Invoice draft (`test/features/invoice_draft_test.dart`)
- The price comes from the backend; preview totals use the server price × quantity.
- An invalid quantity or a missing price blocks submission.
- A discount over the configured limit (server discount check) blocks submission.
- A credit sale is blocked for a customer without credit (server credit check).
- Low stock shows a warning, but the server makes the final decision.
- The payload matches the `sales_invoice` sync contract and **carries no prices**.
- **Tapping submit twice sends only one invoice.**

### 2.5 Invoice outbox, exactly-once (`test/features/invoice_outbox_test.dart`)
- Submission sends the `X-Device-Id` header and one `sales_invoice` item. A `processed` result marks the invoice as synced.
- After a network failure the invoice stays pending. A retry resends the **same `client_transaction_id` and the same payload bytes**, and a `duplicate` result counts as confirmed.
- A server `failed` result stays pending so it can be retried safely.
- A device that is not approved (403) keeps the invoice pending.
- Rejected invoices are not retried, and the backend error is shown.
- Pending invoices cannot be discarded; rejected ones can.

### 2.6 GPS tracking (`test/features/tracking_test.dart`)
- If permission is denied, tracking does not start and nothing is collected.
- "Permanently denied" and "location services disabled" each have their own message.
- Permission is requested after the explanation, then tracking starts.
- A device that is not approved cannot start tracking.
- Location fixes are stored, follow the configured interval, and are uploaded as `gps_points`.
- After a network failure the points are kept for the next upload.
- Signing out stops tracking.

### 2.7 Widgets (`test/widgets`)
- The login screen warns when no server URL is configured, and sends nothing.
- The collections screen says the feature is unavailable and records nothing.
- The invoice document shows the server's totals and tax breakdown.
- The invoice text for sharing contains the invoice number and total.
- The session state exposes permission checks.

### 2.8 Required test scenarios from the brief

| Scenario | Covered by |
|---|---|
| Successful login / invalid login | session_test (mocked) |
| Token persistence / logout | session_test (mocked) |
| Unauthorized access | session_test, api_client_test |
| Customer list loading | repositories_test |
| Product search / stock loading | repositories_test |
| Invoice validation / submission | invoice_draft_test, invoice_outbox_test |
| Duplicate submission protection | invoice_draft_test (double tap), invoice_outbox_test (retry reuses the id) |
| GPS permission denied | tracking_test |
| GPS upload | tracking_test |
| Network failure | api_client_test, invoice_outbox_test, tracking_test, emulator smoke test |
| API validation errors | api_client_test |

## 3. Bugs found and fixed during testing
1. **Tracking state reverted after stop()**: the code `state = state.copyWith(x: await …)` read the state before the `await`, so a `stop()` that ran during the await was undone. Fixed in `_init`, `_onFix` and `refreshAccess`. The test "signing out stops tracking" found this.
2. **Flaky tracking test**: the first upload, started by `start()`, raced with new location fixes. Fixed with condition-based waiting (`waitFor`) instead of fixed sleeps.
3. **APK build failure**: `permission_handler_android` 14.x does not build with AGP 8.11. Pinned `permission_handler` to `^12.0.1`.
4. **Double tap on Retry sent two sync requests** (found live). `InvoiceOutbox.send` had no in-flight guard, so two taps, or a tap racing the automatic resume retry, each sent the invoice. The server's idempotency stopped a second invoice (only one INV-2026-000002 exists), but the second reply then wiped the stored id. Fix: one request per entry at a time; extra callers wait for the same request. Test: "a double tap on Retry sends one request".
5. **A `duplicate` acknowledgement wiped the stored invoice id** (found live). The backend's duplicate answer has no `server_id` (gap G15). Fix: a known id or invoice number is never overwritten with null; when only the number is known, the submission screen loads the invoice with `findByNumber`. Tests: "a later duplicate acknowledgement keeps the server id…" and "a duplicate-only confirmation keeps the invoice number…". The test fixture also used to send `server_id` with duplicates; it now matches the real backend.
6. **Tracking stayed "on" but stopped for good after a location error** (found live). The platform stream ends after an error such as "location service disabled". Fix: while tracking is on, the stream is resumed automatically every 15 s, and the error clears with the next fix. Test: "a location stream error does not end tracking…".
7. **No location fixes when the Google Play Services fused provider is unhappy** (found live). With "Google Location Accuracy" off, geolocator's fused path reported "location service disabled" even though location was on. Phones without Play Services would behave the same. Fix: `forceLocationManager: true`, which uses Android's own LocationManager and GPS provider. Afterwards fixes arrived and were uploaded.
8. **Deadlock introduced while fixing 4**, caught by the test suite before release: `whenComplete(() => _inFlight.remove(id))` returned the removed future, so the future waited for itself. Fixed with a block body and a comment.

## 4. Emulator smoke test (Pixel 7, API 36)
- Installed `app-debug.apk` with `adb install -r`, then launched the app. The process started with no `AndroidRuntime` errors in logcat, using the Impeller (OpenGLES) renderer.
- The login screen rendered correctly.
- Tried to sign in with dummy values while the backend was down. The app showed "No connection: The server did not respond in time." and did not keep the password.

## 5. Still not tested
- A physical phone: background behaviour under Doze and OEM battery optimisation, real GPS, real mobile data.
- Behaviour after the 7-day token expiry in real use (covered by mocked tests only).
- Map tiles: on this PC the emulator's HTTPS connections to `tile.openstreetmap.org` failed with `CERTIFICATE_VERIFY_FAILED`. Something on the host (probably antivirus or proxy HTTPS inspection) appears to replace the certificate. The route line itself draws. For production, use a tile provider that allows commercial app traffic; the OSM public tile policy does not cover it.
- Release build signing (only a debug APK was built).

## 6. Live test against the real backend (local demo database)

Environment: the Laravel backend served by PHP 8.4 (`artisan serve` on 127.0.0.1:8000) with MySQL 8.4.10. The app ran on a Pixel 7 API 36 emulator with `API_BASE_URL=http://10.0.2.2:8000/api/v1`. Demo data was created through the admin API (see `LOCAL_DEMO_SETUP.md`). The app was driven through the Android accessibility tree, and results were checked in the UI, the server log and the database.

| # | Scenario | Result |
|---|---|---|
| 1 | Sign in as `demo_rep` | Pass. `auth/login` returned 200, then device registration `mobile/devices` returned 201 with status `pending`. |
| 2 | Device approval gate | Pass. "Waiting for approval" showed the device id. After admin approval (`POST mobile/devices/{id}/approve`), "Check approval again" opened the dashboard. |
| 3 | Dashboard | Pass. Showed 5 assigned customers and zero sales. After the invoices: today's sales LKR 7,214.68, 2 invoices, outstanding LKR 7,214.68, all matching the server. Collections show "Not available". |
| 4 | Customer list (row scope) | Pass. The rep saw only their own 5 customers. Through the API, `demo_rep2` saw only C-2001/C-2002 and got 404 for a REP001 customer. |
| 5 | Product list, categories, price | Pass. 7 products with category chips. The price LKR 450.00 / PKT came from `pricing/price-lookup`. |
| 6 | Credit check | Pass. "Allowed: limit 150,000, outstanding 0" for C-1001. C-1004 is shown as "credit not allowed". |
| 7 | Discount over limit | Pass. 15% showed "Discount exceeds the allowed limit (max 10%)" from `pricing/discount-check`, and submission was blocked. 5% showed "within limit". |
| 8 | Product without price | Pass. `RM-CUR-100`: "No selling price is configured for this product", submission blocked, no price invented. |
| 9 | Quantity above stock | Pass. Warning "Only 5 PKT in stock", and the server decides. On submission the server rejected it: "Insufficient stock of RM-KOK-250 in WLW-FG: available 5.0000, requested 10.0000". Nothing was posted. The phone showed "Rejected by the server" and let the rep remove the entry. |
| 10 | Valid credit invoice | Pass. **INV-2026-000001** was posted. The app showed the server's figures: net 6,025.00, VAT 769.50 + SSCL 106.88 on the standard-rated line, none on the exempt line, total 6,901.38, due date 11 Jan 2027 (30 credit days). |
| 11 | Leave the draft | Pass. The "Discard this invoice?" dialog appeared; "Keep editing" kept the lines. |
| 12 | Offline submission | Pass. With airplane mode on, a cash invoice was saved as "Not confirmed yet" with a safe Retry. |
| 13 | Retry after reconnect (double tap) | Pass on the server: exactly one **INV-2026-000002**. Found bugs 4 and 5 above, which are now fixed and covered by tests. |
| 14 | Stock after sales | Pass. Tea 200 to 190, Kokis 5 to 0, Biscuits 300 to 299 (`inventory/balances`). |
| 15 | Invoice list and detail | Pass. Both invoices are listed with server status; the detail shows the tax breakdown. |
| 16 | GPS: permission flow | Pass. Explanation sheet, then the Android "While using the app" prompt, then the notification permission prompt. |
| 17 | GPS: location services issue | Found bugs 6 and 7 above; fixed. |
| 18 | GPS: tracking and upload | Pass. 5 simulated route points were recorded at the 30 s interval and uploaded through `mobile/sync`. The server stored all 5 in `gps_locations` for REP001 (UTC times, accuracy 5 m). The map shows the route recorded on the phone. |
| 19 | GPS: stop | Pass. Tracking off; the foreground notification is gone and the service is no longer in the foreground. |
| 20 | Sign out | Pass. Back at the login screen; the rep's Sanctum token count on the server went from 1 to 0. |
| 21 | Security check: invoice by id | **Backend issue confirmed.** `demo_rep2` got HTTP 200 for REP001's invoice through `GET sales/invoices/{id}` (IDOR). |
