# Phase 2.2 Implementation Plan: Pricing, Tax Configuration and Commercial Rules

**Date:** 2026-12-11 · **Scope:** backend only · **Inputs:** [COMPLETION_REPORT.md](COMPLETION_REPORT.md), [PHASE2_MASTER_DATA_AUDIT.md](PHASE2_MASTER_DATA_AUDIT.md), [PHASE2_1_COMPLETION_REPORT.md](PHASE2_1_COMPLETION_REPORT.md), the code under `backend/` and the baseline test run (140 tests, 844 assertions, all passing on 2026-12-11).

This plan was written after reviewing the code, not only the design documents. Everything listed under "Existing" was read in the source.

## 1. What already exists

### Pricing

| Item | State |
|---|---|
| `price_lists` | Code, name, `currency_code`, `prices_include_tax`, `is_default`, `is_active`, ULID (added in 2.1). No branch column. |
| `product_prices` | `price_list_id`, `product_id`, `unit_id`, `price` DECIMAL(18,4), `minimum_price`, `effective_from`, `effective_to`, user stamps. UNIQUE (list, product, unit, effective_from). CHECK on non-negative prices. **No ULID and no status column.** |
| `customers.price_list_id`, `customer_categories.default_price_list_id` | Columns exist. Only the customer's list is used by sales today. |
| `PriceResolver::resolve` | Uses the given price list, or the default list when none is given. It picks the price whose window contains the date, and the latest `effective_from` wins if windows overlap. If the chosen list has no price, it returns `null`. It does not fall back to the default list. |
| `SalesInvoiceService` | Price list = the document's `price_list_id`, else the customer's `price_list_id`, else the default list. Web requests may send `unit_price` (checked against `minimum_price`). Mobile prices always come from the server. Each line stores `unit_price`, so later price changes never alter an invoice. |
| API | Read-only `GET master-data/price-lists`. There is no API to maintain prices. |

### Discounts and free issues

| Item | State |
|---|---|
| Line discounts | `discount_percent` or `discount_amount` per line. Cannot be negative or more than the line amount. **No limit and no authorisation.** |
| Invoice discount | Spread over the chargeable lines in proportion to their value. The last line absorbs the rounding. |
| `free_issue_schemes` | The table exists (buy X get Y, validity). No service uses it. Free-issue lines are flagged by the client (`is_free_issue`). |
| Accounting | Discounts are debited to `sales_discounts`. Free issues are posted at cost to `free_issue_expense`. Both are Phase 1 treatments **awaiting business confirmation**. |

### Tax

| Item | State |
|---|---|
| `tax_types` | Seeded VAT and SSCL (no rates): `applies_to`, `calculation_order`, `is_compound`, `is_recoverable`, output / input / expense accounts, `is_active`. **No ULID.** |
| `tax_categories` | Seeded STANDARD, ZERO_RATED and EXEMPT. ULID added in 2.1. |
| `tax_rates` | DECIMAL(9,4) rate, effective dates, `legal_reference`, `approved_by` (never filled), user stamps. UNIQUE (type, category, effective_from). CHECKs on range and dates. **No ULID. Nothing marks a rate as approved.** |
| `TaxCalculator` | Effective-dated. Exclusive and inclusive (the last component absorbs rounding). Compound taxes use `calculation_order`. If periods overlap, the latest `effective_from` wins. **If no rate applies, the result is 0 tax.** This is silent, even for a category that should be taxed. |
| Posted history | `sales_invoice_item_taxes` stores the tax type, rate id, rate, taxable amount and tax per line. `tax_transactions` is append-only (triggers). |
| API | Read-only `GET master-data/tax-categories`. There is no API to maintain tax types, categories or rates, and no calculation preview. |

### Commercial controls

| Item | State |
|---|---|
| Credit limit | Checked when a credit invoice is posted, under a lock on the customer row. Exposure = AR sub-ledger balance + this invoice. `sales.credit_limit.override` bypasses the check, and the override is audited. |
| Credit days | `customers.credit_days` sets the due date. `payment_terms.due_days` is stored separately. The relationship between them is unconfirmed (2.1 decision 3). |
| Sale eligibility | Product must be active and `is_sellable`. Customer must be active. |
| Purchase eligibility | `products.is_purchasable` exists. Purchasing workflows are not implemented. |

### Permissions

`tax.view` and `tax.manage` exist but no route uses them. There are no pricing permissions and no discount override permission. The project authorises with route-level `can:` middleware plus checks inside services. It has **no Laravel Policy classes** (ADR-0007). This phase follows that convention.

## 2. Gaps

1. No API to maintain price lists or prices. Prices have no status, no public id and no history endpoint.
2. No overlap control on prices. Overlapping windows silently resolve to the latest.
3. Price resolution cannot explain which rule produced a price.
4. No discount limits and no authorisation to exceed them.
5. No API to maintain tax types, categories or rates, and no calculation preview.
6. Tax rates have no approval step. A rate typed in becomes effective at once.
7. Tax rates have no overlap control beyond the unique `effective_from`. Nothing stops a backdated rate from covering dates that already have documents.
8. A missing tax rate always gives 0 tax. There is no way to say that a category **must** have a rate.
9. No API that previews credit-limit and eligibility checks.

## 3. Strategy

### 3.1 Schema (one migration, only what is necessary)

| Table | Change | Why |
|---|---|---|
| `product_prices` | + `ulid`, + `is_active` | Public id for the API. Active/inactive status (required). Existing rows are backfilled as active. |
| `tax_types` | + `ulid` | Public id for the API. |
| `tax_rates` | + `ulid`, + `approved_at` | Public id. Approval state: null = pending. Existing rows are backfilled as approved, so a migration never changes how tax is calculated on an existing database. |
| `tax_categories` | + `requires_tax_rate` (default false) | Lets the business state that a category must have a rate. A missing rate then fails instead of giving 0. The default keeps today's behaviour. |
| `discount_limits` (new) | Maximum discount percent and/or amount, optionally scoped to a product, customer and customer category, effective-dated, active flag | There is no table for discount configuration. Limits only validate. They never apply a discount automatically. |

A second migration adds the new permission codes to existing databases and grants them to the `administrator` role only.

No branch pricing column is added. Branch pricing is not required by any confirmed requirement (see §5).

### 3.2 Pricing

- **Price lists API:** list, show, create, update, activate, deactivate, set default.
  - Currency must be the base currency. Multi-currency is not implemented.
  - Only one default list is allowed.
  - The default list cannot be deactivated.
  - `currency_code` and `prices_include_tax` are locked once the list has prices.
- **Product prices API:** list (search and filters), show, create, update, activate, deactivate, and history per product.
  - The product row is locked during a write, so two concurrent writes for the same product are serialised.
  - Active windows for the same list, product and unit may not overlap. The error is `409 PRICE_PERIOD_OVERLAP`.
  - `supersede: true` ends an earlier open-ended price the day before the new one starts. It is refused if invoices dated on or after the new start already used the old price.
  - The price unit must convert to the base unit.
  - `minimum_price` cannot exceed `price`.
  - Price, minimum price and start date are locked once a non-cancelled invoice dated inside the window used that list, product and unit. The user must create a new version instead.
  - Every change is audited.
- **`PriceResolutionService`:** returns the price together with the rule that produced it and the steps it considered. The order is exactly today's order:
  1. document price list;
  2. customer price list;
  3. default price list.

  Two steps are **off by default**, behind `config/erp.php` switches, until the business confirms them:
  - the customer-category default price list;
  - falling back to the default list when the chosen list has no price.

  If two active prices overlap (only possible through direct SQL), the service raises `PRICE_AMBIGUOUS` instead of guessing. `PriceResolver` keeps its signature and delegates to this service, so the sales code is unchanged.
- **Price lookup endpoint:** returns the effective price for any date, including past dates.

### 3.3 Discounts (validation only)

- `discount_limits` API: list, create, update, activate, deactivate.
- `DiscountPolicyService` finds every active limit that applies to a line (product, customer, customer category, date) and enforces the strictest. No priority order is invented.
  - With **no limits configured, nothing changes**.
  - A user with the new `sales.discounts.override` permission may exceed a limit. The override is audited.
- `SalesInvoiceService::createDraft` calls this check after the invoice discount has been spread over the lines. No accounting changes.
- A discount check endpoint previews the result.
- Free-issue schemes are not implemented. Their accounting is unconfirmed.

### 3.4 Tax

- **Tax types API:**
  - Setting a GL account also needs `accounting.accounts.manage`, the same rule as 2.1.
  - `applies_to`, `calculation_order`, `is_compound` and `is_recoverable` are locked once a document references a rate of the type.
  - A type cannot be deactivated while draft invoices carry it.
- **Tax categories API:** create, update, activate, deactivate, and set `requires_tax_rate`.
- **Tax rates API (maker-checker):**
  - Create, update and delete work on **pending** rates only (`tax.manage`). An approved rate can only receive notes, a legal reference or an end date (`tax.rates.approve`).
  - Approve requires `tax.rates.approve`, and the approver must not be the person who entered the rate (`erp.tax.require_independent_approval`, default true).
  - Overlapping windows are rejected. A pending rate may overlap an approved open-ended predecessor only when it is entered with `supersede: true`. The predecessor is end-dated **at approval time**, so a date is never left without a rate.
  - A rate is refused, at create and at approve, if its window covers dates on which a non-cancelled sales invoice of that tax category exists. This prevents backdated rates from changing how existing documents reproduce.
  - Approval also checks that a type that applies to sales has an output tax account.
- **`TaxCalculator`:**
  - uses **approved** rates only;
  - raises `TAX_RATE_NOT_CONFIGURED` when a category with `requires_tax_rate` has no approved rate on the date;
  - otherwise behaves exactly as before.

  Overlapping approved rates can only appear through direct SQL. The documented "latest `effective_from` wins" rule (TAX_DESIGN, existing test) is kept for them.
- **Configuration lookup endpoint:** shows, per category and date, the approved rates that apply and whether the category is configured, not configured or does not require a rate.
- **Calculation preview endpoint:** returns a transparent breakdown with rate ULIDs, the taxable base per component, the compounding basis and the rounding rule.

### 3.5 Commercial validation

- `CreditControlService` holds the credit-limit check that `SalesInvoiceService` uses today (same error codes, same audit). It adds an `evaluate()` method that returns the limit, the outstanding balance, the exposure, the available credit, the decision (`allowed`, `requires_override`, `not_allowed`) and warnings. One warning is credit days that differ from the payment term's due days. Nothing is blocked on that warning, because the rule is unconfirmed.
- Endpoints:
  - credit check (respects the representative row scope);
  - product eligibility (sale, purchase, tax category, price resolvable);
  - commercial configuration (resolution order, switches, approval settings, open decisions).

### 3.6 Permissions

| New code | Purpose |
|---|---|
| `pricing.view` | View price lists, prices, history, price lookup, discount limits and checks, commercial configuration |
| `pricing.manage` | Maintain price lists and product prices |
| `pricing.discounts.manage` | Maintain discount limits |
| `sales.discounts.override` | Exceed a configured discount limit (audited) |
| `tax.rates.approve` | Approve tax rates and end-date approved rates |

`tax.view` and `tax.manage` start to be used. Fresh installs get the default role templates proposed in the completion report. Existing databases grant the new codes to `administrator` only.

### 3.7 Accounting boundary

The journal engine and the sales posting rules do not change. The phase only adds the discount-limit call in draft creation and moves the credit check into a reusable service with identical behaviour. Findings that need an accounting change are recorded in the completion report and in `accounting/ACCOUNTING_INTEGRATION.md`. One example: when prices include tax, posting recomputes the revenue split instead of using the stored line taxes.

## 4. Tests

New feature tests:

- price lists;
- prices (overlap, supersede, locks, history, inactive, expired, customer/default resolution, explanation, ambiguity);
- discount limits and their enforcement in sales;
- tax types, categories and rates (permissions, maker-checker, overlap, backdating, locks);
- calculator (approved only, required-rate failure, inclusive/exclusive/multiple/compound with synthetic fixtures, reproducibility);
- commercial endpoints and credit override.

Concurrency: parallel creation of overlapping prices for one product must leave exactly one active row.

All rates in tests are labelled synthetic fixtures.

## 5. Business decisions this plan does not take

These are listed in the completion report and are not answered in code:

- chart of accounts and mappings;
- tax types, rates and effective dates;
- whether VAT applies to an SSCL-inclusive value;
- product tax categories;
- inclusive or exclusive conventions;
- price-list priority (including customer category and fallback);
- branch pricing;
- customer-specific tax treatment;
- discount and free-issue accounting;
- discount limits;
- credit override authority and thresholds;
- credit days versus payment terms;
- whether a single person may enter and approve a tax rate.
