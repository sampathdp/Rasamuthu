# API Standards

## Basics

| Rule | Value |
|---|---|
| Base path | `/api/v1` (breaking changes get `/api/v2`; v1 stays until clients migrate) |
| Format | JSON, UTF-8. Send `Accept: application/json` |
| Authentication | `Authorization: Bearer <token>` from `POST /api/v1/auth/login` |
| Identifiers | Resources expose `id` = ULID. Internal integer ids are not returned by resources (see the known gap in [ADR-0002](../architecture/ADR/0002-bigint-keys-and-public-ulids.md)) |
| Money / quantities | **Strings** with fixed scale (`"1485.00"`, `"10.0000"`), never JSON numbers, so clients never parse into floats |
| Dates | Business dates `YYYY-MM-DD` (Asia/Colombo); timestamps ISO-8601 UTC (`2026-12-05T02:45:00Z`) |
| Request id | Every response has `X-Request-Id` (client-supplied value is accepted if it is safe), echoed as `request_id` in errors and logs |

## Envelopes

Success:

```json
{ "data": { ... }, "meta": { "current_page": 1, "per_page": 25, "total": 120 } }
```

Error (every error, from any layer):

```json
{ "message": "Credit limit of C001 would be exceeded.",
  "error": { "code": "CREDIT_LIMIT_EXCEEDED", "details": { "credit_limit": "2500.00", "exposure": "3000.00" } },
  "request_id": "9b2c..." }
```

| HTTP | `error.code` | When |
|---|---|---|
| 401 | `UNAUTHENTICATED`, `INVALID_CREDENTIALS` | missing/expired token; wrong login (same message whether the user exists or not) |
| 403 | `FORBIDDEN`, `ACCOUNT_DISABLED`, `DEVICE_NOT_ACTIVE`, `DEVICE_NOT_ASSIGNED_TO_USER` | missing permission, inactive account, device rules |
| 404 | `NOT_FOUND` | unknown ULID |
| 409 | `DOCUMENT_NOT_DRAFT`, `EXPENSE_NOT_APPROVED`, `IDEMPOTENCY_REQUEST_IN_PROGRESS`, `INTEGRITY_GUARD`, `CONCURRENCY_CONFLICT`, `DUPLICATE_RECORD`, `RECORD_IN_USE` … | state conflicts; database guard triggered; deadlock or lock timeout (safe to retry); a unique value taken by a concurrent request; master data still referenced |
| 422 | `VALIDATION_FAILED` (`details` = field → messages), or a business rule code (`JOURNAL_NOT_BALANCED`, `INSUFFICIENT_STOCK`, `PERIOD_CLOSED`, `PRICE_BELOW_MINIMUM` …) | invalid input or rule violation |
| 423 | `ACCOUNT_LOCKED` | too many failed logins |
| 428 | `IDEMPOTENCY_KEY_REQUIRED` | only for routes declared `idempotent:required` |
| 429 | `TOO_MANY_REQUESTS` | rate limit |
| 500 | `SERVER_ERROR` | unexpected; message hidden unless `APP_DEBUG` |

Business rule codes are stable identifiers; clients should switch on `error.code`, not on `message`.

## Idempotency

All money-moving writes accept `Idempotency-Key: <up to 100 chars of [A-Za-z0-9_-:.]>`. Keys are scoped per user and kept for `ERP_IDEMPOTENCY_TTL_HOURS` (72).

- First request: processed normally; a **2xx** response is stored.
- Same key, same method, path and body: the stored response is replayed with `Idempotent-Replayed: true`. Nothing is posted again.
- Same key while the first request is still running: `409 IDEMPOTENCY_REQUEST_IN_PROGRESS`.
- Same key, different body: `422 IDEMPOTENCY_KEY_REUSED`.
- Non-2xx responses are not stored, so the key can be retried after fixing the request.

Clients should generate a ULID per user action and reuse it for retries of that action.

## Rate limits

| Limiter | Limit |
|---|---|
| `api` (authenticated routes) | 240/min per user |
| `login` | 10/min per login+IP, 30/min per IP |
| `sync` | 60/min per `X-Device-Id` |

## Pagination and filters

List endpoints accept `page` and `per_page` (maximum per endpoint, typically 100; up to 500 for the general ledger) and return Laravel pagination `meta` (or `data`/`links`/`meta` for resource collections). Filters are explicit query parameters documented in OpenAPI.

Master-data lists (Phase 2.1) share one convention (`Core\Http\ListQuery`):

| Parameter | Rule |
|---|---|
| `search` | Case-insensitive "contains" over the columns each endpoint documents; `%` and `_` match literally |
| `sort` | Allowlisted column, `name` ascending or `-name` descending; anything else is `422`. The primary key is always the tie-breaker, so pages never repeat or skip rows |
| `per_page` | 1–100, default 25 |
| Boolean filters | `1`, `0`, `true`, `false` |
| Reference filters | ULIDs (`branch_id=01J…`) |

## Public identifiers in requests

New write endpoints (Phase 2.1 master data) take **ULIDs** for every referenced record, in fields named `<thing>_id` (`"category_id": "01J…"`), the same convention mobile sync uses. Unknown, archived or inactive references fail validation. The older endpoints listed in [ADR-0002](../architecture/ADR/0002-bigint-keys-and-public-ulids.md) still take integer ids until they move to v2; sales invoices and the inventory balance and movement filters accept either a ULID or an integer id during the transition.

## Versioning and deprecation

- Additive changes (new fields, new endpoints) may ship within v1; clients must ignore unknown fields.
- Removing or renaming fields, or changing meaning, requires v2.

## Route catalogue

See [OPENAPI.md](OPENAPI.md) and `openapi.json`. `php artisan route:list --path=api/v1` lists all 130 routes with their middleware.
