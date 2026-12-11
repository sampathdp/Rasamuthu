# OpenAPI

The OpenAPI 3.1 document is generated from the code by [Scramble](https://scramble.dedoc.co) ([ADR-0009](../architecture/ADR/0009-scramble-openapi.md)) from routes, FormRequest validation rules, API resources and PHPDoc.

| Item | Location |
|---|---|
| Exported document | [`docs/api/openapi.json`](openapi.json) (137 paths, 181 operations) |
| Interactive UI (local / staging) | `GET /docs/api` |
| Raw JSON (local / staging) | `GET /docs/api.json` |
| Security scheme | HTTP bearer (Sanctum token) |

Regenerate after any API change:

```bash
cd backend
php artisan scramble:export --path=../docs/api/openapi.json
```

In production the UI routes should be disabled or protected. Scramble's `viewApiDocs` gate allows only the `local` environment by default.

## Endpoint groups (v1)

| Group | Endpoints |
|---|---|
| Authentication | `POST auth/login`, `POST auth/logout`, `GET auth/me`, `POST auth/change-password` |
| Administration | users (list, create, show, update, roles, reset password), roles, permissions, audit logs |
| Accounting | accounts, journal entries (list, create/draft, show, delete draft, post, reverse), financial years, period close/reopen, reports (trial balance, general ledger, P&L, balance sheet) |
| Inventory | balances, movements, reconcile, adjustments (create, show, post), transfers (create, show, post) |
| Purchasing | goods received notes (list, create draft, show, update draft, post, cancel draft) |
| Sales | invoices (list, create, show, post, cancel draft, reverse) |
| Collections | receipts (create + post + allocate, show, reverse) |
| Expenses | create, show, approve, reject, post |
| Mobile | device register/approve/block, sync, sync batch status |
| GPS | route history |
| Reports | sales summary, receivables aging |
| Master data (Phase 2.1) | `master-data/…`: branches, product categories, units of measure, products, customers (incl. credit and transactions), suppliers, warehouses, vehicles (incl. assignments), sales representatives; read-only lookups for tax categories, payment terms, price lists, customer categories and sales routes |
| Pricing (Phase 2.2) | `pricing/…`: price lists (incl. make-default), product prices (incl. price history), price lookup with the rule used, discount limits, discount check |
| Tax (Phase 2.2) | `tax/…`: tax types, tax categories, tax rates (incl. approval and deleting pending rates), configuration status by date, calculation preview |
| Commercial checks (Phase 2.2) | `commercial/…`: configuration and pending decisions, customer credit check, product sale/purchase eligibility |

Master-data endpoints, request and response examples and error codes are described in [MASTER_DATA_API.md](MASTER_DATA_API.md). Pricing, tax and commercial endpoints are described in [PRICING_TAX_API.md](PRICING_TAX_API.md). Sales routes and customer categories are still maintained by seeders and administration (read-only lookups exist).
