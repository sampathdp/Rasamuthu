# Architecture

## Context

The ERP serves one Sri Lankan company that manufactures food products (for example, Sambol made in 25 kg batches and packed into 7 g packets) and distributes them through route sales representatives working from vehicles. Three kinds of client will use the backend:

- a web back office (Next.js, separate project, not part of this deliverable);
- an offline-first mobile application for sales representatives (Flutter, separate project);
- scheduled and queued jobs inside the backend.

This repository delivers the **backend, database and API foundation only**.

## Technology

| Concern | Choice | Notes |
|---|---|---|
| Framework | Laravel 13 (PHP ≥ 8.3, developed on 8.5) | |
| Database | MySQL 8.4 LTS, InnoDB, utf8mb4_0900_ai_ci | Connection time zone forced to UTC |
| Cache / queue / locks | Redis 7 (predis client) | Tests use array cache and sync queue |
| Authentication | Laravel Sanctum bearer tokens | Expire after `SANCTUM_TOKEN_EXPIRATION` minutes (default 7 days) |
| API documentation | dedoc/scramble (OpenAPI 3.1) | Exported to `docs/api/openapi.json` |
| Decimal maths | brick/math `BigDecimal` | No floating point is used for money, quantity or cost |
| Static analysis | Larastan level 5 | 0 errors |
| Formatting | Laravel Pint | |

## Style: modular monolith

One deployable Laravel application. Business capabilities live in `app/Modules/<Module>` (see [MODULE_ARCHITECTURE.md](MODULE_ARCHITECTURE.md) and [ADR-0001](ADR/0001-modular-monolith.md)). Modules talk to each other through **services**, never through each other's controllers. Each financial rule has exactly one implementation:

- `JournalPostingService` is the only writer of `journal_entries` and `journal_entry_lines`.
- `InventoryLedgerService` is the only writer of `stock_movements` and the stock projections.
- `DocumentNumberService` is the only allocator of document numbers.
- `TaxCalculator` is the only place tax is computed; `TaxRecorder` is the only writer of the tax register.
- `CustomerLedgerService` is the only writer of the receivables sub-ledger.

## Request lifecycle

```
HTTP request
  → AssignRequestId (X-Request-Id, echoed in every response and log line)
  → auth:sanctum → throttle → can:<permission> (Gate)
  → idempotent (optional Idempotency-Key replay)
  → Controller (validation via FormRequest / validate())
  → Module service (DB transaction, row locks, business rules)
  → Resource → ApiResponse envelope
  → LogApiRequest (structured JSON line in storage/logs/api.log, no bodies)
```

Errors from anywhere are rendered by `bootstrap/app.php` into one envelope: `{message, error: {code, details}, request_id}`. See [API_STANDARDS.md](../api/API_STANDARDS.md).

## Data integrity layers

Integrity is enforced in depth, so one bug cannot silently corrupt the books:

1. **Validation** (FormRequest rules): shape and ranges.
2. **Service rules** (`BusinessRuleException` with a machine-readable code): balance, period open, credit limit, stock availability, document state.
3. **Row locks** (`SELECT … FOR UPDATE` in deterministic order): concurrent postings serialise per document, customer, stock bucket and number sequence.
4. **Database constraints**: foreign keys (RESTRICT), unique keys (one journal per business event, one stock posting per source line, one sync per client ULID), CHECK constraints.
5. **Database triggers**: posted journals cannot be updated or deleted, an entry cannot become `posted` unless balanced, and the ledger tables (`stock_movements`, `audit_logs`, `customer_ledger_entries`, `supplier_ledger_entries`, `tax_transactions`) are append-only.
6. **Reconciliation**: `erp:inventory-reconcile` (daily at 01:30 Asia/Colombo) compares stock projections with the ledger and inventory value with the GL.

## Time

- All `timestamp` columns are stored in UTC (DB session `+00:00`, `APP_TIMEZONE=UTC`).
- Business dates (`invoice_date`, `entry_date` …) are `DATE` values in Asia/Colombo, produced by `BusinessClock`.
- The scheduler runs business jobs in Asia/Colombo.

## Background work

| Job | Schedule |
|---|---|
| `erp:inventory-reconcile` | daily 01:30 Asia/Colombo |
| `sanctum:prune-expired` | daily |
| Expired idempotency keys purge | hourly |
| GPS retention purge (`ERP_GPS_RETENTION_DAYS`, default 365) | daily |

Mobile sync currently runs **synchronously** inside the request: each item is committed in its own transaction and acknowledged individually. Moving large batches to the queue is planned (see the completion report).

## Scope boundaries

- Single company with multiple branches ([ADR-0003](ADR/0003-single-company-multi-branch.md)).
- LKR is the base currency. Currency columns exist on documents, but multi-currency revaluation is not implemented.
- Manufacturing (Phase 2) and HR/Payroll (Phase 3) have schema designs and posting hooks (`work_in_progress`, `production_variance`, `salaries_*` account mappings; `employee_id` placeholders) but **no workflows**.
