# Prototype Implementation Report — Wellawaya Integrated ERP

**Prepared by:** CodePlay Studios
**Date:** 11 December 2026
**Location:** `G:\React\Wellawaya-ERP-Prototype` (a sibling of the reference project, not inside it)
**Status:** Historical. This report describes the first, browser-only prototype. The app now runs against the Laravel API; see [section 8](#8-update-connected-to-the-laravel-backend) and the [README](../README.md).

---

## 1. Summary

The prototype is a working, browser-only version of the Wellawaya ERP screens that matter most for the first client review: the dashboard, customer and product master data, goods received notes (GRNs) and sales invoices, with inventory, finance and settings views supporting them. All workflows run on fictional sample data kept in the browser. Creating, editing, posting and resetting records works end to end, and stock levels, outstanding balances and dashboard figures update consistently.

The visual language follows the ABSL-Financial reference project (navy sidebar, blue accent, uppercase eyebrow labels, pill status badges, tabular figures) and fixes the weaknesses recorded in [REFERENCE_DESIGN_ANALYSIS.md](REFERENCE_DESIGN_ANALYSIS.md).

## 2. Reference project — what was inspected

Inspection was read-only. Files read (all under `G:\React\ABSL-Financial\frontend` unless stated):

- `package.json`, `index.html`, `vite.config.ts`, `src/main.tsx`
- `src/theme.css` — tokens, utilities, responsive and print rules
- `src/components/Shell.tsx`, `ui.tsx`, `charts.tsx`, `Icon.tsx` (header), `DetailSummary.tsx`, `Notify.tsx` (scanned)
- `src/screens/Dashboard.tsx`, `Login.tsx`, `Customers.tsx` (scanned)
- `src/data.ts` (scanned)
- Root image `WhatsApp Image 2026-07-22 at 18.15.45.jpeg` (photo of a legacy desktop system, used as background only)

No code was copied. Every component in the prototype was written from scratch.

## 3. Design

### Reused from the reference

- Dark navy sidebar on a light working surface, grouped navigation with uppercase section labels
- Blue accent and the same hues for success, warning, danger and info, expressed in OKLCH tokens
- Outfit for titles and KPI figures, JetBrains Mono for codes and document numbers
- KPI tiles with tinted icon badges, card panels with header and action link, pill status badges
- Dense, right-aligned numeric tables; hand-written SVG charts; print styles for documents
- Sri Lankan date order (dd/mm/yyyy) and LKR formatting

### Improvements over the reference

| Reference weakness | What the prototype does |
|---|---|
| Inline styles repeated everywhere | Tailwind CSS 4 utilities on top of one token file (`src/app/globals.css`), shared components in `src/components/ui` |
| Fonts referenced but never loaded | Inter, Outfit and JetBrains Mono loaded with `next/font` |
| Weak or missing focus outlines | Visible 2 px focus ring on every interactive element; skip-to-content link |
| Faint text below WCAG AA | Muted and subtle text tokens chosen for AA contrast at their sizes |
| Monospace for all figures | Inter with tabular numerals for figures; monospace only for codes |
| Sorting by rendered text | Typed table columns with explicit sort values |
| Prev/Next-only pagination | Page-size choice (10/20/50), "1–10 of 48" record range and "Page 1 of 5" position |
| Desktop-style window controls in dialogs | Standard dialogs and drawers: Esc to close, focus trapped inside, focus returned afterwards, stacked overlays handled correctly |
| Errors only as a banner | Per-field validation messages, required markers, help text |
| Heavy decorative effects | Restrained surfaces; motion limited to short fades and slides, disabled for users who prefer reduced motion |
| Dark theme by default | Light theme by default, dark theme available and remembered |
| Unexplained "SOON" items | Every navigation item opens a working screen; view-only screens say so on the page |

Responsive behaviour: the sidebar collapses to icons on desktop (remembered), becomes an off-canvas drawer below 1024 px (hidden from keyboard and screen readers when closed), forms stack on small screens, and wide tables scroll inside their card rather than the page.

## 4. Functional modules

| Module | Route | What works |
|---|---|---|
| Dashboard | `/` | Today's sales vs yesterday, month-to-date sales vs the same period last month, stock value at cost, product and customer counts, sales/purchases chart (30 days or 12 months), stock value donut by category with in/low/out counts, recent invoices, low-stock products, recent GRNs, activity feed |
| Customers | `/customers` | List with search (name, code, phone, city), filters (category, payment terms, status), sorting, pagination, CSV export, credit-usage meter; add/edit dialog with validation (required fields, Sri Lankan 10-digit phone, email format, duplicate name, credit rules); details drawer with credit position, contact details and recent invoices; activate/deactivate; delete (blocked when the customer has invoices); "New invoice" shortcut |
| Products | `/products` | List with search, category/status/stock-level filters, CSV export; add/edit with SKU generator, unique SKU check, cost and selling price (price must not be below cost), margin hint, unit of measure, demo tax category, reorder level, optional opening stock into a chosen warehouse; details drawer with stock by warehouse and recent movements; activate/deactivate; delete (blocked when used on documents) |
| Categories, Suppliers, Warehouses, Vehicles, Sales Representatives | `/categories`, `/suppliers`, `/warehouses`, `/vehicles`, `/sales-reps` | View-only lists with search, filters, sorting and detail drawers (product counts, purchase totals, stock value per warehouse, insurance expiry for vehicles, month-to-date sales vs target for reps) |
| Stock Overview | `/inventory/stock` | Stock per product across all warehouses, value at cost, level badges, low/out filter (also reachable from the dashboard) |
| Stock by Warehouse | `/inventory/by-warehouse` | Per-warehouse tabs with quantities and values |
| Stock Movements | `/inventory/movements` | Ledger of opening, GRN and sale movements with running balance and links to source documents |
| Goods Received Notes | `/purchasing/grn` | List with stats and filters (status, supplier, warehouse, date range); editor with supplier, warehouse, supplier reference, product type-ahead, quantity, unit cost, line totals, subtotal, synthetic tax, notes; save draft, edit draft, delete draft, post (adds stock and writes movements); document view and A4 print layout |
| Purchase History | `/purchasing/history` | Posted GRNs by supplier and period |
| Sales Invoices | `/sales/invoices` | List with stats and filters; editor with customer, warehouse, date, sales rep, cash/credit (credit disabled for cash-only customers), product type-ahead showing stock in the chosen warehouse, quantity, customer price tier, discount up to the tier maximum, synthetic tax, totals, notes; stock shortage blocking; credit panel showing limit, outstanding and position after the invoice, with a "Demonstration credit limit exceeded" warning and an explicit override confirmation; save draft, post (deducts stock, adds credit to outstanding); document view and A4 print layout |
| Invoice History | `/sales/history` | All invoices with filters, linking to the document view |
| Customer Outstanding Summary | `/finance/outstanding` | Outstanding per customer with ageing (current, 1–30, 31–60, over 60 days) and totals |
| Basic Financial Overview | `/finance/overview` | 12-month net sales, purchases, estimated cost of sales and gross margin by month; cash vs credit split; synthetic tax summary |
| Business Information | `/settings/business` | Editable business details used on printed documents; demo data statistics; reset demo data |
| User Profile | `/settings/profile` | Editable display name and contact details; notice that there is no real authentication |

## 5. Mock data

- **Separate layer.** Types (`src/lib/types.ts`), seed generator (`src/lib/mock/seed.ts`), store (`src/lib/mock/store.ts`) and business rules (`src/lib/services/`) are independent of the screens, so the store can later be swapped for API calls.
- **Deterministic seed.** A seeded random generator builds the same data set every time, relative to today's date: 9 categories, 32 products (one inactive), 22 customers across Uva-region towns, 7 suppliers marked "(Demo)", 3 warehouses, 6 vehicles, 5 sales representatives, and about a year of history — roughly 87 GRNs, 950 invoices and 3,000 stock movements. Stock never goes negative; six products start at or below reorder level and one customer starts over their credit limit, so the warnings can be demonstrated.
- **Sri Lankan context.** LKR currency, dd/mm/yyyy dates, local towns and 10-digit phone numbers. All names are fictional and all email addresses use `example.com`.
- **Synthetic tax.** Demo Tax A 10%, Demo Tax B 5% and Exempt 0%. Every screen and printed document that shows tax carries the note "Tax figures use synthetic demonstration rates. They are not Sri Lankan VAT or SSCL rates." Printed invoices also state they are not valid tax invoices.
- **Price tiers.** Retail list price (max discount 5%), Wholesale −5% (10%), Distributor −8% (12%), Institutional −3% (7%). Also demonstration values.
- **Persistence.** Saved to `localStorage` under `wellawaya-erp-demo:v1`, kept across refreshes and synchronised between open tabs. Corrupt or outdated data is replaced with fresh sample data and the user is told.
- **Consistent posting.** Posting a GRN or invoice updates stock per warehouse, writes stock movements with running balances, updates outstanding balances, the dashboard and the activity feed. Drafts change nothing until posted. Posted documents cannot be edited or deleted.
- **Reset.** "Reset demo data" in the user menu and on the Business Information page, with a confirmation dialog.
- **No sensitive data.** No passwords, real customer information or real financial data are stored.

## 6. Verification

All checks were run on 11 December 2026 against the production build.

| Check | Command | Result |
|---|---|---|
| Type check | `npx tsc --noEmit` | Passed, no errors |
| Lint | `npx eslint .` | Passed, no warnings or errors |
| Production build | `npx next build` | Passed — 20 screens plus the not-found page, all pre-rendered as static content |
| Browser tests | Throwaway Playwright script (kept outside the project) driving Chrome against `next start` | **58 of 58 checks passed** |

Browser checks covered:

- **Dashboard:** KPIs and chart render; 30-day / 12-month toggle.
- **Customer creation:** empty submit shows 5 field errors; invalid phone rejected; new customer saved (C-1023); found by search; edit persisted.
- **Product creation:** selling price below cost rejected; product saved with opening stock of 50 (WL-RIC-033).
- **GRN creation and posting:** empty post blocked; negative quantity rejected; 25 × 880.00 + synthetic 10% = LKR 24,200.00; posted GRN raised stock from 50 to 75 and wrote a stock movement; a draft GRN left stock unchanged.
- **Invoice creation and posting:** customer preselected from the customer drawer with credit panel; quantity above available stock blocked; discount above the tier maximum rejected; 10 × 997.50 (wholesale tier) − 5% discount + synthetic 10% tax = LKR 10,423.88; posted invoice reduced stock from 75 to 65; credit invoice added to outstanding; credit-limit warning shown for an over-limit customer.
- **Persistence:** data survives a page refresh.
- **Navigation:** all 16 other routes render, including the not-found page; sidebar link returns from a document to its list.
- **Reset:** reset restores the original data set.
- **Theme:** dark theme persists across reloads.
- **Responsive layouts:** no page-level horizontal overflow at 390 px (mobile), 820 px (tablet) and 1280 px (laptop) on the dashboard, Customers, New invoice and GRN list; mobile navigation drawer opens, navigates and closes.
- **Print:** invoice document renders in print media with navigation hidden; A4 PDF generated and reviewed.

The only console message during the run was the expected 404 from the deliberate visit to a missing page.

Issues found and fixed during verification: page-level horizontal scrolling on small screens (caused by visually hidden table labels escaping their scroll container), the closed mobile drawer remaining reachable by keyboard, an accessibility label placed on the wrong element, overlapping Esc handling between a drawer and a dialog, and dashboard recent lists ordered by creation time instead of document date and number.

### Reference project left unchanged

A listing of every file and folder in `G:\React\ABSL-Financial` (path, size and modification time; 21,645 entries) was taken before any work began and again at the end. The two listings are identical. No command was run inside the reference project other than read-only listing and file reads; its Git repository was not queried or changed.

## 7. Known limitations and placeholders

- **No backend.** No API, database, Laravel backend or external service is called. The prototype does not update the real ERP database.
- **No authentication.** The "Demo Administrator" profile is a label; there are no passwords, roles or permissions.
- **View-only master lists.** Categories, Suppliers, Warehouses, Vehicles and Sales Representatives can be searched and inspected but not edited in this version.
- **Not included yet:** customer receipts and payment allocation, supplier payments, purchase orders, returns and credit notes, stock adjustments and transfers, audit trail, multi-user data. Outstanding balances fall only through seeded settlements.
- **Synthetic figures.** Tax rates, price tiers and discount limits are demonstration values to be replaced with confirmed business rules.
- **Per-browser data.** Each browser holds its own copy; clearing site data resets it.
- **Native date inputs** display in the browser's own locale (for example mm/dd/yyyy on an English (US) browser), while all other dates use dd/mm/yyyy.
- **Not deployed.** Runs locally only.

## 8. Update: connected to the Laravel backend

**Date:** 11 December 2026. **Location:** `frontend/`, next to `backend/` in the same repository.

The mock data layer (`lib/mock`, `lib/services`, `lib/calc.ts`, `lib/types.ts`), the demonstration banner, the reset action and the synthetic tax rates were removed. Every screen now reads and writes the ERP through `/api/v1`:

- **Session.** Sign-in goes through a Next.js route that stores the Sanctum token in an `httpOnly` cookie. A second route forwards API calls with the bearer token. The browser never holds the token and never calls the backend directly.
- **Permissions.** The menu and the action buttons follow the user's permissions from `auth/me`. The backend enforces them again on every request.
- **Calculations.** Prices, discounts, taxes, document totals, stock costs and credit decisions come from the backend. The invoice editor shows a pre-tax estimate only.

Backend changes made for the client:

| Change | Why |
|---|---|
| New goods received note API (`purchasing/grns`: list, create draft, show, update draft, post, cancel draft) on the existing tables, permissions and numbering. Posting records `purchase_receipt` movements and a journal (Dr inventory, Cr goods received not invoiced). | GRNs had tables but no service or endpoints. |
| `PublicIdInput` lets sales invoice creation, the invoice list filters and the inventory filters accept ULIDs as well as integer ids. | Resources expose only ULIDs (ADR-0002). |
| Invoice resource returns the warehouse, notes and each line's product ULID. Inventory balances and movements, and the receivables ageing rows, return ULIDs. | The client needs public references to link records. |

Verification on 11 December 2026: `tsc`, ESLint and `next build` clean; backend suite all passing, including 9 new GRN tests and 2 new invoice tests for ULID references.

