# Mobile Backend API Audit

Audit date: 2026-12-12
Backend inspected: `D:\React\Rasamuthu\backend` (Laravel, routes in `routes/api.php`, modules in `app/Modules/*`)
Documentation inspected: `docs/COMPLETION_REPORT.md`, `docs/PHASE2_1_COMPLETION_REPORT.md`, `docs/PHASE2_2_COMPLETION_REPORT.md`, `docs/api/API_STANDARDS.md`, `docs/api/PRICING_TAX_API.md`, `docs/api/MASTER_DATA_API.md`, `docs/api/openapi.json`, `docs/mobile/OFFLINE_SYNC_DESIGN.md`, `docs/security/SECURITY.md`, `docs/inventory/INVENTORY_DESIGN.md`, `docs/accounting/ACCOUNTING_DESIGN.md`.
Mobile project: `D:\React\Rasamuthu\Mobile` (moved there by the owner; separate from the `backend` folder).

No backend file was changed for this audit or for the mobile app.

## 1. General conventions (verified in source)

| Item | Value | Source |
|---|---|---|
| Base path | `/api/v1` | `routes/api.php` |
| Auth | Laravel Sanctum personal access token, `Authorization: Bearer <token>` | `AuthController`, `AuthenticationService` |
| Token lifetime | `SANCTUM_TOKEN_EXPIRATION`, default 10080 minutes (7 days). `expires_at` returned on login | `config/sanctum.php` |
| Success envelope | `{ "data": ..., "meta": {...}? }`. Resource collections add `links` and Laravel `meta` (`current_page`, `last_page`, `per_page`, `total`) | `Core\Http\ApiResponse` |
| Error envelope | `{ "message", "error": { "code", "details"? }, "request_id" }`. Clients switch on `error.code` | `ApiResponse::error`, `API_STANDARDS.md` |
| Identifiers | `id` fields are ULIDs (26 chars). Route keys are ULIDs (`HasPublicUlid::getRouteKeyName`) | `Core\Models\Concerns\HasPublicUlid` |
| Money and quantities | Strings with fixed scale, never floats | `API_STANDARDS.md`, resources |
| Idempotency | `Idempotency-Key` header on routes with the `idempotent` middleware; 2xx replies replayed for 72 h | `API_STANDARDS.md` |
| Rate limits | `api` 240/min per user, `login` 10/min per login+IP, `sync` 60/min per `X-Device-Id` | `API_STANDARDS.md` |
| Business dates | `YYYY-MM-DD`, Asia/Colombo | `API_STANDARDS.md` |

## 2. The sales representative role

`PermissionRegistry::defaultRoles()['sales_representative']` grants exactly:

`master_data.lookups.view`, `master_data.products.view`, `master_data.customers.view`, `master_data.warehouses.view`, `pricing.view`, `inventory.view`, `sales.invoices.view`, `sales.invoices.create`, `sales.returns.create`, `collections.receipts.view`, `collections.receipts.create`, `expenses.create`, `expenses.view`, `mobile.sync`.

It does **not** grant: `sales.invoices.post`, `sales.invoices.cancel`, `collections.receipts.post`, `tax.view`, `gps.view`, `reports.sales.view`, `reports.receivables.view`, `master_data.representatives.view`, `master_data.vehicles.view`.

Row scoping (verified):

- Customers: users without `master_data.customers.view_all` only see customers of their own representative (`CustomerVisibility`); others answer `404 NOT_FOUND`.
- Invoice **list**: users without `sales.invoices.view_all` only see invoices whose `sales_representative_id` is their own representative (`SalesInvoiceController::index`).

These grants are a proposal awaiting business approval (comment in `PermissionRegistry`). The mobile app does not assume any permission; it reads `permissions` from `auth/me` and hides or disables features accordingly.

## 3. Feature-by-feature audit

Legend for "Usable": **Yes** = usable by a user with the default sales representative role. **Partly** = usable with limits stated. **No** = not usable by that role, or missing.

### 3.1 Authentication

| Endpoint | Method | Auth | Permission | Request | Response | Usable |
|---|---|---|---|---|---|---|
| `/auth/login` | POST | none (throttle `login`) | — | `login` (username or email), `password`, `device_name` (required, ≤100), `device_identifier` (optional) | `data`: `token_type`, `access_token`, `expires_at`, `user` (UserResource), `permissions[]` | Yes |
| `/auth/me` | GET | bearer | — | — | `data`: `user`, `permissions[]`, `is_super_administrator` | Yes |
| `/auth/logout` | POST | bearer | — | — | `data.signed_out` | Yes |
| `/auth/change-password` | POST | bearer | — | `current_password`, `password` (+confirmation per request class) | `data.password_changed` | Yes (forced first-login password change) |

UserResource fields: `id`, `name`, `username`, `email`, `phone`, `status`, `must_change_password`, `last_login_at`, `roles[]` (codes), `created_at`.

Errors: `401 INVALID_CREDENTIALS`, `423 ACCOUNT_LOCKED`, `403 ACCOUNT_DISABLED`, `401 UNAUTHENTICATED` (expired or revoked token), `429`.

If `device_identifier` belongs to an **active** device, the token is linked to it, so blocking the device deletes the token.

### 3.2 Representative information

| Endpoint | Method | Permission | Usable |
|---|---|---|---|
| `/master-data/sales-representatives`, `/{id}` | GET | `master_data.representatives.view` | **No** for the rep role |

**Gap G1.** There is no "my representative profile" endpoint. `auth/me` does not return the linked sales representative (code, name, branch, route, vehicle). The app shows the user profile only and states that representative details are unavailable.

### 3.3 Device registration and approval

| Endpoint | Method | Permission | Request | Response | Usable |
|---|---|---|---|---|---|
| `/mobile/devices` | POST | `mobile.sync` | `device_identifier` (≤100), `platform` (`android`/`ios`), `model`, `os_version`, `app_version` | `201 data`: `device_id` (ULID), `status` (`pending`/`active`/`blocked`/`retired`) | Yes |
| `/mobile/devices/{device}/approve` | POST | `mobile.devices.manage` | `sales_representative_id` (**integer** internal id, optional) | `data`: `device_id`, `status` | Admin only |
| `/mobile/devices/{device}/block` | POST | `mobile.devices.manage` | `reason` | `data`: `device_id`, `status` | Admin only |

Behaviour: registering an existing identifier refreshes it and returns its current status, so the app re-registers on every start to read the status. Only `active` devices can sync (`403 DEVICE_NOT_ACTIVE`). A device assigned to another representative's user is refused (`403 DEVICE_NOT_ASSIGNED_TO_USER`).

**Gap G2.** No endpoint lists devices (pending or otherwise), so an administrator cannot discover a pending device except from the `device_id` the app shows. The app displays the `device_id` on the pending-approval screen so the representative can pass it to the administrator.

**Gap G3.** `approve` takes the representative's **integer** id, while every other public reference is a ULID (ADR-0002 transition). Administrators need the internal id.

**Gap G4.** No web UI for device approval was found in the web prototype; approval currently requires an API call by an administrator.

### 3.4 Customers

| Endpoint | Method | Permission | Request | Response | Usable |
|---|---|---|---|---|---|
| `/master-data/customers` | GET | `master_data.customers.view` (row-scoped) | `search` (code, name, business name, phone, BRN, VAT no.), `status` (`active`/`inactive`/...), `category_id`, `sales_route_id`, `is_credit_allowed`, `sort` (`code`,`name`,`created_at`, `-` prefix), `page`, `per_page` ≤100 | CustomerResource collection + pagination `meta` | Yes |
| `/master-data/customers/{id}` | GET | same, 404 if not visible | — | CustomerResource | Yes |
| `/master-data/customers/{id}/transactions` | GET | same | — | `outstanding_balance`, `invoice_count`, `open_invoice_count`, `receipt_count`, `last_invoice{}`, `last_receipt{}` | Yes |
| `/commercial/customers/{id}/credit-check` | GET | `master_data.customers.view` (row-scoped) | `amount` (optional) | `is_credit_allowed`, `credit_limit`, `credit_days`, `payment_term{}`, `outstanding_balance`, `proposed_amount`, `exposure`, `available_credit`, `decision` (`allowed`/`requires_override`/`not_allowed`), `can_override`, `warnings[]` | Yes |

CustomerResource fields: `id`, `code`, `name`, `business_name`, `status`, `branch{}`, `category{}`, `sales_route{}`, `sales_representative{}`, `price_list{}`, `tax_category{}`, `business_registration_number`, `vat_registration_number`, `nic_number`, `phone`, `email`, `latitude`, `longitude` (strings or null), `credit{ is_credit_allowed, credit_limit, credit_days, payment_term{} }`, `notes`, `contacts[]`, `addresses[]`. References are `{id, code, name}`.

Customer coordinates: `latitude` / `longitude` are returned when stored. The app shows them only when present.

### 3.5 Customer balances and outstanding invoices

| Need | Endpoint | Usable |
|---|---|---|
| Outstanding balance | `customers/{id}/transactions` → `outstanding_balance` | Yes |
| Previous invoices | `GET /sales/invoices?customer_id={ULID}` | Yes, limited to the rep's own invoices (see 3.9) |
| Outstanding invoices | `GET /sales/invoices?customer_id={ULID}&status=posted&payment_status=unpaid` (and `partial`) | Yes, same limit |

**Gap G5.** No receivables-aging or "open items per customer" endpoint is open to the rep role (`reports.receivables.view` is not granted). Invoices raised by another user for the same customer are not visible in the rep's invoice list, so the open-invoice list may be incomplete even though `outstanding_balance` is complete.

### 3.6 Products

| Endpoint | Method | Permission | Request | Response | Usable |
|---|---|---|---|---|---|
| `/master-data/products` | GET | `master_data.products.view` | `search` (code, name, short name, barcode), `status`, `product_type`, `category_id`, `is_sellable`, `is_purchasable`, `is_stock_tracked`, `sort`, `page`, `per_page` ≤100 | ProductResource collection | Yes |
| `/master-data/products/{id}` | GET | same | — | ProductResource | Yes |
| `/master-data/product-categories` | GET | same | list params | categories | Yes |
| `/commercial/products/{id}/eligibility` | GET | `pricing.view` | `customer_id`, `date` | `can_sell`, `sale_blocked_by[]` (`PRODUCT_NOT_ACTIVE`, `PRODUCT_NOT_SELLABLE`, `PRICE_NOT_FOUND`, `CUSTOMER_NOT_ACTIVE`, `TAX_RATE_NOT_CONFIGURED`), `tax_category{}`, `price{price, price_list, rule}`, `warnings[]` | Yes |

ProductResource fields used: `id`, `code`, `barcode`, `name`, `short_name`, `description`, `product_type`, `category{}`, `base_unit{}`, `sales_unit{}`, `tax_category{}`, `is_stock_tracked`, `is_sellable`, `status`, `units[]`.

Observation (security, not changed): ProductResource also returns `standard_cost` to every user with `master_data.products.view`, including representatives. The app never displays it. Recommend a field-level permission on the backend.

### 3.7 Warehouse stock availability

| Endpoint | Method | Permission | Request | Response | Usable |
|---|---|---|---|---|---|
| `/master-data/warehouses` | GET | `master_data.warehouses.view` | `search`, `is_active`, `warehouse_type`, `branch_id`, `is_sellable_stock`, list params | WarehouseResource (`id`, `code`, `name`, `warehouse_type`, `branch{}`, `vehicle{}`, `is_sellable_stock`, `is_active`, ...) | Yes |
| `/inventory/balances` | GET | `inventory.view` | `warehouse_id`, `product_id` (ULID or int), `only_in_stock`, `page`, `per_page` ≤200 | `data[]`: `product_id`, `product_code`, `product_name`, `warehouse_id`, `warehouse_code`, `warehouse_name`, `unit` (base unit code), `quantity`, `average_unit_cost`, `total_value`, `updated_at` | Yes |

Observation (security, not changed): balances include `average_unit_cost` and `total_value`. The app shows quantity only.

**Gap G6.** There is no "my vehicle warehouse" endpoint; the representative chooses a sellable warehouse from the list. Warehouses are not filtered by representative.

### 3.8 Price lookup, discount validation, tax

| Endpoint | Method | Permission | Request | Response | Usable |
|---|---|---|---|---|---|
| `/pricing/price-lookup` | GET | `pricing.view` | `product_id` (req.), `unit_id`, `customer_id`, `price_list_id`, `date` | `found`, `date`, `product{}`, `unit{}`, `customer{}`, `price_list{}`, `price{ price, minimum_price, currency_code, prices_include_tax, ... }`, `rule`, `explanation`, `steps[]`. `409 PRICE_AMBIGUOUS` | Yes |
| `/pricing/discount-check` | POST | `pricing.view` | `product_id`, `customer_id`, `date`, `gross_amount` (>0), `discount_amount` **or** `discount_percent` | `gross_amount`, `discount_amount`, `discount_percent`, `limits_configured`, `within_limits`, `applicable_limits[]`, `violations[]`, `can_override` | Yes |
| `/tax/calculate` | POST | `tax.view` | `amount`, `amount_includes_tax`, `tax_category_id` or `product_id`, `date`, `direction` | tax breakdown preview | **No** for the rep role |
| `/tax/configuration` | GET | `tax.view` | `date`, `direction` | category status | **No** for the rep role |

**Gap G7.** Representatives cannot preview tax (`tax.view` not granted). The app therefore shows price × quantity and discounts from backend values **before** submission, labels tax as "calculated by the server", and shows the authoritative tax breakdown and grand total from the posted invoice returned by the server. The app never calculates VAT or SSCL. If the role is later granted `tax.view`, the app calls `/tax/calculate` per line for a preview (implemented behind the permission check).

### 3.9 Sales invoices

| Endpoint | Method | Permission | Request | Response | Usable |
|---|---|---|---|---|---|
| `/sales/invoices` | GET | `sales.invoices.view` (rep sees own rep's invoices) | `date_from`, `date_to`, `customer_id`, `sales_representative_id`, `status`, `payment_status` (`unpaid`/`partial`/`paid`), `origin`, `search` (invoice number prefix), `sort`, `page`, `per_page` ≤100 | SalesInvoiceResource collection | Yes |
| `/sales/invoices/{id}` | GET | `sales.invoices.view` | — | SalesInvoiceResource with `items[]` and per-line `taxes[]` | Yes |
| `/sales/invoices` | POST | `sales.invoices.create` (+`sales.invoices.post` if `post=true`) | integer-or-ULID references, `branch_id`, `customer_id`, `warehouse_id`, `sale_type`, `invoice_date`, `items[]` ... | 201 SalesInvoiceResource | Partly: creates a **draft** only; the rep cannot post or cancel it |
| `/sales/invoices/{id}/post` | POST | `sales.invoices.post` | — | — | **No** for the rep role |
| `/mobile/sync` item `sales_invoice` | POST | `mobile.sync` + active device | see 3.12 | acknowledgement with `server_reference` (invoice number) and `server_id` (ULID) | **Yes, this is the designed mobile path**: the server creates **and posts** the invoice with server pricing, discount limits, tax, credit and stock checks |

SalesInvoiceResource: `id`, `invoice_number`, `sale_type`, `status`, `payment_status`, `origin`, `client_reference`, `invoice_date`, `due_date`, `customer{}`, `sales_representative{}`, `warehouse{}`, `notes`, `prices_include_tax`, `gross_total`, `discount_total`, `net_total`, `tax_total`, `grand_total`, `amount_paid`, `amount_credited`, `balance_due`, `posted_at`, `items[]` (`line_number`, `product_id`, `product_code`, `product_name`, `quantity`, `unit_price`, `gross_amount`, `discount_amount`, `net_amount`, `tax_amount`, `line_total`, `is_free_issue`, `taxes[]{tax_type_id, rate, taxable_amount, tax_amount}`).

Business-rule error codes the app maps to messages: `INSUFFICIENT_STOCK`, `PRODUCT_NOT_SELLABLE`, `CUSTOMER_NOT_ACTIVE`, `WAREHOUSE_NOT_SELLABLE`, `PRICE_NOT_FOUND`, `PRICE_BELOW_MINIMUM`, `PRICE_AMBIGUOUS`, `INVALID_DISCOUNT`, `DISCOUNT_LIMIT_EXCEEDED`, `TAX_RATE_NOT_CONFIGURED`, `CREDIT_NOT_ALLOWED`, `CREDIT_LIMIT_EXCEEDED`, `PERIOD_CLOSED`, `VALIDATION_FAILED`, `FORBIDDEN`, `DEVICE_NOT_ACTIVE`, `DEVICE_NOT_ASSIGNED_TO_USER`, `CLIENT_ID_CONFLICT`.

Decision for the app: invoices are submitted through `/mobile/sync` (`sales_invoice`). The direct `POST /sales/invoices` is not used because it would leave unposted drafts the representative cannot post or cancel, and a second submission through sync would create a second invoice.

Observation (security, not changed): `GET /sales/invoices/{id}` and `POST /sales/invoices` do not apply the representative row scope that the list applies; any user with `sales.invoices.view` who knows a ULID can read any invoice. Recommend applying the same scope in `show`.

**Gap G8.** The sync invoice payload has no `vehicle_id`, `daily_sales_session_id` or price override. The representative comes from the device assignment. If the device is approved without a representative, mobile invoices have no representative and will **not** appear in that representative's invoice list.

### 3.10 Customer collections

| Endpoint | Method | Permission | Usable |
|---|---|---|---|
| `POST /collections/receipts` | POST | `collections.receipts.post` | **No** for the rep role |
| `GET /collections/receipts/{id}` | GET | `collections.receipts.view` | Yes (single receipt by ULID) |
| `/mobile/sync` item `customer_receipt` | POST | `mobile.sync` | Endpoint usable, but see G9 |

`customer_receipt` payload: `customer_id` (ULID), `receipt_date`, `notes`, `payments[]` (`payment_method_code`, `cash_bank_account_id` **ULID**, `amount`, `reference`), `allocations[]` (`invoice` ULID or client id, `amount`).

**Gap G9 (blocking).** No API lists payment methods or cash/bank accounts (`grep` for `PaymentMethod` / `CashBankAccount` in `app/Modules/*/Http` finds nothing). The app cannot obtain a valid `payment_method_code` / `cash_bank_account_id` without hard-coding them, which this project forbids.

**Gap G10.** No endpoint lists receipts (no `GET /collections/receipts`), so collection history cannot be shown.

**Gap G11.** No deposit-slip attachment upload exists.

Result: collections are **blocked by backend**. The app shows the customer's outstanding invoices and a clear "collections not yet available" state. Required backend additions are listed in section 5.

### 3.11 GPS

| Endpoint | Method | Permission | Request | Response | Usable |
|---|---|---|---|---|---|
| `/mobile/sync` item `gps_points` | POST | `mobile.sync` + active device | `points[]` (≤ `ERP_SYNC_MAX_GPS_POINTS`): `client_point_id` (26-char), `latitude`, `longitude`, `accuracy_meters`, `speed_mps`, `heading_degrees` (0–359 int), `event_type` (`track`/`check_in`/`invoice`/`receipt`), `recorded_at` | ack `server_reference` = "N point(s)" | Yes |
| `/gps/route-history` | GET | `gps.view` | `sales_representative_id` (**integer**), `date` | `date`, `timezone`, `point_count`, `points[]` | **No** for the rep role |

Points are idempotent per `(device, client_point_id)` (INSERT IGNORE), so re-uploading after a network failure is safe. There is no separate GPS endpoint and no tracking-session reference.

**Gap G12.** The rep cannot read route history from the server (`gps.view` not granted; the endpoint also needs an integer representative id the rep does not know). The app shows a map of points **recorded on this device** (stored locally until uploaded and kept for the current day) and labels them as such. It does not show server route history.

### 3.12 Mobile synchronisation

| Endpoint | Method | Permission | Headers | Request | Response |
|---|---|---|---|---|---|
| `/mobile/sync` | POST | `mobile.sync`, throttle `sync` | `X-Device-Id: <device_identifier>` | `batch_id` (26), `app_version`, `items[]` (≤200): `client_transaction_id` (26, distinct), `type` (`sales_invoice`/`customer_receipt`/`expense`/`gps_points`), `client_created_at`, `payload{}` | `data`: `batch_id`, `status` (`completed`/`partially_failed`/`failed`), `results[]`: `client_transaction_id`, `status` (`processed`/`duplicate`/`rejected`/`failed`), `server_entity_type`, `server_reference`, `server_id`, `error_code`, `error_message`, `error_details` |
| `/mobile/sync/{batch}` | GET | `mobile.sync` | — | — | batch status with per-item results |

Note: the `X-Device-Id` header carries the **device identifier string** the app registered, not the `device_id` ULID returned by registration (`DeviceService::resolveActiveDevice` looks up `device_identifier`).

Client rules implemented: one ULID per user action reused on every retry; `processed`/`duplicate` = synced; `rejected` = show error, never retry unchanged; `failed` or network error = retry with the same id.

**Gap G13.** No master-data download / delta endpoints (planned in `OFFLINE_SYNC_DESIGN.md`). Offline catalogue caching therefore relies on normal list endpoints.

### 3.13 Dashboard figures

| Figure | Source | Usable |
|---|---|---|
| Today's invoice count | `GET /sales/invoices?date_from=today&date_to=today` → `meta.total` | Yes |
| Today's sales | Sum of `grand_total` of posted invoices returned by the same call (all pages, display only) | Yes |
| Assigned customers | `GET /master-data/customers?per_page=1` → `meta.total` | Yes |
| Outstanding balances | `GET /sales/invoices?status=posted&payment_status=unpaid|partial` → sum of `balance_due` (own invoices only) | Partly (see G5) |
| Today's collections | — | **No** (G10, and `reports.*` not granted) |
| `/reports/sales-summary` | `reports.sales.view` | **No** for the rep role |

**Gap G14.** No representative dashboard/summary endpoint. Today's collections cannot be shown.

## 4. Feature readiness summary

| Feature | Status |
|---|---|
| Login, me, logout, expiry handling | Ready |
| Device registration and approval state | Ready (approval needs an admin API call: G2–G4) |
| Representative profile | Missing (G1) |
| Customers list, detail, balance, credit check | Ready |
| Product catalogue, eligibility, price lookup | Ready |
| Stock availability | Ready |
| Discount validation | Ready |
| Tax preview before submission | Not available to the rep role (G7) |
| Invoice submission (create + post) | Ready through `/mobile/sync` (needs active device) |
| Invoice history and detail | Ready (own invoices) |
| Collections | Blocked (G9, G10, G11) |
| GPS upload | Ready through `/mobile/sync` |
| GPS route history from server | Not available to the rep role (G12) |
| Offline master-data download | Missing (G13) |
| Dashboard collections figure | Missing (G14) |

## 5. Backend requirements raised (not implemented here)

1. `GET /api/v1/auth/me` (or `/mobile/me`): add the linked sales representative `{id, code, name, branch, sales_route, current_vehicle, current_device}`.
2. `GET /api/v1/mobile/devices` with `status` filter (`mobile.devices.manage`), and accept a ULID for `sales_representative_id` in `approve`; add a web screen for approval.
3. `GET /api/v1/master-data/payment-methods` and `GET /api/v1/master-data/cash-bank-accounts` (filtered to accounts a representative may collect into), readable with `collections.receipts.create`.
4. `GET /api/v1/collections/receipts` (row-scoped like invoices) with `date_from`, `date_to`, `customer_id`.
5. Deposit slip attachment upload for bank-deposit receipts.
6. Either grant `tax.view` to representatives for `/tax/calculate`, or add an invoice **preview** endpoint (`POST /sales/invoices/preview`) that returns the full server calculation without storing anything. The preview endpoint is preferred: it uses the exact posting logic.
7. Own route history: `GET /api/v1/gps/my-route-history?date=` for the authenticated representative.
8. Representative dashboard summary: today's sales, invoices, collections, outstanding.
9. Apply the representative row scope to `GET /sales/invoices/{id}`.
10. Remove `standard_cost`, `average_unit_cost` and `total_value` from responses for users without a cost permission.
11. Master-data delta download endpoints for offline use.

## 6. Findings from live testing against a local backend (2026-12-12)

The app was run against the real backend on a local, isolated MySQL 8.4 database with demo data (see `LOCAL_DEMO_SETUP.md`). These additional points were found:

- **G15. A `duplicate` sync acknowledgement has no `server_id`.** `SyncBatchProcessor::acknowledge()` sets `server_id` only for a fresh `processed` result. A duplicate carries `server_reference` (the invoice number) but not the invoice ULID. The app now keeps any id it already stored and otherwise finds the invoice by its number (`GET /sales/invoices?search=`). Requirement: store the server public id on `sync_transactions` and return it in duplicate acknowledgements too.
- **G16. No API or command creates the company record.** `POST /master-data/branches` returns `COMPANY_NOT_CONFIGURED` until a `companies` row exists, but there is no endpoint, seeder or `erp:` command to create one. Locally it was created with tinker, using the same fields as the backend's own test fixtures. Requirement: an `erp:create-company` command or an admin endpoint.
- **IDOR confirmed live.** `demo_rep2` received HTTP 200 for `GET /sales/invoices/{id}` of an invoice that belongs to `demo_rep` (the list endpoint correctly returns 0 rows). See requirement 9.
- **Cost exposure confirmed live.** `GET /inventory/balances` returns `average_unit_cost` and `total_value` to the sales representative role. See requirement 10. The app does not display them.
- **Cash invoices are posted as `unpaid`.** A `cash` sale through `/mobile/sync` is posted with balance due equal to the total until a receipt is recorded. Because representatives cannot record receipts yet (G9–G11), cash invoices count as outstanding on the dashboard. This needs a business decision: either the cash sale creates the receipt, or collections are enabled.
- **Tax base for VAT.** On a standard-rated line the backend calculated SSCL 2.5% and VAT 18% on the same net amount (net 4,275.00: SSCL 106.88, VAT 769.50). The demo tax types come from `ReferenceDataSeeder` with `is_compound = false`. The company accountant should confirm whether VAT must be charged on the SSCL-inclusive value. The app only displays the server's figures.
- **Database setup.** The audit triggers created by the migrations require `log_bin_trust_function_creators=1` or binary logging disabled on a development MySQL server. Otherwise `migrate` fails with error 1419.
