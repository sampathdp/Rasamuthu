# Deploying to shared cPanel hosting (GitHub Actions + FTP)

This guide sets up automatic deployment of the ERP to a shared cPanel hosting account. You need no SSH: GitHub Actions uploads the files over FTP, and runs database migrations by calling a token-protected URL on the server.

Every push to `main` deploys both apps. The workflow is [.github/workflows/deploy.yml](../../.github/workflows/deploy.yml).

## How it fits on one domain

| URL | What answers | Where it lives on the server |
|---|---|---|
| `https://yourdomain/` | Next.js web app (cPanel Node.js app) | `FTP_ROOT/rasamuthu/frontend` |
| `https://yourdomain/backend/` | Laravel API entry point | `FTP_ROOT/public_html/backend` |
| (not reachable from the web) | Laravel code, `.env`, `storage/` | `FTP_ROOT/rasamuthu/backend` |

- The web app's server calls the API at `https://yourdomain/backend/api/v1`. The browser never calls Laravel directly.
- The mobile app calls `https://yourdomain/backend/api/v1` directly.
- Laravel's public folder is named `backend`, not `api`, because the Next.js app already uses `/api/...` for its own routes.

In this guide, `yourdomain` stands for your real domain (for example `erp.example.lk`), and `USER` for your cPanel username.

`FTP_ROOT` is the folder your FTP account opens in, and every path in the workflow is relative to it. For the main cPanel account, that is your home folder, `/home/USER`. An FTP account made for one subdomain usually opens in that subdomain's folder instead, for example `/home/USER/rasamuthu.codeplaystudios.com`. Everything the deploy uploads, and the `.env` file you create, goes inside `FTP_ROOT`.

The domain's **Document Root** (cPanel → Domains → Manage) must be `FTP_ROOT/public_html`. If it is `FTP_ROOT` itself, `/backend` returns 404, and worse, the Laravel code and `.env` in `FTP_ROOT/rasamuthu` become downloadable from the web.

## Before you start: check the hosting

Ask the host or check cPanel for each of these. If one is missing, the deploy will not work.

| Requirement | Where to check in cPanel | Why |
|---|---|---|
| PHP **8.4** | Software → Select PHP Version (or MultiPHP Manager) | `composer.lock` pins Symfony 8 packages that need PHP 8.4.1 or newer |
| PHP extensions `pdo_mysql`, `mbstring`, `bcmath`, `intl`, `openssl`, `fileinfo`, `zip` | Select PHP Version → Extensions | Laravel and the ERP need them |
| **Setup Node.js App**, with Node **20.9 or newer** | Software → Setup Node.js App | Runs the Next.js web app |
| MySQL 8 (8.4 preferred) | Databases → MySQL Databases (the version appears on the cPanel home page, under General Information or Server Information) | Six migrations create MySQL triggers. MariaDB or an old MySQL may reject them. |
| SSL certificate on the domain | Security → SSL/TLS Status (AutoSSL) | The workflow and the mobile app need HTTPS |
| FTP with TLS (FTPS) | Files → FTP Accounts | The workflow uploads over FTPS |
| Cron jobs | Advanced → Cron Jobs | Runs Laravel's scheduler |

## Step 1: Create two secrets on your PC

You need two random values: a Laravel `APP_KEY`, and an `OPS_TOKEN` that protects the deploy URL. Run these in a terminal from the `backend` folder:

```powershell
# APP_KEY: copy the whole output, including "base64:"
php artisan key:generate --show

# OPS_TOKEN: 64 random hex characters
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Keep both values somewhere safe, such as a password manager. You will paste them in steps 3 and 5.

Never commit these values to git, and never reuse the `APP_KEY` from your development machine.

## Step 2: Create the database

In cPanel, go to **Databases → MySQL Databases**.

1. Under **Create New Database**, create a database, for example `USER_erp`.
2. Under **MySQL Users**, add a user, for example `USER_erp`, with a strong password.
3. Under **Add User To Database**, add the user to the database, and tick **ALL PRIVILEGES**. The migrations need the `TRIGGER` privilege, and ALL PRIVILEGES includes it.

Note the full database name, username and password. cPanel adds your username as a prefix to both names.

## Step 3: Create the Laravel `.env` file on the server

In cPanel, open **Files → File Manager**.

1. In `FTP_ROOT`, the folder that contains this domain's `public_html`, create the folder `rasamuthu`, and inside it a folder named `backend`. After the first deploy, this is the folder that contains `app`, `vendor` and `artisan`.
2. In `rasamuthu/backend`, create a file named `.env`. To see it again later, enable **Settings → Show Hidden Files**.
3. Paste in the following, replacing every `<...>` value:

```dotenv
APP_NAME="Rasamuthu Food ERP"
APP_ENV=production
APP_KEY=<APP_KEY from step 1>
APP_DEBUG=false
APP_URL=https://yourdomain/backend

APP_LOCALE=en
APP_FALLBACK_LOCALE=en
ERP_BUSINESS_TIMEZONE=Asia/Colombo
ERP_BASE_CURRENCY=LKR

LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=warning
LOG_API_REQUESTS=true

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=<USER_erp>
DB_USERNAME=<USER_erp>
DB_PASSWORD=<database password>

SESSION_DRIVER=database
CACHE_STORE=database
CACHE_PREFIX=erp_
QUEUE_CONNECTION=sync
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local

MAIL_MAILER=log

SANCTUM_TOKEN_EXPIRATION=10080

# Protects public/ops.php, which the deploy workflow calls. Must equal the GitHub secret OPS_TOKEN.
OPS_TOKEN=<OPS_TOKEN from step 1>
```

The deploy never uploads or overwrites this file. To change a setting later, edit it here in File Manager.

## Step 4: Set the PHP version

In cPanel, go to **Software → Select PHP Version** (or **MultiPHP Manager**). Set the domain to **PHP 8.4**, and enable the extensions listed in "Before you start".

## Step 5: Add the GitHub secrets and variable

On GitHub, open the repository and go to **Settings → Secrets and variables → Actions**.

On the **Secrets** tab, add these four repository secrets:

| Name | Value |
|---|---|
| `FTP_HOST` | Your FTP server, for example `ftp.yourdomain` or the server hostname the host gave you |
| `FTP_USERNAME` | An FTP account whose root is `FTP_ROOT`, the folder that contains the domain's `public_html` (not `public_html` itself) |
| `FTP_PASSWORD` | Its password |
| `OPS_TOKEN` | The same value as `OPS_TOKEN` in the server `.env` |

On the **Variables** tab, add this variable:

| Name | Value |
|---|---|
| `SITE_URL` | `https://yourdomain`, with no trailing slash |

You only need two more variables if your folders differ from this guide:

- `REMOTE_WEB_DIR`: the domain's document root. The default is `/public_html`. An addon domain usually has its own folder, for example `/yourdomain.com`.
- `REMOTE_APP_DIR`: the folder that holds the code. The default is `/rasamuthu`.

Both paths are relative to the FTP account's root.

## Step 6: First deploy (uploads files only)

Commit the deployment files and push to `main`. In the repository, open **Actions → Deploy to Production** to watch the run.

On this first run, the **backend job is expected to succeed**, because the health check at `/backend/up` does not need the database. The **frontend job will fail at "Smoke test"**, because the Node.js app is not set up yet. That is fine: the upload steps before it put the files in place for step 7.

If the backend job fails, see [Troubleshooting](#troubleshooting) before you continue.

## Step 7: Create the Node.js app

In cPanel, go to **Software → Setup Node.js App → Create Application**, and fill in:

| Field | Value |
|---|---|
| Node.js version | 20.9 or newer (22 recommended) |
| Application mode | Production |
| Application root | `rasamuthu/frontend` |
| Application URL | `yourdomain` with the path left empty (the site root) |
| Application startup file | `start.js` |

Under **Environment variables**, add:

| Name | Value |
|---|---|
| `API_BASE_URL` | `https://yourdomain/backend` |

Click **Create**, then **Restart**.

Do **not** click "Run NPM Install". The uploaded bundle already contains everything it needs.

cPanel writes a few `Passenger...` lines into `public_html/.htaccess` so the Node.js app answers the whole domain. The deploy adds `PassengerEnabled off` to `public_html/backend/.htaccess`, which gives `/backend` back to PHP.

## Step 8: First install (database, roles, first admin)

On GitHub, go to **Actions → Deploy to Production → Run workflow**, and fill in:

- Branch: `main`
- **First install**: ticked
- **admin_username**: the login you want, for example `admin`

This run:

1. uploads the code again;
2. runs **all** migrations;
3. runs the production seeders (reference data, roles and permissions; no demo data);
4. creates the super administrator.

When it finishes, open the step **"First install - migrate all, seed, create admin"**. Its output contains the line `Generated password (shown once, store it securely): ...`. Then:

1. Sign in at `https://yourdomain/login` with that username and password. The app makes you change the password straight away.
2. Delete the logs of this run: open the run, use the **⋯** menu, and choose **Delete all logs**.

Run "first install" only once. Later deploys apply new migrations automatically.

## Step 9: Cron job for the scheduler

The ERP runs scheduled tasks: nightly inventory reconciliation, and pruning of expired tokens and idempotency keys.

In cPanel, go to **Advanced → Cron Jobs**, choose **Once Per Minute**, and add this command:

```
/usr/local/bin/ea-php84 /home/USER/<FTP_ROOT folder>/rasamuthu/backend/artisan schedule:run >> /dev/null 2>&1
```

The PHP 8.4 path differs between hosts. Common ones are `/usr/local/bin/ea-php84`, `/opt/cpanel/ea-php84/root/usr/bin/php` and `/opt/alt/php84/usr/bin/php`. If you are not sure which one yours uses, ask the host.

## Step 10: Check that everything works

| Check | Expected |
|---|---|
| `https://yourdomain/backend/up` | Laravel's green "Application up" page |
| `https://yourdomain/backend/api/v1/...` (any endpoint, without a login) | A JSON response, for example `401 Unauthenticated`. You should not see an HTML error page. |
| `https://yourdomain/login` | The ERP sign-in page |
| Signing in and opening a few pages | Data loads |
| `https://yourdomain/backend/ops.php` (opened in a browser) | `{"error": "forbidden"}` |

## Mobile app

The workflow builds and publishes the Android app by itself. When a push changes anything under `Mobile/`, the **Build Android app** job:

1. runs the Flutter tests;
2. builds a release APK pointed at `SITE_URL/backend/api/v1`;
3. signs it with the release key.

The **Publish Android app** job then uploads the APK to `public_html/backend/downloads/mobile/`.

The web app's **Mobile Devices** page shows an **Android app** card with the latest version, a **Download APK** button and **Copy link**. Devices running an older build get an "Update to …" badge.

To publish without changing the app, run the workflow by hand with **Build mobile app** ticked.

### One-time: the signing key

Android installs an update only if it is signed with the same key as the installed app. Create one key and keep it forever:

```powershell
keytool -genkeypair -v -keystore rasamuthu-release.jks -storetype PKCS12 -alias rasamuthu `
  -keyalg RSA -keysize 4096 -validity 10000 -dname "CN=Rasamuthu ERP, O=Codeplay Studios, C=LK"
```

Then add three repository secrets:

| Secret | Value |
|---|---|
| `ANDROID_KEYSTORE_BASE64` | The keystore as base64. In PowerShell: `[Convert]::ToBase64String([IO.File]::ReadAllBytes("rasamuthu-release.jks"))` |
| `ANDROID_KEYSTORE_PASSWORD` | The keystore password (also used as the key password) |
| `ANDROID_KEY_ALIAS` | `rasamuthu` |

Back up the `.jks` file and its password somewhere safe, outside the repository. If the key is lost, every phone has to uninstall the app (which loses data not yet synced) and install it again.

### Version numbers

- The version name comes from `version:` in `Mobile/pubspec.yaml`, for example `1.0.0`.
- The build number is the workflow run number, so it only goes up.

The app reports itself as, for example, `1.0.0+57`. This is what the Mobile Devices page compares.

### Local builds

On a developer machine without `Mobile/android/key.properties`, release builds fall back to the debug key. Such an APK cannot be installed over a published one. Building by hand is still possible:

```
flutter build apk --release --dart-define=API_BASE_URL=https://yourdomain/backend/api/v1
```

The address must use `https://`. Register the device in the web app (**Mobile Devices**) the same way you do in development.

## Day-to-day use

- **Deploying:** push to `main`. The backend deploys first (code, cache clearing, new migrations), then the web app (upload, then restart).
- **Migrations:** only migration files **added or changed in that push** run. A failed migration shows a yellow warning in the run, and the deploy carries on. Fix the migration and push again.
- **Seeders** never run on a normal deploy.
- **Settings:** edit `FTP_ROOT/rasamuthu/backend/.env` in File Manager. Then push again, or rerun the latest workflow run, to clear the config cache.
- **Restarting the web app:** use the **Restart** button in Setup Node.js App.

## Troubleshooting

| Symptom | Likely cause and fix |
|---|---|
| "Create storage directories" fails with HTTP 403 | Laravel did not find a matching `OPS_TOKEN`. Either `.env` is not in `FTP_ROOT/rasamuthu/backend` (next to `artisan`), or its `OPS_TOKEN` differs from the GitHub secret, or the token is shorter than 32 characters. |
| Same step fails with HTTP 404 | The files went to a folder the domain does not serve. The domain's Document Root must be `FTP_ROOT/public_html`; see "How it fits on one domain". |
| Same step fails with HTTP 500 | Usually the PHP version is not 8.4, a PHP extension is missing, or `.env` is missing or has a typo. Read `FTP_ROOT/rasamuthu/backend/storage/logs/laravel-*.log`, or the `error_log` file in `public_html/backend`. |
| `/backend/...` shows the Next.js 404 page | The host ignored `PassengerEnabled off`. Ask the host to allow it, or move the API to a subdomain such as `api.yourdomain`. |
| `/backend/...` returns 500 "Internal Server Error" right after the first deploy | The host does not allow `PassengerEnabled` in `.htaccess`. Delete the first three lines of `public_html/backend/.htaccess` and ask the host how to exclude a folder from the Node.js app. |
| First install fails on `CREATE TRIGGER` | The database user lacks the TRIGGER privilege, or binary logging requires SUPER. Re-grant ALL PRIVILEGES (step 2). If it still fails, ask the host to set `log_bin_trust_function_creators=1`, or to move you to MySQL 8. |
| The web app shows "The ERP server is not reachable" | `API_BASE_URL` in the Node.js app is wrong, or the host blocks the server from calling its own domain. Try `https://yourdomain/backend` in a browser, then restart the Node.js app. |
| The Node.js app will not start | Open the app's `stderr.log` in `FTP_ROOT/rasamuthu/frontend`. Check that the startup file is `start.js`, the Node version is 20.9 or newer, and that "Run NPM Install" was not used. If it was, delete the `node_modules` link in `FTP_ROOT/rasamuthu/frontend` and restart. |
| FTP step fails with "Timeout (control socket)" | A temporary host problem. Rerun the failed jobs. The upload resumes. |
| A migration warning in a normal deploy | Read the JSON output above the warning, fix the migration, and push again. |

## Security notes

- `ops.php` refuses every request unless the `X-Ops-Token` header matches `OPS_TOKEN`. It never accepts the token in the URL. To rotate the token, change it in the server `.env` and in the GitHub secret, at the same time.
- Laravel's code and `.env` live outside `public_html`, so the web server never serves them.
- `ssl:verify-certificate no` in the workflow accepts the FTP server's certificate without checking it, because many shared hosts use a certificate issued for the server's own hostname rather than your domain. If your host's certificate matches `FTP_HOST`, change it to `yes` in both "Configure lftp" steps.
