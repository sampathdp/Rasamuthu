# Wellawaya Integrated ERP — Web Client

The browser front end of the Wellawaya Integrated ERP, built by CodePlay Studios. It reads and writes all data through the Laravel API in [`../backend`](../backend). It keeps no business data of its own.

## Requirements

- Node.js 20.9 or newer (tested with Node 24) and npm
- PHP on your `PATH` and the backend set up once (see [`../docs/development/DEVELOPMENT_GUIDE.md`](../docs/development/DEVELOPMENT_GUIDE.md)): local MySQL database created, migrated and seeded. `npm run dev` starts the backend for you.
- A user account. Create the first administrator on the backend with `php artisan erp:create-admin`. The command asks for the password itself, so it never appears in your shell history.

## Run it

First run only, in `../backend` (local MySQL on port 3306 with the `wellawaya_erp` database; see the Development Guide):

```bash
composer install
php artisan migrate --seed
php artisan erp:create-admin --username=<your-name>
```

Then, in this folder:

```bash
cp .env.example .env.local            # first run only; API_BASE_URL=http://127.0.0.1:8010
npm install                           # first run only
npm run dev                           # starts the API and the web app together
```

`npm run dev` starts `php artisan serve` on the port in `API_BASE_URL` and `next dev` together, with their output prefixed `[api]` and `[web]`. Open the address `[web]` prints (http://localhost:3000, or the next free port). Ctrl+C stops both.

- If the ERP API is already running at `API_BASE_URL`, it is reused rather than started twice.
- If a different application answers on that port, the script stops with a message. Pick a free port in `.env.local`.
- If `API_BASE_URL` points to another machine, only the web app starts.
- `npm run dev:web` starts the web app alone.

Sign in with the account you created. Users who must change their password can do it under **Settings → User Profile**.

Production build: `npm run build`, then `npm run start`. Checks: `npm run lint` and `npm run typecheck`.

## Configuration

| Variable | Where | Meaning |
|---|---|---|
| `API_BASE_URL` | `.env.local` (server only) | Base URL of the Laravel backend, without `/api/v1`. Default `http://127.0.0.1:8010`. |

Port 8010 is the default because other local projects often use 8000. On Windows a second `php artisan serve` on a busy port can still start, and requests then reach the other app; `npm run dev` checks for this before starting. Restart `npm run dev` after changing the variable.

`API_BASE_URL` is read only on the Next.js server. The browser never calls the backend directly, so the backend needs no CORS configuration for this client.

## How it talks to the backend

```
Browser ──► Next.js (this app) ──► Laravel /api/v1
            /api/session            auth/login, auth/me, auth/logout
            /api/v1/<path>          any v1 endpoint, with the bearer token added
```

- **Sign-in.** `POST /api/session` calls `auth/login` and stores the Sanctum token in an `httpOnly`, `SameSite=Lax` cookie (`erp_session`; `Secure` in production). The token is never exposed to page scripts. `GET /api/session` returns the user and permissions from `auth/me`. `DELETE /api/session` revokes the token and clears the cookie.
- **API calls.** `/api/v1/[...path]` forwards the method, query, body, `Idempotency-Key` and `X-Request-Id` headers to the backend with `Authorization: Bearer <token>`. A 401 clears the cookie, and the page sends the user to `/login`.
- **Route protection.** `src/proxy.ts` sends visitors without a session cookie to `/login?next=…`. The backend still authorises every request.
- **Permissions.** The menu and the action buttons follow the permissions returned by `auth/me`. They are a convenience only: the backend enforces every permission again.
- **Writes.** Every POST, PUT, PATCH and DELETE carries a fresh `Idempotency-Key`. Validation errors (`VALIDATION_FAILED`) are shown next to the matching fields.
- **Money and quantities** arrive as decimal strings. They are parsed only for display. Prices, discounts, taxes, totals, stock costs and credit decisions are calculated by the backend. The invoice editor shows a pre-tax estimate from `pricing/price-lookup`, and the saved invoice shows the server's figures.

## Screens and endpoints

| Area | Screens | Main endpoints |
|---|---|---|
| Overview | Dashboard | `reports/sales-summary`, `inventory/balances`, `sales/invoices`, `purchasing/grns`, `reports/receivables-aging` |
| Master data | Customers and Products (create, edit, activate or deactivate; customer credit terms); Categories, Suppliers, Warehouses, Vehicles, Sales Representatives (read-only) | `master-data/…`, `pricing/prices` |
| Inventory | Stock Overview, Stock by Warehouse, Stock Movements | `inventory/balances`, `inventory/movements` |
| Purchasing | Goods Received Notes (draft, edit, post, cancel, print); Purchase History | `purchasing/grns` |
| Sales | Sales Invoices (create as draft or posted, post, cancel draft, reverse, print); Invoice History | `sales/invoices`, `pricing/price-lookup`, `commercial/customers/{id}/credit-check` |
| Finance | Customer Outstanding (ageing as of any date); Financial Overview | `reports/receivables-aging`, `reports/sales-summary` |
| Settings | Business & Branches (edit with `settings.manage`); User Profile and password change | `master-data/branches`, `auth/me`, `auth/change-password` |

## Project layout

```
src/
  app/                 Routes, plus api/session and api/v1/[...path] (the server-side bridge)
  proxy.ts             Redirects signed-out visitors to /login
  components/          UI kit, charts, layout (sidebar, top bar), ERP pieces (product picker, printable document, cancel dialog)
  features/            Screens grouped by module
  lib/
    server/backend.ts  Backend URL, session cookie settings (server only)
    api/client.ts      Fetch wrapper: errors, idempotency keys, paging helper
    api/query.ts       Small client cache with invalidation by API path
    api/resources.ts   Hooks for reference lists, stock balances, prices and ageing
    api/types.ts       Response shapes of the v1 API
    session.tsx        Signed-in user and permission checks
    format.ts          LKR money, dd/mm/yyyy dates, number formatting
```

## Known limitations

- Invoice drafts cannot be edited (the API has no update endpoint). Cancel the draft and create a new invoice.
- Reference lists (customers, products and the like) are loaded in full and cached for 30 seconds. This suits the expected data size. Very large lists would need server-side search.
- Movement, invoice and GRN lists load at most the latest 1,000 rows for the selected filters.
- Receipts, credit notes, stock adjustments and transfers, expenses and the accounting screens exist in the API but have no screens here yet.
- The company name on printed documents comes from `COMPANY_NAME` in `src/lib/config.ts`. Branch address and phone come from the API.
