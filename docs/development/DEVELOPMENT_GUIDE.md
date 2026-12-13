# Development Guide

## Local setup

The backend runs on the PHP and MySQL installed on the machine (WAMP on Windows: PHP 8.5, MySQL 8.4 on port 3306). Docker and Redis are not needed: cache and queues use the database.

Create the two databases and a local-only user once, as the MySQL root user:

```sql
CREATE DATABASE rasamuthu_erp CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE DATABASE rasamuthu_erp_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER 'erp'@'localhost' IDENTIFIED BY 'erp_local_only';
CREATE USER 'erp'@'127.0.0.1' IDENTIFIED BY 'erp_local_only';
GRANT ALL PRIVILEGES ON rasamuthu_erp.* TO 'erp'@'localhost', 'erp'@'127.0.0.1';
GRANT ALL PRIVILEGES ON rasamuthu_erp_test.* TO 'erp'@'localhost', 'erp'@'127.0.0.1';
```

If binary logging is on in your MySQL server, also run `SET PERSIST log_bin_trust_function_creators = 1;` so migrations can create the ledger triggers ([ADR-0005](../architecture/ADR/0005-database-triggers-for-ledger-immutability.md)). WAMP has binary logging off by default.

```bash
cd backend
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate --seed
php artisan erp:create-admin --username=admin
php artisan serve
```

The `erp` / `erp_local_only` credentials are for a developer machine only.

For day-to-day work, run `npm run dev` in [`frontend/`](../../frontend/README.md). It starts this API (`php artisan serve` on port 8010, from `API_BASE_URL` in `frontend/.env.local`) and the web client together; Ctrl+C stops both.

## Daily commands

| Task | Command |
|---|---|
| Tests | `php artisan test --compact` |
| Style | `vendor/bin/pint --format agent` |
| Static analysis | `php -d memory_limit=2G vendor/bin/phpstan analyse` |
| Routes | `php artisan route:list --path=api` |
| OpenAPI | `php artisan scramble:export --path=../docs/api/openapi.json` |
| Schema docs | `DB_DATABASE=rasamuthu_erp_test php artisan erp:schema-docs` (after `migrate:fresh --seed` on the test DB) |
| Reconcile | `php artisan erp:inventory-reconcile` |

## Rules of the codebase

1. **Money is never a float.** Use `App\Modules\Core\Support\Decimal` (brick/math) and DECIMAL columns via the schema macros. Pass amounts as strings.
2. **Single writers.** Post journals only through `JournalPostingService`, stock only through `InventoryLedgerService`, numbers only through `DocumentNumberService`, tax only through `TaxCalculator` / `TaxRecorder`.
3. **Transactions and locks.** Wrap a whole business operation in `DB::transaction`. Lock the document row first, then dependent rows in sorted id order. Never call external services inside a transaction.
4. **Business errors** throw `BusinessRuleException('STABLE_CODE', 'Human message', context, status)`. Never return error arrays.
5. **No silent edits.** Posted documents change only through reversal services.
6. **Authorization** on every route (`can:`), plus a test.
7. **Dates.** Business dates come from `BusinessClock::today()` (Asia/Colombo); timestamps are UTC.
8. **Migrations** use the macros (`publicId`, `amount`, `quantity`, `unitPrice`, `unitCost`, `rate`, `conversionFactor`, `userStamps`, `postingStamps`, `reversalStamps`, `originColumns`) and `DatabaseGuards` for CHECKs and triggers. Keep identifiers ≤ 64 characters.
9. **Master-data endpoints** (Phase 2.1 pattern): FormRequest with `ResolvesPublicIds` (`publicIdRule()` for ULID references, `payload()` to hand services internal ids), a service that is the single writer and audits inside its transaction, `ListQuery` for search / allowlisted sort / pagination, an API resource that exposes `id` = ULID and nested references through `PublicReference::of()`. Deactivate instead of deleting; archive only through `ReferenceGuard`.
10. **Docs follow code.** Update the relevant `docs/` page and regenerate the schema and OpenAPI docs in the same change.

## Project layout

```
backend/
  app/Modules/<Module>/…      business modules (see architecture/MODULE_ARCHITECTURE.md)
  app/Providers/              framework wiring
  bootstrap/app.php           middleware, exception envelope, schedule
  config/erp.php              ERP configuration (numbering, sync limits, security)
  database/migrations/        schema by module
  database/seeders/           ReferenceDataSeeder, AccessControlSeeder
  database/factories/         test factories
  routes/api.php              /api/v1 routes
  tests/                      Feature, Unit, Concerns (fixtures), Support (worker)
docs/                         this documentation
```
