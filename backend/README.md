# Wellawaya Integrated ERP: Backend

Laravel 13 · MySQL 8.4 LTS · Redis · REST API `/api/v1` · OpenAPI (Scramble)

Backend, database and API foundation for a Sri Lankan manufacturing and distribution company. The full documentation is in [`../docs`](../docs/README.md). Start with the [completion report](../docs/COMPLETION_REPORT.md).

## Quick start (local)

```bash
docker compose up -d                  # mysql :3317, mysql-test :3318, redis :6380 (local-only credentials)
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate --seed            # reference data and roles only; no demo data
php artisan erp:create-admin --username=admin
php artisan serve                     # API at http://127.0.0.1:8000/api/v1, docs at /docs/api
```

## Quality gates

```bash
php artisan test --compact                          # 91 tests on the isolated test database
vendor/bin/pint --format agent                      # code style
php -d memory_limit=2G vendor/bin/phpstan analyse   # Larastan level 5
```

Tests refuse to run unless the database name ends with `_test`.

## Useful commands

| Command | Purpose |
|---|---|
| `php artisan erp:create-admin` | Create the first super administrator (no default credentials) |
| `php artisan erp:inventory-reconcile` | Compare stock ledger, projections and GL (scheduled daily) |
| `php artisan erp:schema-docs` | Regenerate the table catalog and data dictionary |
| `php artisan scramble:export --path=../docs/api/openapi.json` | Regenerate the OpenAPI document |
