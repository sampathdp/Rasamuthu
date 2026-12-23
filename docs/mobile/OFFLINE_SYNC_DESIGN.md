# Offline Mobile Sync Design

Sales representatives work offline on routes. The mobile app (separate Flutter project) records invoices, receipts, expenses and GPS points locally and sends them when connectivity returns. The backend guarantees each offline transaction is applied **at most once** and that a retry is always safe.

## Device trust

1. The representative signs in (`POST /api/v1/auth/login`, optional `device_identifier`) and registers the device: `POST /api/v1/mobile/devices` gives status `pending`.
2. A manager approves it (`POST /api/v1/mobile/devices/{id}/approve`) and optionally assigns a sales representative (`device_assignments`, time-bounded).
3. Every sync request must carry `X-Device-Id`. The device must be `active` (otherwise `403 DEVICE_NOT_ACTIVE`). When it is assigned to a representative linked to a user, **only that user** may sync through it (`403 DEVICE_NOT_ASSIGNED_TO_USER`).
4. Blocking a device (`…/block`) deletes its tokens immediately.

## Protocol

`POST /api/v1/mobile/sync` (throttled per device: 60 requests/min)

```json
{
  "batch_id": "01JF...ULID",
  "app_version": "1.0.0",
  "items": [
    {
      "client_transaction_id": "01JF...ULID",
      "type": "customer | sales_invoice | sales_return | customer_receipt | expense | gps_points",
      "client_created_at": "2026-12-05T08:15:00+05:30",
      "payload": { "...": "type-specific, references by ULID / codes" }
    }
  ]
}
```

- Up to `ERP_SYNC_MAX_BATCH_ITEMS` (200) items per batch. `client_transaction_id` values must be distinct within a batch.
- Payloads reference master data by **ULID** (customers, products, warehouses, invoices) and units by **code**, never by server integer ids.

### Customers added offline

A `customer` item creates a customer with its credit terms (`credit`) and opening balance (`opening_balance`), all or nothing. The phone chooses the customer's public ULID (`payload.id`), so invoices, returns and collections made before the customer is synchronised already reference it. The server assigns the code. The app sends the customer first and holds its documents back until the customer is confirmed. A refused customer is corrected on the phone and sent again with the same `payload.id` and a new `client_transaction_id`.

Response: one acknowledgement per item, in order:

```json
{ "data": { "batch_id": "…", "status": "completed | partially_failed | failed",
  "results": [ { "client_transaction_id": "…", "status": "processed", "server_entity_type": "sales_invoice",
                 "server_reference": "INV-2026-000042", "server_id": "01JF…" } ] } }
```

| Item status | Meaning | Client action |
|---|---|---|
| `processed` | Applied now | Mark synced |
| `duplicate` | Already applied earlier (same id, same payload) | Mark synced |
| `rejected` | Permanently invalid: validation, business rule (`INSUFFICIENT_STOCK`, `CREDIT_LIMIT_EXCEEDED` …), or `CLIENT_ID_CONFLICT` (same id reused with different data) | Show the error to the user; do not retry unchanged |
| `failed` | Unexpected server error | Retry later with the same id |

## Server rules

- **Exactly once.** `sync_transactions.client_transaction_id` is UNIQUE. Each item is applied in its own DB transaction that locks its `sync_transactions` row, runs the handler and marks it processed, so a crash can never leave a document without its acknowledgement or the reverse. Documents also store `client_reference = client_transaction_id` (UNIQUE), a second guard.
- **Payload integrity.** A SHA-256 hash of the payload is stored. Re-sending an id with a different payload is rejected (`CLIENT_ID_CONFLICT`).
- **Isolation.** One bad item never blocks the others. Every failure is recorded in `sync_errors` with attempt number and details.
- **Server-side truth.** Prices, discounts limits, tax, totals, cost, credit limits and stock are computed by the same services the web uses. Client prices are ignored for mobile invoices (tested). The representative comes from the device assignment, not from the payload.
- **Business dates.** The invoice date comes from the device (`invoice_date`), but posting still requires an open accounting period, so late syncs into closed periods are rejected.

## Tested scenarios (`MobileSyncTest`, `ConcurrencyTest`)

- An offline invoice posts once, with server pricing; client `unit_price` is ignored.
- A retry in the same or a new batch returns `duplicate` and posts nothing new.
- Reusing an id with different data is rejected.
- A mixed batch: one insufficient-stock rejection, one success, one validation failure; no partial documents.
- Unapproved devices and other users' tokens are refused.
- GPS points are idempotent per device point id.
- **The same transaction synced by 5 parallel processes produces exactly one invoice.**

## GPS

`gps_points` items carry up to `ERP_SYNC_MAX_GPS_POINTS` points each (latitude/longitude range-checked, accuracy, speed, heading, event type, recorded time). They are inserted with INSERT IGNORE on (device, client point id). Route history: `GET /api/v1/gps/route-history?sales_representative_id=&date=`, for one business day in Asia/Colombo. Retention: `ERP_GPS_RETENTION_DAYS` (default 365), purged daily. **Location tracking of employees requires a privacy notice and consent process from the company.**

## Planned

- Queue-based processing for large batches, with a status endpoint already available (`GET /api/v1/mobile/sync/{batch}`).
- Master-data download endpoints (customers per route, products, prices, stock in the vehicle) with delta tokens.
- Daily sales session open/close workflow (the table exists).
