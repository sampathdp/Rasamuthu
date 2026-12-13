# Security Audit

**Date:** 2026-12-13 · **Method:** source review only. No live requests were made, no data was created, and no fixes were applied.

The backend test suite was **not executed** in this audit. The local PHP is 8.2.12, while the project requires PHP 8.3 or later and a MySQL 8.4 test database that the suite migrates. Every "fixed" verdict below therefore rests on reading the code and the regression tests that exist. It has not been re-run.

## Summary

| ID | Severity | Finding | Status |
|---|---|---|---|
| SEC-01 | **High** | A file that appears to hold user credentials is committed to git | Open |
| SEC-02 | **High** | Representatives can mark any invoice line as a free issue through mobile sync, and it is posted automatically | Open |
| SEC-03 | **Medium** | Mobile sync accepts any customer and any sellable warehouse. They are not limited to the representative's customers and van. | Open |
| SEC-04 | **Medium** | The web invoice endpoint lets a representative set the price, the discount amount and the *representative* on a draft | Open |
| SEC-05 | **Medium** | Receipt and expense detail endpoints have no row scope (IDOR) | Open (already known) |
| SEC-06 | **Medium** | Mobile sync posts invoices and receipts without the matching posting permissions. Receipts can go into any cash/bank account. | Open |
| SEC-07 | **Medium** | Device approval is enforced only on `/mobile/sync`. A device approved without a representative attributes its invoices to the customer's default representative. | Open |
| SEC-08 | Low | `public/ops.php` is an HTTP maintenance endpoint that can run migrate, seed and create-admin | Open (by design) |
| SEC-09 | Low | The Next.js API proxy relies only on `SameSite=Lax`. It has no Origin check. | Open |
| SEC-10 | Low | No `config/cors.php`, so the framework defaults apply | NEEDS VERIFICATION |
| SEC-11 | Low | 7-day bearer tokens with no rotation; `LOG_LEVEL=debug` in `.env.example` | Decision |
| SEC-12 | Low | The phone stores its outbox and GPS points in unencrypted SQLite | Open |
| SEC-13 | Low | Representatives can see stock quantities in every warehouse | Decision |
| SEC-14 | Low | The sync rate limit is keyed on the client-supplied `X-Device-Id` header | Open |
| PRV-01 | Info | **Invoice IDOR (Finding 1): fixed** in code | Re-check after the test run |
| PRV-02 | Info | **Cost exposure (Finding 2): fixed** for every resource reachable by representatives | Re-check after the test run |

---

## Previously reported findings, re-checked

### PRV-01 Invoice IDOR: fixed in code

**Evidence:** `backend/app/Modules/Sales/Services/InvoiceVisibility.php` and `backend/app/Modules/Sales/Http/Controllers/SalesInvoiceController.php`.

- `index()` applies `InvoiceVisibility::apply()`. Without `sales.invoices.view_all`, the query is limited to the caller's own `sales_representative_id`. A user with no linked representative gets id 0, which matches no rows.
- `show`, `post`, `cancel` and `reverse` call `ensureVisible()`. Out-of-scope ids answer **404**, not 403, so ids cannot be probed.
- Regression test: `backend/tests/Feature/Sales/RepresentativeDataSecurityTest.php`.

Other endpoints that take an invoice id:

| Endpoint | Exposure |
|---|---|
| `GET master-data/customers/{id}/transactions` | Scoped by `CustomerVisibility::canSee`. Returns a summary only. Safe. |
| `GET mobile/sync/{batch}` | Owner of the batch or `mobile.devices.manage`. Safe. |
| Receipt allocation (`allocations.*.sales_invoice_id` / `.invoice`) | `CustomerReceiptService::allocate` rejects invoices of another customer (`ALLOCATION_CUSTOMER_MISMATCH`). Safe for amounts. |
| Invoice attachments | No attachment endpoint exists. |
| **`GET collections/receipts/{id}`, `GET expenses/{id}`** | **Not scoped**. See SEC-05. |

### PRV-02 Cost exposure: fixed for resources reachable by representatives

**Evidence:** `backend/app/Modules/Core/Support/CostVisibility.php` (permission `inventory.costs.view`, not held by `sales_representative`) and migration `2026_12_13_000100_add_inventory_costs_view_permission.php`.

| Response | Cost fields | Rep can reach it? | Result |
|---|---|---|---|
| `ProductResource` | `standard_cost` added only with the permission | yes | protected |
| `inventory/balances` | `average_unit_cost`, `total_value` added only with the permission | yes | protected |
| `inventory/movements` | `unit_cost`, `total_cost` added only with the permission | yes | protected |
| `StockAdjustmentResource`, `StockTransferResource` | gated | yes (`inventory.view`) | protected |
| `SalesInvoiceResource` | `unit_cost`, `cost_amount` and `cost_total` are stored but **not serialised** | yes | safe |
| `GoodsReceivedNoteResource` | `unit_cost`, `total_cost`, **not gated** | no (`purchasing.view` is not in the rep template) | safe today. It becomes a leak if a role mixes purchasing with sales. |
| `reports/sales-summary` | net, tax and gross totals only, no margin | no | safe |

**Residual risk:** gating is opt-in per resource. A new resource that serialises a cost column will leak it. **Regression test to add:** walk every route reachable with the `sales_representative` template and assert that no response key matches `/cost|valuation|total_value|margin/`.

---

## New findings

### SEC-01: Credential file committed to git (High)

- **Where:** `user details.txtx` at the repository root, tracked since commit `19c64e0`. It has 3 lines, and a keyword scan shows it holds account details. **Its contents were not copied into this report.**
- **Impact:** anyone with read access to the repository, or to any clone or fork, can read these credentials. Deleting the file does not remove it from git history.
- **Fix:**
  1. Rotate every credential in the file.
  2. Remove it from the repository and add it to `.gitignore`.
  3. If the repository is or was shared, rewrite history (`git filter-repo`) after agreeing it with the team.
- **Regression check:** a secret scanner (gitleaks or trufflehog) in CI.

### SEC-02: Unrestricted free issue through mobile sync (High)

- **Where:** `SalesInvoiceSyncHandler::rules()` accepts `items.*.is_free_issue` from the phone. `SalesInvoiceService::createDraft` sets the price to 0 for free lines (`determinePrice`) and **skips the discount-limit check for them**. The handler then posts the invoice straight away.
- **Exploit:** a representative or a modified client sends `is_free_issue: true` on every line. Stock leaves the van at cost, goes to the free-issue expense account, and the customer owes nothing. No permission, scheme (`free_issue_scheme_id` is not even accepted on the mobile path) or approval is involved.
- **Mitigating factor:** the official app always sends `false` (`invoice_draft_controller.dart:421`). The gap is server-side.
- **Fix:**
  - Reject `is_free_issue = true` on the mobile path unless a valid, active `free_issue_scheme_id` covers the product, quantity and customer, **or** the user holds a new permission (for example `sales.free_issue.create`).
  - Audit-log every free-issue line.
- **Test:** sync a payload with a free line and no scheme. Expect `rejected` with `FREE_ISSUE_NOT_ALLOWED` and no stock movement.

### SEC-03: Mobile sync does not scope the customer or warehouse to the representative (Medium)

- **Where:** `SalesInvoiceSyncHandler` and `CustomerReceiptSyncHandler` resolve any `customers.ulid` and any `warehouses.ulid` (`exists:` rules only). `createDraft` checks only that the customer is active and the warehouse is sellable.
- **Impact:**
  - A representative can bill a customer that belongs to another representative.
  - They can issue stock from the main store instead of their own van.
  - They can collect money against another representative's customers.
  - The web list scope then hides these documents from the owning representative.
- **Fix:**
  - In both handlers, require `CustomerVisibility::canSee($user, $customer)`.
  - Require the warehouse to be the one linked to the representative's current vehicle or session, or an approved list (business rule BD-16).
- **Test:** rep A syncs an invoice for rep B's customer. Expect `rejected` with `CUSTOMER_NOT_ASSIGNED`.

### SEC-04: Representative role can shape web invoices (Medium)

- **Where:** `POST sales/invoices` needs only `sales.invoices.create`, which the `sales_representative` template has. `StoreSalesInvoiceRequest` accepts:
  - `sales_representative_id` (any representative);
  - `items.*.unit_price` (trusted for origin `web`; accepted at or above the minimum price, and **accepted as-is when no price is configured**);
  - `discount_amount`;
  - `price_list_id`.
- **Impact:**
  - A representative who signs in to the ERP web app can create draft invoices credited to colleagues (commission, targets).
  - They can set prices the server would otherwise refuse, for example on products with no price.
  - The drafts consume official invoice numbers and wait for a manager to post them.
- **Fix:**
  - Treat price override as a permission (`sales.prices.override`), not as "origin = web".
  - Force `sales_representative_id` to the caller's own representative when the caller lacks `sales.invoices.view_all`, using the pattern `CustomerController::withOwnRepresentative` already uses.
  - Apply the customer scope.
- **Test:** a representative user posts with another `sales_representative_id`. Expect 403. They send `unit_price` without the override permission. Expect the price to be ignored or a 422.

### SEC-05: Receipt and expense IDOR (Medium; already known, still open)

- **Where:** `CustomerReceiptController::show` and `ExpenseController::show` bind by route model with no visibility check. The rep template has `collections.receipts.view` and `expenses.view`. Already documented in `docs/ROUTES_GPS_INVOICE_NUMBERING_PLAN.md` §2.
- **Impact:** a representative can read other representatives' collections (customer, amounts, cash account) and expense claims.
- **Fix:** add `ReceiptVisibility` and `ExpenseVisibility` (copy `InvoiceVisibility`), with `collections.receipts.view_all` and `expenses.view_all`. Return 404 out of scope.
- **Test:** the same shape as `RepresentativeDataSecurityTest`.

### SEC-06: Sync bypasses the posting permissions (Medium)

- **Where:** `MobileSyncController::sync` checks only `mobile.sync`. `SyncBatchProcessor` dispatches to handlers with no per-type permission check. The `sales_invoice` handler **posts**, and the rep template does not hold `sales.invoices.post`. The `customer_receipt` handler **posts and allocates**, and the rep does not hold `collections.receipts.post`. Receipts take any `cash_bank_accounts.ulid`.
- **Impact:** the permission matrix says representatives cannot post, but in practice they can, through sync. A receipt can be credited to the head-office bank account instead of the representative's cash float.
- **Fix:**
  - Give each handler a `requiredPermission()`, or treat mobile posting as its own documented permission.
  - Restrict cash/bank accounts to those allowed for representatives (BD-12).
- **Test:** a user holding `mobile.sync` without `collections.receipts.create` syncs a receipt. Expect `rejected` with `FORBIDDEN`.

### SEC-07: Device enforcement and attribution (Medium)

- **Where:**
  - `DeviceService::resolveActiveDevice` is called only by `sync`. Every other API works for a token from any client, including a browser.
  - `approve()` allows `sales_representative_id = null`. The sync context's representative id is then null, and `createDraft` falls back to `$customer->default_sales_representative_id`.
- **Impact:**
  - Approval protects posting, not reading.
  - Invoices synced from a device with no assignment are credited to whichever representative owns the customer, not to the person who sold.
- **Fix:**
  - Require a representative assignment before a device can be approved, or reject sync while it is null.
  - Decide whether read endpoints for the rep role require `X-Device-Id` of an active device (BD-18).
- **Test:** approve a device without a representative and sync. Expect `DEVICE_NOT_ASSIGNED`.

### SEC-08: `public/ops.php` maintenance endpoint (Low)

- **Where:** `backend/public/ops.php`. It accepts POST actions `migrate`, `migrate-all`, `seed`, `create-admin`, `reset` and `fix-storage`. It is protected by an `X-Ops-Token` header compared with `hash_equals`, and refuses any token shorter than 32 characters.
- **Risk:**
  - It is a powerful endpoint on the public web root.
  - Errors return the exception class and message.
  - `create-admin` returns a generated password in the response, which then lands in CI logs. The workflow warns about this.
- **Fix:**
  - Allow-list the CI runner's IP addresses.
  - Disable `seed` and `create-admin` after the first install.
  - Strip exception messages from responses.
  - Rotate `OPS_TOKEN` periodically.

### SEC-09: Proxy CSRF posture (Low)

`frontend/src/app/api/v1/[...path]/route.ts` turns the httpOnly cookie into a bearer token. The cookie is `SameSite=Lax`, so browsers do not send it on cross-site POST requests. That is the only CSRF control. **Fix:** reject state-changing requests whose `Origin` does not match the site.

### SEC-10: CORS (Low; NEEDS VERIFICATION)

There is no `backend/config/cors.php`, so Laravel's framework defaults apply. The web app reaches the API server-to-server through the proxy, and the phone is not a browser, so CORS can be strict. **Action:** publish the config and allow only the ERP origin, or none.

### SEC-11: Tokens and logging (Low; decision)

- Sanctum tokens last 10,080 minutes (7 days, `config/sanctum.php`), with no refresh or rotation.
- `.env.example` sets `LOG_LEVEL=debug` and `LOG_API_REQUESTS=true`. Confirm production overrides them and that request logs do not keep request bodies.
- Lockout and password policy come from configuration (BD-19).

### SEC-12: Data on the phone (Low)

- `Mobile/lib/core/storage/local_db.dart`: the outbox payloads and GPS points sit in plain SQLite.
- The token is in `flutter_secure_storage`, which is correct.
- On a rooted or lost phone, the pending invoices and location history can be read.
- **Fix:** SQLCipher, or accept the risk after the business decides (BD-20).

### SEC-13: Stock visibility (Low; decision)

`GET inventory/balances` is not scoped by warehouse, so a representative sees quantities, though not values, in every warehouse.

### SEC-14: Sync rate-limit key (Low)

`AppServiceProvider`: `RateLimiter::for('sync')` keys on `X-Device-Id`, which the client supplies. A user can change the header to get a fresh limit. **Fix:** key on `user id + device`.

---

## Areas reviewed with no finding

| Area | Evidence |
|---|---|
| Password hashing | Laravel hasher (bcrypt). `BCRYPT_ROUNDS=4` appears only in `phpunit.xml`. |
| Login protection | `throttle:login`, account lockout (`erp.security.lockout_minutes`), `login_histories` |
| Forced password change | `password.changed` middleware wraps every business route |
| RBAC | Every route carries `can:` (verified by `AuthorizationTest`). Resolution is cached in `PermissionResolver`. |
| SQL injection | Eloquent and the query builder throughout. The only interpolated SQL is `SalesSummaryReport` `selectRaw`, which uses a column pair from the fixed `GROUPS` map. |
| Mass assignment | Models use `$guarded = ['id']`, but controllers pass `validate()` / FormRequest output. Sensitive fields use `forceFill`. Acceptable. |
| Sync replay | `client_transaction_id` is unique server-wide and bound to its device and payload hash. A replay with different data is `CLIENT_ID_CONFLICT`. Batches are per device. |
| Invoice-number manipulation | Not possible today: the server assigns numbers under a row lock and `invoice_number` is UNIQUE. This **must** be re-audited when number reservation is built. |
| GPS data access | `gps.view` is held by administrator, sales_manager and viewer only. Representatives cannot read GPS data. |
| Audit log | Append-only through database triggers (`Core/Database/DatabaseGuards.php`). Secrets are redacted. |
| File upload | No upload endpoint exists. Spreadsheet import is parsed server-side in `SpreadsheetImporter`. Its limits were not checked in detail (NEEDS VERIFICATION). |
| APK signing | The CI release build fails if the keystore secrets are missing. It never falls back to the debug key. |
