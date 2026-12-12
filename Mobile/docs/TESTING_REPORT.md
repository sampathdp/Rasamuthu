# Testing Report – Wellawaya ERP Mobile

Date: 2026-12-12
Flutter 3.41.4 (stable) · Dart 3.11.1 · Android SDK 36.1.0 · Windows 11 host

## 1. Summary

| Check | Result |
|---|---|
| `flutter analyze` | 0 errors, 0 warnings, 6 info lints (`use_null_aware_elements`, style only) |
| `flutter test` | **60 / 60 passed**. The suite was run 6 times in a row after the flakiness fixes and passed every time. |
| Debug APK build | Succeeded: `build/app/outputs/flutter-apk/app-debug.apk` |
| Emulator launch smoke test | Passed (Pixel 7 API 36 emulator). Details in section 4. |
| Live backend testing | **Not done.** The Laravel backend was not running on this machine, and no demo credentials or approved device were available. |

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

## 4. Emulator smoke test (Pixel 7, API 36)
- Installed `app-debug.apk` with `adb install -r`, then launched the app. The process started with no `AndroidRuntime` errors in logcat, using the Impeller (OpenGLES) renderer.
- The login screen rendered correctly.
- Tried to sign in with dummy values while the backend was down. The app showed "No connection: The server did not respond in time." and did not keep the password.

## 5. Not tested (must be done against a dev or demo backend)
- Real login, device registration, and admin approval of a device.
- Real customer, product, stock and price data, or row scoping with real assignments.
- Real invoice creation and posting through `/mobile/sync`, including the duplicate check on the server.
- Real GPS points accepted by the server; background behaviour on a physical device (Doze, OEM battery optimisation).
- Behaviour after a 7-day token expiry in real use.
- Physical-device testing of any kind.
- Release build signing (only a debug APK was built).
