# Mobile Architecture

Rasamuthu ERP Mobile is an Android app for sales representatives. It is a client of the existing Laravel API (`/api/v1`). It holds no business rules for pricing, tax, credit, stock, numbering or accounting; the server decides all of them.

## Stack

| Concern | Choice | Version |
|---|---|---|
| Framework | Flutter (stable) | 3.41.4, Dart 3.11.1 |
| State | flutter_riverpod | 2.6.1 |
| Navigation | go_router (`StatefulShellRoute` for the bottom navigation) | 17.x |
| HTTP | dio | 5.x |
| Secrets | flutter_secure_storage (Android Keystore) | 11.x |
| Local persistence | sqflite (outbox and GPS queue only) | 2.4 |
| Location | geolocator (foreground service with notification) | 14.x |
| Permissions | permission_handler (notification permission) | 12.0.1 |
| Ids | ulid (client transaction ids, batch ids, GPS point ids) | 2.2 |
| Map | flutter_map + OpenStreetMap tiles | 8.4 |

`permission_handler` is pinned to 12.x because the Android part of 13.x (`permission_handler_android` 14.1.1) does not compile with the project's Android Gradle Plugin 8.11 / Kotlin 2.2 setup.

## Folder layout

```
lib/
  main.dart                     app start, session restore, outbox retry on resume
  core/
    api/        api_client.dart (Dio, auth header, error mapping, GET-only retry), paginated.dart
    auth/       secure_store.dart (token store)
    config/     app_config.dart (dart-define values)
    device/     device_identity.dart (installation id, model, versions)
    errors/     api_exception.dart (backend error envelope, friendly messages)
    routing/    app_router.dart (redirects: splash / login / device gate / shell)
    storage/    local_db.dart (SQLite: outbox, gps_points)
    sync/       sync_client.dart (POST /mobile/sync with X-Device-Id)
    theme/      app_theme.dart (tokens taken from the web prototype)
    utils/      decimal.dart (string-based fixed point), format.dart, json.dart
    widgets/    state views, paged list, cards, chips
    providers.dart              root providers (overridden in tests)
  features/
    authentication/  data (models, repository) · application (session controller) · presentation (login, device gate)
    dashboard/       application (figures from server lists) · presentation
    customers/       data · presentation (list, detail)
    products/        data (products, warehouses, stock, price lookup, discount check, tax preview) · presentation
    invoices/        data (models, repository, outbox) · application (draft controller) · presentation (list, create, submission, detail)
    collections/     presentation (blocked-by-backend screen)
    location/        data (GPS store, platform wrapper) · application (tracking controller) · presentation
    profile/         presentation (More screen)
```

Rules kept throughout:

- Widgets never call Dio. They read providers; providers call repositories; repositories call `ApiClient`.
- Every model maps the backend resource fields named in `MOBILE_BACKEND_API_AUDIT.md`. Unknown fields are ignored.
- Money and quantities stay strings. The only arithmetic is the invoice preview (server price × quantity), done with the string-based `Dec` type, never with `double`.

## Session and routing

`SessionController` (Riverpod `Notifier`) owns the lifecycle:

1. Start-up: read the token from secure storage. A token past its stored `expires_at` is deleted without a request. Otherwise `GET auth/me`.
2. Login: `POST auth/login` with `device_name` and `device_identifier`, save `access_token` and `expires_at`, then `POST mobile/devices` to learn the approval status.
3. Any 401 from any request calls `handleUnauthenticated()`: token removed, login screen shown with a "session ended" notice.
4. Logout: `POST auth/logout`, then the token is removed locally even when offline.

`GoRouter.redirect` sends the user to `/splash`, `/login`, `/device` (device gate) or the shell, based on that state. The device gate offers a view-only mode; submission and tracking stay disabled until the device is `active`.

Permissions from `auth/me` drive the UI (`SessionState.can`). The app never assumes a permission the server did not return.

## API client

- Base URL from `--dart-define=API_BASE_URL=...`; no URL is compiled in by default.
- Timeouts: connect 15 s, send/receive 45 s.
- Headers: `Accept: application/json`, `Authorization: Bearer <token>`.
- Errors: every non-2xx is parsed from the backend envelope into `ApiException(kind, code, message, details, requestId)`. Screens switch on `code`.
- Retry: GET requests are retried once on a network failure. Writes are never retried by the client. Financial writes use mobile sync ids instead (see `INVOICE_WORKFLOW.md`).
- Logging: debug builds print `METHOD path -> status`. Headers, tokens and bodies are never logged.

## Local persistence

SQLite is used only where losing data would be wrong:

| Table | Purpose | Removed when |
|---|---|---|
| `outbox` | Invoices sent through mobile sync: id, exact payload JSON, status, server reference | Rejected: by the user. Synced: after 7 days |
| `gps_points` | Points recorded while tracking | Uploaded points older than 2 days |

Customers and products are not cached offline in this release (see "Offline" below).

## Offline status

This release is online-first:

- Lists and details need a connection; failures show an error state with retry.
- Invoices and GPS points survive network loss through the outbox and the GPS queue, and are re-sent safely.
- There is no offline catalogue, because the backend has no master-data download or delta endpoints yet (audit gap G13). The outbox and sync client are the base for a later offline release.

## Design

Colours come from the web prototype tokens in `frontend/src/app/globals.css` (OKLCH hue 250–262, accent blue, navy sidebar), converted to sRGB in `AppTheme`. Cards with 1 px borders, 14 px radius, tabular figures for money, 48–52 px touch targets, and one bottom navigation: Home, Customers, Invoices, Location, More.
