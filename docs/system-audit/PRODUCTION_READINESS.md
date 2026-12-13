# Production Readiness

**Date:** 2026-12-13 · **Sources:** `.github/workflows/deploy.yml`, `backend/public/ops.php`, `backend/bootstrap/app.php`, `backend/.env.example`, `docs/deployment/*`, `Mobile/android/app/build.gradle.kts`. Nothing was deployed or configured.

Legend: **Implemented** (in the repository) · **Documented only** · **Missing** · **Needs verification** (depends on the hosting account)

| Area | State | Evidence and notes |
|---|---|---|
| Deployment process | Implemented | GitHub Actions to cPanel over FTP (lftp): backend (`composer install --no-dev`, `composer audit`), frontend (`npm ci`, `npm audit`, `next build`, smoke test), mobile APK build and publish. Health check on `/up`. |
| Pre-deploy test gate | **Missing** | The workflow does not run PHPUnit, Larastan or Pint. The frontend has no tests. Only `flutter test` runs. |
| Migrations on deploy | Implemented, risky | Run through `ops.php?action=migrate` **only when the push added migration files**, with `continue-on-error`. A failed migration still deploys the new code against the old schema. |
| Rollback | **Missing** | No release directories or symlink switch. FTP overwrites in place. Migrations have `down()`, but nothing triggers them. |
| Environment configuration | Needs verification | `.env` lives on the server. `.env.example` defaults: `LOG_LEVEL=debug`, `LOG_API_REQUESTS=true`, `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`. Confirm production uses `APP_DEBUG=false`, `LOG_LEVEL` ≥ warning, HTTPS URLs and a strong `OPS_TOKEN`. |
| Redis | Needs verification | `predis/predis` is required. Earlier reports mention Redis. Availability on cPanel is unknown. The example env uses the database cache. |
| Scheduler | Implemented in code; cron needs verification | `bootstrap/app.php`: inventory reconcile 01:30, `sanctum:prune-expired`, idempotency-key purge (hourly), GPS purge. Needs `* * * * * php artisan schedule:run` in cPanel cron. |
| Queue workers | Not needed today | Sync runs synchronously (200-item cap). If queues are introduced, cPanel needs a supervisor or a cron-driven `queue:work --stop-when-empty`. |
| Logging | Implemented | Daily log stack, request ids, structured API log |
| Error monitoring | **Missing** | No Sentry or similar. No alert on a failed inventory reconciliation. |
| Database backups | **Missing** | Nothing automated in the repository. cPanel backups need checking (frequency, retention, off-site copy). |
| Backup restore test | **Missing** | No restore drill documented |
| Database security | Needs verification | The audit triggers need `log_bin_trust_function_creators` (DB-08). Least-privilege DB user. Remote MySQL access closed. |
| HTTPS | Needs verification | Mobile `AppConfig.usesHttps` checks the build URL. The CI build passes `API_BASE_URL`. Server TLS depends on cPanel AutoSSL. The session cookie is `secure` in production. |
| Rate limiting | Implemented | `api` 240/min per user; `login` throttle; `sync` 60/min per device header (SEC-14) |
| Secrets management | Partial | GitHub secrets for FTP, OPS_TOKEN and the keystore. **A credential file is committed to the repository (SEC-01).** |
| File storage | Minimal | No uploads yet. `ops.php?action=fix-storage` creates the directories. |
| Mobile APK signing | Implemented | CI requires `ANDROID_KEYSTORE_*` secrets and never falls back to the debug key. **The keystore needs a backup.** Losing it blocks updates. |
| App update process | Partial | APK and `latest.json` are published for the ERP download card. No in-app update check, minimum version or forced upgrade. `mobile_devices.app_version` is recorded at sync. |
| GPS data retention | Implemented, value unapproved | `ERP_GPS_RETENTION_DAYS` = 365 with a scheduled purge. Needs a privacy decision (BD-21). |
| Audit-log retention | **Missing** | Append-only. No retention policy or archiving (BD-22). |
| Data retention (general) | **Missing** | No policy |
| Disaster recovery | **Missing** | No RPO/RTO, no runbook |
| Operational documentation | Partial | `docs/deployment/CPANEL_DEPLOYMENT.md`, `DEPLOYMENT_GUIDE.md`, `Mobile/docs/LOCAL_DEMO_SETUP.md`. No user manuals and no operations runbook. |
| User training | **Missing** | — |
| Maintenance endpoint | Implemented, see SEC-08 | `ops.php` should be locked down after the first install |

## Overall assessment

**Not production-ready.** The deployment *mechanics* exist. The *safety net* does not:

- no test gate before deploy;
- no backups or restore drill;
- no monitoring;
- no rollback;
- a committed credential file;
- tax rates and the chart of accounts not yet approved.

These are Stage 10 items, except that SEC-01 and the CI test gate should be done in Stage 1.
