# Rasamuthu Integrated ERP — Web Client

The browser front end of the Rasamuthu Integrated ERP, built by CodePlay Studios. It reads and writes all data through the Laravel API in [`../backend`](../backend). It keeps no business data of its own.

## Requirements

- Node.js 20.9 or newer (tested with Node 24) and npm
- PHP on your `PATH` and the backend set up once (see [`../docs/development/DEVELOPMENT_GUIDE.md`](../docs/development/DEVELOPMENT_GUIDE.md)): local MySQL database created, migrated and seeded. `npm run dev` starts the backend for you.
- A user account. Create the first administrator on the backend with `php artisan erp:create-admin`. The command asks for the password itself, so it never appears in your shell history.

## Run it

First run only, in `../backend` (local MySQL on port 3306 with the `rasamuthu_erp` database; see the Development Guide):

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
| `API_BASE_URL` | `.env.local` (`next dev` only) | Base URL of the Laravel backend, without `/api/v1`. Default `http://127.0.0.1:8010`. `next dev` forwards `/api/v1/*` there. |
| `STATIC_EXPORT` | build environment | `1` writes the static site to `out/` (the deploy workflow sets it). |
| `NEXT_PUBLIC_API_BASE_URL` | build environment | Optional API origin for a build served from another host. Empty (default) means same origin. |

Port 8010 is the default because other local projects often use 8000. On Windows a second `php artisan serve` on a busy port can still start, and requests then reach the other app; `npm run dev` checks for this before starting. Restart `npm run dev` after changing the variable.

In production the site is a static export served by Apache on the same origin as the Laravel API (`/api/v1`), so no CORS configuration is needed. In `next dev` a rewrite makes the dev server look like that same origin.

## How it talks to the backend

```
Browser (static site) ──► Laravel /api/v1   (same origin; the bearer token is added by src/lib/api/client.ts)
```

- **Sign-in.** The login page calls `auth/login` and keeps the Sanctum token in `localStorage` (`src/lib/api/token.ts`). `auth/me` returns the user and permissions; sign-out revokes the token with `auth/logout` and clears it. Because the token is readable by page scripts, keep the site free of third-party scripts.
- **API calls.** `src/lib/api/client.ts` sends every request with `Authorization: Bearer <token>`. A 401 clears the token and sends the user to `/login`. Files (report exports, deposit slips) are fetched with the token and saved or opened from a blob, since a plain link cannot carry the header.
- **Route protection.** `AppShell` sends visitors without a stored token to `/login/?next=…`. There is no server to do it in a static site; the backend still authorises every request.
- **Dynamic routes.** `/reports/[group]` and `/reports/[group]/[key]` are exported once with the placeholder `_`; the generated `.htaccess` serves that page for any value and the page reads the real value from the address (`src/lib/use-path.ts`). Do not add more `[param]` routes without reading the address the same way, and avoid server-only features (route handlers, middleware/proxy, cookies, `headers()`) which a static export cannot use.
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
  app/                 Routes
  components/          UI kit, charts, layout (sidebar, top bar), ERP pieces (product picker, printable document, cancel dialog)
  features/            Screens grouped by module
  lib/
    api/token.ts       Stored API token
    api/client.ts      Fetch wrapper: bearer token, errors, idempotency keys, paging helper, file download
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
