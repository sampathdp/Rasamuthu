# Local Demo Backend Setup (Windows)

How the local, isolated backend used for live testing on 2026-12-12 was built. Use it **only for development and demos**: it holds demo data, never production records.

## Components

All tools are portable and live in `D:\React\devtools`. Nothing is installed system-wide and PATH is unchanged.

| Component | Location | Notes |
|---|---|---|
| PHP 8.4 (NTS x64) | `D:\React\devtools\php84` | The backend needs PHP ≥ 8.3; XAMPP's PHP 8.2 is too old. Extensions enabled in `php.ini`: curl, fileinfo, intl, mbstring, openssl, pdo_mysql, sodium, zip, bcmath, gd, exif, mysqli, sockets |
| Composer | `D:\React\devtools\composer.phar` | |
| MySQL 8.4.10 | `D:\React\devtools\mysql84`, data in `D:\React\devtools\mysql-data` | Listens on `127.0.0.1:3306` only. `my.ini` sets `skip-log-bin` (the audit triggers need it on a dev server), `mysqlx=OFF`, and `innodb_flush_log_at_trx_commit=2` (dev speed) |
| Backend | `D:\React\Rasamuthu\backend` | `.env` copied from `.env.example` (DB `rasamuthu_erp`, user `erp`, local-only password) |

Credentials are generated at random, never hard-coded, and kept outside every repository:
- `D:\React\devtools\demo-credentials.txt`: application users
- `D:\React\devtools\mysql-root.txt`: MySQL root

## Start everything

```bash
# 1. MySQL
D:/React/devtools/mysql84/bin/mysqld.exe --defaults-file=D:/React/devtools/mysql84/my.ini --console

# 2. API, reachable from the Android emulator as http://10.0.2.2:8000
cd D:/React/Rasamuthu/backend
D:/React/devtools/php84/php.exe artisan serve --host=127.0.0.1 --port=8000
```

For a physical phone on Wi-Fi, use `--host=0.0.0.0`, allow port 8000 in the Windows firewall, and build the app with `--dart-define=API_BASE_URL=http://<PC-LAN-IP>:8000/api/v1`.

## How the database was built (one time)

1. Create the databases `rasamuthu_erp` and `rasamuthu_erp_test` (utf8mb4), and the user `erp`@localhost/127.0.0.1 with rights on both.
2. Run `composer install`, then `php artisan key:generate`, then `php artisan migrate:fresh --seed`. This loads reference data only: units, chart of accounts, tax types/categories, payment methods and roles.
3. Run `php artisan erp:create-admin --username=admin --generate-password`.
4. Create the company record with tinker (gap G16: no API or command exists). The fields match `tests/Concerns/BuildsErpFixtures.php`.
5. Run `php D:/React/devtools/seed_demo.php http://127.0.0.1:8000/api/v1 admin <initial-password> D:/React/devtools/demo-credentials.txt`, then `php D:/React/devtools/seed_stock.php http://127.0.0.1:8000/api/v1 D:/React/devtools/demo-credentials.txt`.

The seeding scripts create every business record **through the REST API**, so validation, services, audit logging and posting rules all apply. Direct database reads are used only to look up the integer ids that the stock-adjustment endpoint requires.

## Demo data

| Item | Values |
|---|---|
| Branch / warehouse | `WLW` Wellawaya Head Office / `WLW-FG` Wellawaya Finished Goods (sellable) |
| Financial year | `FY2026-27` from 2026-04-01 |
| Users | `admin` (super administrator), `demo_accountant`, `demo_rep` (rep `REP001` Kasun Perera), `demo_rep2` (rep `REP002` Nimal Silva). Every user changed their initial password through the API. |
| Tax | VAT 18% and SSCL 2.5% on `STANDARD`. **Demo values**, entered by admin and approved by `demo_accountant` (the ERP requires independent approval) |
| Price list | `STD` (default, prices exclude tax). Line discount limit `GEN-10`: 10% |
| Products | 7 products. `RM-CUR-100` deliberately has no price and no stock; `RM-KOK-250` has only 5 in stock (to test the stock rules) |
| Customers | `REP001`: C-1001…C-1005 (credit limits 2,000–300,000; C-1004 cash only; C-1005 has no coordinates). `REP002`: C-2001, C-2002 |
| Opening stock | Posted stock adjustment with reason `OPENING`, dated 2026-12-01 |

## Approving a phone

After the first login the device shows as `pending` with its device id. Approve it with `php D:/React/devtools/approve_device.php http://127.0.0.1:8000/api/v1 D:/React/devtools/demo-credentials.txt <device-id>`, which calls `POST /mobile/devices/{id}/approve` as admin with REP001's integer id (gap G3).

## Reset

Stop the API, then run `php artisan migrate:fresh --seed` and repeat steps 3–5. On this machine a fresh migrate takes several minutes because MySQL schema changes are slow on Windows.
