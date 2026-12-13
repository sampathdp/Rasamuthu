# Security

## Authentication

- Sanctum bearer tokens, stored hashed. They expire after `SANCTUM_TOKEN_EXPIRATION` minutes (default 7 days), and `sanctum:prune-expired` runs daily.
- Login by username or email. Wrong password and unknown user return the same `401 INVALID_CREDENTIALS`.
- **Lockout:** after `ERP_MAX_FAILED_LOGINS` (5) failures, the account locks for `ERP_LOCKOUT_MINUTES` (15) (`423 ACCOUNT_LOCKED`).
- Every attempt is recorded in `login_histories` (user, login, success, reason, IP, user agent, device).
- Login is rate limited (10/min per login+IP, 30/min per IP).
- **Passwords:** bcrypt (Laravel `hashed` cast). Policy: at least 10 characters with mixed case, letters and numbers. A password change requires the current password and revokes all other tokens. Admin-set passwords (new account, reset, `erp:create-admin`) set `must_change_password`; until the user changes it, every API route except `auth/me`, `auth/logout` and `auth/change-password` answers 403 `PASSWORD_CHANGE_REQUIRED`. The web app and the mobile app send the user straight to a change-password screen.
- Only `active` users can sign in. Suspended or disabled users are also denied by the Gate even with an existing token.

## Authorization

- **Server-side on every route.** Each business route has `can:<permission>` middleware. A test asserts that every `/api/v1` route except login is behind `auth:sanctum`, every business route declares a permission, and every declared permission exists in the registry.
- 75 permissions in `PermissionRegistry`. Phase 2.1 replaced `master_data.view` / `master_data.manage` with 21 per-resource `master_data.*` permissions (see [PHASE2_1_COMPLETION_REPORT](../PHASE2_1_COMPLETION_REPORT.md#permissions)). Phase 2.2 added `pricing.view`, `pricing.manage`, `pricing.discounts.manage`, `sales.discounts.override` and `tax.rates.approve` (see [PHASE2_2_COMPLETION_REPORT](../PHASE2_2_COMPLETION_REPORT.md#permissions)). Seeded roles: `super_administrator` (bypass), administrator, accountant, sales_manager, sales_representative, storekeeper, purchasing_officer, viewer. Roles are editable and every change is audited.
- **Row-level:** sales representatives see only their own invoices unless they hold `sales.invoices.view_all`, and only customers assigned to them unless they hold `master_data.customers.view_all` (other customers answer 404, and they cannot assign a customer to another representative). Mobile devices are bound to the assigned representative's user; a representative holding a device cannot be unlinked from its user.
- **Sensitive actions** have separate permissions: posting, reversing, period reopening, credit-limit override (audited), customer credit terms (`master_data.customers.manage_credit`), stock adjustment posting, device approval. Setting a posting account on a product category, warehouse or tax type also needs `accounting.accounts.manage`.
- **Pricing and tax controls (Phase 2.2):**
  - **Prices.** Maintaining price lists and prices needs `pricing.manage`.
  - **Discount limits.** Maintaining them needs `pricing.discounts.manage`. Exceeding a limit on an invoice needs `sales.discounts.override`, and each override is audited as `discount_limit_overridden`. Holding `sales.*` does not give it, because sales_manager's template excludes it.
  - **Tax rates.** They are maker-checker. `tax.manage` enters a rate, and `tax.rates.approve` approves it. While `ERP_TAX_REQUIRE_INDEPENDENT_APPROVAL` is on (the default), the user who entered a rate cannot approve it. Ending an approved rate also needs `tax.rates.approve`.
  - **Seeded role templates.**
    - `pricing.manage`, `pricing.discounts.manage` and `sales.discounts.override` belong to administrators only.
    - `tax.rates.approve` is given to administrator and accountant (the accountant gets it through the `tax.` prefix).
    - `pricing.view` is given to accountant, sales_manager, sales_representative and viewer.
  - **Upgraded databases.** On a database that already exists, the migration grants all five permissions to `administrator` only.

## Bootstrap administrator

There are **no default credentials**. Create the first administrator with:

```bash
php artisan erp:create-admin --username=<name> [--email=<email>]
```

The password is entered interactively (hidden), or a random 20-character password is generated and shown **once**. `must_change_password` is set. The password is never written to logs or the audit trail.

## Data protection

- **Audit trail:** `audit_logs` is append-only (triggers). It covers logins, user/role changes, postings, reversals, period close/reopen, device approval/blocking and credit overrides. `AuditLogger::sanitize` redacts `password`, `token`, `access_token`, `secret`, `card_number`, `cvv`, `pin` and similar keys at any depth, and masks `bank_account_number` and `nic_number` to their last four characters, so a change of supplier bank details stays visible without storing the full number. Master-data creation, updates, status changes, archiving, credit changes and assignments are audited (Phase 2.1). Price list, price, discount limit, tax type, tax category and tax rate changes, tax rate approvals and discount overrides are audited (Phase 2.2). A test asserts that passwords and tokens never reach the audit table.
- **API request log** (`storage/logs/api.log`, JSON, 30 days) records method, path, status, duration, user id, IP, device and request id. **No request or response bodies, no headers**, so no tokens or passwords.
- Exception responses hide internal messages unless `APP_DEBUG=true`, which must be false in production.
- Users cannot alter audit history. There is no API to edit or delete audit logs, and the database rejects UPDATE/DELETE.
- Mass assignment: models use `$guarded` / explicit `forceFill` in services. Validation whitelists input fields.
- SQL: query builder / Eloquent bindings only. The few raw SQL fragments use bound parameters.

## Secrets and configuration

- No secrets in the repository. `.env.example` contains placeholders only (`APP_KEY` empty; `DB_PASSWORD=erp_local_only` is the documented local development password and must never be used outside a developer machine).
- Production secrets (`APP_KEY`, DB, Redis) come from the environment or a secret manager.
- The local `erp` MySQL user is created for `localhost` and `127.0.0.1` only, never `'%'`, so it cannot be used from another machine.

## Database safety

- Tests refuse to run unless the database name ends with `_test` (`Tests\TestCase`). The concurrency worker script has the same guard.
- The tests use their own database, `wellawaya_erp_test`. Never point `phpunit.xml` at a real database.
- Production DB user: DML plus EXECUTE only. No `DROP`, `TRUNCATE` or `ALTER` (migrations run with a separate deploy user). `TRUNCATE` would bypass the append-only triggers.

## Mobile

- Devices must be approved before syncing. Blocking deletes the device's tokens.
- The server recalculates all prices, taxes, totals and costs; mobile values are not trusted.
- GPS data is personal data. The company must provide a privacy notice and consent, and agree the retention period (`ERP_GPS_RETENTION_DAYS`).

## Transport and headers (deployment responsibility)

- HTTPS only (HSTS at the proxy). Configure trusted proxies so client IPs are logged correctly.
- CORS restricted to the web frontend origin.

## Reporting vulnerabilities

Report suspected vulnerabilities privately to CodePlay Studios, not through public issue trackers.
