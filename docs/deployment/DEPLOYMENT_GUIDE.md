# Deployment Guide

> Status: the application has been verified on local development machines only. A production deployment (servers, backups, monitoring) has **not** been carried out. Use this guide as the runbook and validate it on a staging environment first.

## Requirements

| Component | Version / setting |
|---|---|
| PHP | 8.3+ (8.5 verified) with `pdo_mysql`, `mbstring`, `bcmath`, `intl`, `openssl`, `json`, `ctype`; `opcache` enabled |
| MySQL | **8.4 LTS**, InnoDB, `utf8mb4` / `utf8mb4_0900_ai_ci`, strict `sql_mode`, `log_bin_trust_function_creators=1` (triggers), `time_zone` irrelevant: the app sets the session to UTC |
| Redis | 7.x (cache, queue, locks) |
| Web | Nginx/Apache + PHP-FPM, HTTPS only |
| Scheduler | cron: `* * * * * php /path/backend/artisan schedule:run` |
| Queue worker | `php artisan queue:work redis --tries=3 --max-time=3600` under Supervisor/systemd |

## Environment (`backend/.env`)

```
APP_ENV=production
APP_DEBUG=false
APP_KEY=               # php artisan key:generate --show, stored in the secret manager
APP_URL=https://erp.example.lk
APP_TIMEZONE=UTC
ERP_BUSINESS_TIMEZONE=Asia/Colombo
ERP_BASE_CURRENCY=LKR

DB_CONNECTION=mysql
DB_HOST=…  DB_PORT=3306  DB_DATABASE=wellawaya_erp
DB_USERNAME=erp_app    DB_PASSWORD=<secret>

CACHE_STORE=redis
QUEUE_CONNECTION=redis
REDIS_CLIENT=predis    # or phpredis if the extension is installed
REDIS_HOST=… REDIS_PASSWORD=<secret>

SANCTUM_TOKEN_EXPIRATION=10080
LOG_STACK=daily
LOG_API_REQUESTS=true
ERP_GPS_RETENTION_DAYS=365
```

Never deploy `.env.example` values or the local development passwords.

## Database users

- `erp_migrate` (deploy only): DDL and `TRIGGER`.
- `erp_app` (runtime): `SELECT, INSERT, UPDATE, DELETE, EXECUTE` on the schema. No `DROP`, `ALTER`, `TRUNCATE` or `TRIGGER`.

## First deployment

```bash
cd backend
composer install --no-dev --optimize-autoloader
php artisan migrate --force                 # with the migrate user
php artisan db:seed --force                 # reference data + roles only, idempotent, no demo data
php artisan erp:create-admin --username=<admin>   # prompts for a password or generates one shown once
php artisan config:cache && php artisan route:cache && php artisan event:cache
```

Then:

1. Sign in as the administrator, change the password, create users and assign roles.
2. Configure with the accountant:
   - company details;
   - financial year (`POST /api/v1/accounting/financial-years`);
   - chart-of-accounts review and account mappings;
   - tax rates with effective dates;
   - price lists, warehouses, vehicles, representatives.
3. Load opening balances (opening journal) and opening stock (stock adjustment, reason OPENING).
4. Run `php artisan erp:inventory-reconcile` and confirm it reports balanced.

## Subsequent deployments

```bash
php artisan down --retry=60
git pull && composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan db:seed --class=Database\\Seeders\\AccessControlSeeder --force   # new permissions
php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan event:cache
php artisan queue:restart
php artisan up
```

## Backups and recovery

- Nightly full backup with `mysqldump --single-transaction --routines --triggers --events` (triggers are essential), plus binary logs for point-in-time recovery.
- Test restores monthly into an isolated environment.
- Keep backups encrypted and off-site.

## Monitoring

- Alert on: `erp:inventory-reconcile` failure (non-zero exit), failed jobs, HTTP 5xx rate, `CONCURRENCY_CONFLICT` spikes, sync `failed` items, disk usage of `storage/logs`.
- Logs:
  - `storage/logs/laravel-*.log` (application);
  - `storage/logs/api-*.log` (JSON access log, 30 days).

## Do not

- Run `migrate:fresh`, `db:wipe` or tests against production. Tests refuse non-`_test` databases, but do not rely on that.
- Expose `/docs/api` publicly.
- Enable `APP_DEBUG` in production.
