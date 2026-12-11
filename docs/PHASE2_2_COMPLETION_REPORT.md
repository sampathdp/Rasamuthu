# Phase 2.2 Completion Report: Product Pricing, Tax Configuration and Commercial Rules

**Project:** Wellawaya Integrated ERP · **Scope:** pricing, discount, tax and commercial-rule foundations (backend only) · **Date:** 2026-12-11
**Plan:** [PHASE2_2_IMPLEMENTATION_PLAN.md](PHASE2_2_IMPLEMENTATION_PLAN.md) · **API:** [api/PRICING_TAX_API.md](api/PRICING_TAX_API.md) · **Design:** [pricing/PRICING_DESIGN.md](pricing/PRICING_DESIGN.md), [tax/TAX_DESIGN.md](tax/TAX_DESIGN.md), [accounting/ACCOUNTING_INTEGRATION.md](accounting/ACCOUNTING_INTEGRATION.md)

## Summary

Phase 2.2 adds 45 authenticated, permission-guarded endpoints under `/api/v1/pricing`, `/api/v1/tax` and `/api/v1/commercial`. They cover:

- price lists and effective-dated product prices, with full version history;
- a price lookup that names the rule it used and every step it considered;
- discount limits, with an audited override permission;
- maintenance of tax types, categories and rates, with maker-checker approval of rates;
- tax configuration status by date, and a tax calculation preview;
- read-only credit and product-eligibility checks.

**No tax rate, price, discount limit, credit term or priority rule was invented or seeded.** Where Phase 1 already had a behaviour, it was kept. Where the business must decide, there is a switch that is off, or the gap is documented as a limitation.

**Verification on the isolated MySQL 8.4 test database (2026-12-11):**

- **205 tests and 1245 assertions pass.** That is the 140 existing tests plus 65 new ones.
- The concurrency group (8 tests) passed in 3 consecutive runs.
- Larastan level 5 reports 0 errors.
- Pint passes.
- `migrate:fresh --seed`, `migrate:rollback --step=2`, re-migration, a full `migrate:reset` and `migrate --seed` all run cleanly. A backfill check on pre-existing tax rates also passed.
- The OpenAPI document and the schema documents were regenerated.

Purchasing, returns, banking, payroll, manufacturing and the frontend were not touched. The journal engine, posting rules, inventory ledger and `buildJournal` did not change.

## Existing functionality reused

| Existing | How Phase 2.2 uses it |
|---|---|
| `price_lists`, `product_prices` | Kept as the price model. Added a public ULID, `is_active` and `notes`. No parallel table. |
| `PriceResolver` (Products) | Same entry point for invoicing. It now delegates to `PriceResolutionService`, and its resolution order is the Phase 1 order. |
| `tax_types`, `tax_categories`, `tax_rates`, `TaxCalculator` | Same calculator and the same rounding and compounding. Added an approval filter, `requires_tax_rate`, and more detail in the breakdown. |
| Invoice line and header discounts | Unchanged. Discount limits only validate them. |
| Credit check in `SalesInvoiceService` | Moved unchanged into `CreditControlService`, which also gives a read-only `evaluate()`. |
| `HasPublicUlid`, `ResolvesPublicIds`, `ListQuery`, `ApiResponse`, `BusinessRuleException`, `AuditLogger`, `Decimal`, `ReferenceGuard`, `idempotent` middleware, `can:` middleware | Used as in Phase 2.1. There are no Laravel Policy classes (ADR-0007). |
| Test harness (`UsesSeededDatabase`, fixture traits, `RunsConcurrentWorkers`) | Extended with `BuildsPricingFixtures` and a `create-price` concurrency scenario. |

## New functionality

- **Pricing module** (`app/Modules/Pricing`):
  - services: `PriceResolutionService`, `ProductPriceService`, `PriceListService`, `DiscountPolicyService`, `DiscountLimitService`;
  - value objects: `PriceResolution`, `DiscountCheck`;
  - the `DiscountLimit` model;
  - FormRequests, Resources and controllers.
- **Tax module additions:**
  - services: `TaxTypeService`, `TaxCategoryService`, `TaxRateService` (create, update, delete pending, approve, supersede), `TaxUsageInspector`, `TaxConfigurationService` (status by date and preview);
  - FormRequests, Resources and controllers.
- **Sales:** `CreditControlService`, and `CommercialController` (configuration, credit check, product eligibility).
- **Invoice creation** now:
  - uses only active prices on active lists;
  - refuses ambiguous prices;
  - checks each line's total discount against the applicable limits;
  - refuses lines whose category requires a rate when no approved rate applies.
- **Configuration** (`config/erp.php`), shown in the table below.

| Setting | Environment variable | Default |
|---|---|---|
| `pricing.use_customer_category_price_list` | `ERP_PRICING_USE_CUSTOMER_CATEGORY_LIST` | false |
| `pricing.fall_back_to_default_price_list` | `ERP_PRICING_FALL_BACK_TO_DEFAULT_LIST` | false |
| `tax.require_independent_approval` | `ERP_TAX_REQUIRE_INDEPENDENT_APPROVAL` | true |

## Tables modified or added

| Table | Change |
|---|---|
| `product_prices` | + `ulid` (backfilled, unique), + `is_active` (default true), + `notes` |
| `tax_types` | + `ulid` (backfilled, unique) |
| `tax_rates` | + `ulid` (backfilled, unique), + `approved_at`. Existing rows were backfilled as approved, so existing behaviour is unchanged. |
| `tax_categories` | + `requires_tax_rate` (default false) |
| `discount_limits` | **New.** Fields:<ul><li>`code`, `name`;</li><li>optional scope: `product_id`, `customer_id`, `customer_category_id`;</li><li>`max_discount_percent` DECIMAL(9,4), `max_discount_amount` DECIMAL(18,2);</li><li>`effective_from` / `effective_to`, `is_active`, `notes`;</li><li>user stamps.</li></ul>CHECKs: at least one limit, percent between 0 and 100, amount ≥ 0, dates in order. |

All amounts are DECIMAL; nothing uses FLOAT or DOUBLE (asserted by `DatabaseIntegrityTest`). Totals: 117 tables, documented in [TABLE_CATALOG](database/TABLE_CATALOG.md).

## Migrations created

| Migration | Purpose | `down()` |
|---|---|---|
| `2026_12_12_000100_add_pricing_and_tax_controls` | Columns and table above, ULID backfill, approval backfill | drops everything it added |
| `2026_12_12_000200_add_pricing_and_tax_permissions` | Adds the 5 permissions on an existing database and grants them to `administrator` only. No-op on a fresh database. | deletes the permissions and their grants |

## API endpoints

All endpoints are under `/api/v1`.

| Group | Endpoints | Permission |
|---|---|---|
| Price lists | `GET pricing/price-lists`, `GET pricing/price-lists/{id}` | `pricing.view` |
| | `POST pricing/price-lists`, `PATCH …/{id}`, `POST …/{id}/activate`, `/deactivate`, `/make-default` | `pricing.manage` |
| Product prices | `GET pricing/prices`, `GET pricing/prices/{id}`, `GET pricing/products/{id}/price-history` | `pricing.view` |
| | `POST pricing/prices`, `PATCH …/{id}`, `POST …/{id}/activate`, `/deactivate` | `pricing.manage` |
| Price lookup | `GET pricing/price-lookup` | `pricing.view` |
| Discount limits | `GET pricing/discount-limits`, `GET …/{id}`, `POST pricing/discount-check` | `pricing.view` |
| | `POST pricing/discount-limits`, `PATCH …/{id}`, `POST …/{id}/activate`, `/deactivate` | `pricing.discounts.manage` |
| Tax types | `GET tax/types`, `GET tax/types/{id}` | `tax.view` |
| | `POST tax/types`, `PATCH …/{id}`, `POST …/{id}/activate`, `/deactivate` | `tax.manage` (+ `accounting.accounts.manage` to set GL accounts) |
| Tax categories | `GET tax/categories`, `GET tax/categories/{id}` | `tax.view` |
| | `POST tax/categories`, `PATCH …/{id}`, `POST …/{id}/activate`, `/deactivate` | `tax.manage` |
| Tax rates | `GET tax/rates`, `GET tax/rates/{id}` | `tax.view` |
| | `POST tax/rates`, `PATCH …/{id}`, `DELETE …/{id}` (pending only) | `tax.manage` (ending an approved rate also needs `tax.rates.approve`) |
| | `POST tax/rates/{id}/approve` | `tax.rates.approve` |
| Tax status and preview | `GET tax/configuration`, `POST tax/calculate` | `tax.view` |
| Commercial | `GET commercial/configuration`, `GET commercial/products/{id}/eligibility` | `pricing.view` |
| | `GET commercial/customers/{id}/credit-check` | `master_data.customers.view` (with the representative row scope) |

Every create accepts `Idempotency-Key`. `AuthorizationTest` confirms that every new route is authenticated and permission-guarded.

**Changed behaviour of existing endpoints:** sales invoice creation can now return:

- `409 PRICE_AMBIGUOUS`;
- `422 DISCOUNT_LIMIT_EXCEEDED`;
- `422 TAX_RATE_NOT_CONFIGURED`, only for categories explicitly marked `requires_tax_rate`.

Request and response shapes are unchanged.

## Permissions

Added: `pricing.view`, `pricing.manage`, `pricing.discounts.manage`, `sales.discounts.override`, `tax.rates.approve`.

Reused: `tax.view`, `tax.manage`, `accounting.accounts.manage`, `master_data.customers.view`, `sales.credit_limit.override`.

Total: **75 permissions** (was 70).

### Proposed role-permission mapping (for business approval)

These are the seeded templates. An existing database gets the new permissions on `administrator` only.

| Role | Phase 2.2 permissions |
|---|---|
| administrator | all |
| accountant | `pricing.view`, `tax.view`, `tax.manage`, `tax.rates.approve` (through the existing `tax.` prefix) |
| sales_manager | `pricing.view`. It does **not** get `sales.discounts.override`, which is excluded from its `sales.` prefix. |
| sales_representative | `pricing.view` |
| viewer | `pricing.view`, `tax.view` (every `.view`) |
| storekeeper, purchasing_officer | none |

Held by administrators only until the business decides: `pricing.manage`, `pricing.discounts.manage`, `sales.discounts.override`. While independent approval is on, an accountant cannot approve a rate they entered themselves.

## Tests and actual results

New tests: 65 in 10 files. All rates in them come from `BuildsPricingFixtures::syntheticTaxRate()` and are labelled `SYNTHETIC TEST FIXTURE`. None is a business default.

| File | Tests | Covers |
|---|---:|---|
| `Pricing/ProductPriceApiTest` | 10 | <ul><li>create with public references;</li><li>overlap rejected; supersede, and supersede refused when it would not fully replace the period;</li><li>charged price locked;</li><li>unused price corrected, with audit;</li><li>invalid amounts, units and inactive lists;</li><li>deactivated price kept in history, and reactivation rechecks overlaps;</li><li>filters and search;</li><li>permissions;</li><li>posted invoice row byte-identical after a price change, and history returns the charged price.</li></ul> |
| `Pricing/PriceListApiTest` | 5 | <ul><li>base currency only;</li><li>tax convention locked once prices exist;</li><li>exactly one default, which cannot be deactivated;</li><li>a list assigned to active customers cannot be deactivated;</li><li>view permission cannot maintain lists.</li></ul> |
| `Pricing/PriceResolutionTest` | 9 | <ul><li>default list with explanation;</li><li>document list beats customer list, which beats the default;</li><li>missing price not found unless fallback is on;</li><li>category list only when enabled;</li><li>expired, future and inactive prices;</li><li>inactive list not silently replaced;</li><li>ambiguous records refused;</li><li>lookup endpoint;</li><li>representative customer scope.</li></ul> |
| `Pricing/DiscountLimitTest` | 8 | <ul><li>no limits means Phase 1 behaviour;</li><li>percent and amount limits enforced on draft creation;</li><li>the strictest limit decides;</li><li>the invoice-level discount counts towards the line;</li><li>inactive and out-of-period limits ignored;</li><li>override permission and audit;</li><li>API maintenance with audit and permissions;</li><li>discount-check preview.</li></ul> |
| `Pricing/PricingPermissionsTest` | 2 | <ul><li>the migration adds the codes to an existing database, for administrators only;</li><li>the templates keep price maintenance and discount overrides with administrators.</li></ul> |
| `Tax/TaxRateApprovalTest` | 9 | <ul><li>pending rate never used until another user approves it;</li><li>independent approval can be switched off;</li><li>unauthorised users cannot enter or approve;</li><li>overlap;</li><li>supersede ends the old rate only on approval;</li><li>no backdating over documents;</li><li>approved rate keeps its rate and start, and can end only after its last use;</li><li>pending rates can be corrected or deleted;</li><li>approval needs the tax type's posting accounts.</li></ul> |
| `Tax/TaxConfigurationApiTest` | 5 | <ul><li>seeded types listed without rates;</li><li>type accounts need the accounting permission;</li><li>calculation settings lock once used, and drafts block deactivation;</li><li>category code locks once used;</li><li>view permission cannot change configuration.</li></ul> |
| `Tax/TaxCalculationPreviewTest` | 8 | <ul><li>exclusive breakdown;</li><li>inclusive exact split;</li><li>compounding with taxable basis;</li><li>missing rate reported, never defaulted;</li><li>sales refuse a category that requires a rate it does not have;</li><li>preview by product;</li><li>configuration status per category;</li><li>posted tax reproducible after rates change.</li></ul> |
| `Sales/CommercialControlsTest` | 7 | <ul><li>each credit decision;</li><li>open receivables counted, with warnings about unconfirmed terms;</li><li>credit override at posting needs the permission and is audited;</li><li>representative scope on credit check;</li><li>product eligibility reasons;</li><li>configuration and open decisions;</li><li>unauthorised access refused.</li></ul> |
| `Concurrency/PricingConcurrencyTest` | 2 | <ul><li>6 processes create overlapping prices: exactly 1 row and 1 audit row, the rest get `PRICE_PERIOD_OVERLAP`;</li><li>superseding processes never leave overlapping active periods.</li></ul> |

Existing test fixtures were adjusted only to provide the new NOT NULL `ulid`, and to mark fixture rates as approved (`BuildsErpFixtures`, `DatabaseIntegrityTest`).

**Results (2026-12-11):**

| Check | Result |
|---|---|
| Full test suite | **205 tests, 1245 assertions, 0 failures** (113 s) |
| Concurrency group (8 tests: 4 Phase 1, 2 Phase 2.1, 2 new) | passed in 3 consecutive runs (42, 42 and 40 assertions; the count varies with which worker wins) |
| Larastan level 5 | 0 errors |
| Pint | pass |
| Migrations | fresh + seed, rollback of 2 steps, re-migrate, full reset, migrate + seed: all clean. The backfill made a pre-existing rate approved with a ULID, and it still calculated the same tax. |

## OpenAPI changes

`docs/api/openapi.json` was regenerated with `php artisan scramble:export`.

- It now has **133 paths and 175 operations**, up from 101 paths and 130 operations.
- The new tags are `Pricing - …`, `Tax - …` and `Commercial`.
- Request schemas come from the FormRequests.
- [OPENAPI.md](api/OPENAPI.md) lists the new groups.

There are still no OpenAPI contract tests.

## Remaining limitations

- **Invoice lines do not record the price record used** (`product_price_id`). "Used" (which locks a price) is inferred from list, product, unit and invoice date. For the default list, invoices that recorded no list also count. The inference is conservative: it may lock a price that was not actually used, but it never misses one that was.
- **Deactivating a price changes historical lookups.** `price-lookup` for a past date reflects the configuration as it is now. Invoices are unaffected, because they store their prices.
- **Header `price_list_id`** on invoices still stores "document list, otherwise customer list" (Phase 1). It does not record the list actually used after the default or category steps.
- **`buildJournal` recalculates the tax split at posting.** Phase 2.2 controls stop the configuration from changing under a draft, but the recommended fix (use the stored line values) changes the journal engine and was not made. See [ACCOUNTING_INTEGRATION.md](accounting/ACCOUNTING_INTEGRATION.md#finding-posting-recalculates-the-tax-split).
- **Overlapping approved rates entered before Phase 2.2** still resolve as "latest `effective_from` wins" (Phase 1). The API prevents new overlaps.
- **Not implemented:**
  - branch-specific pricing;
  - per-customer price records (only per-customer lists);
  - free-issue schemes;
  - customer tax categories (`customers.tax_category_id` is not used);
  - input tax on purchases (purchasing is out of scope);
  - mobile download of price and discount configuration.
- **Credit control** is unchanged: it is checked at posting, with no override threshold. The credit-check endpoint is advisory.
- **Nothing has been deployed** to staging or production.

## Business decisions required

None of these were decided by the implementation. `GET /api/v1/commercial/configuration` returns the open ones in `pending_business_decisions`.

1. **Chart of accounts and mappings** for revenue, discounts, output tax, free issues and COGS, and the GL accounts of each tax type (required before any rate can be approved).
2. **Tax types, rates and effective dates.** Which taxes apply (VAT registration, SSCL), their rates, legal references and start dates. To be entered by the accountant and approved by a second person.
3. **VAT on an SSCL-inclusive value.** Set through `is_compound` and `calculation_order`.
4. **Product tax categories,** and which categories must refuse documents when no rate is configured (`requires_tax_rate`).
5. **Inclusive or exclusive prices** for each price list. This is locked once a list holds prices, so confirm it before loading prices. Also the rounding convention for inclusive prices.
6. **Price-list priority:**
   - whether customer-category lists are used;
   - whether a missing price falls back to the default list;
   - whether a document may name a list other than the customer's own.
7. **Branch pricing.** Whether prices differ by branch (not modelled; needs a schema change).
8. **Customer-specific pricing** beyond assigning a list.
9. **Discount and free-issue accounting:**
   - gross or net presentation of discounts;
   - output tax on free issues;
   - free-issue schemes.
10. **Discount limits,** and who may exceed them (`sales.discounts.override`, administrators only today).
11. **Credit override authority and thresholds** (`sales.credit_limit.override`), and whether there should be an amount ceiling.
12. **Credit days vs payment terms:** whether they must agree. Today a warning is shown and invoices use `credit_days`.
13. **Independent tax approval:** confirm that one person may not both enter and approve a rate (on by default), and who holds `tax.rates.approve`.
14. **Role mapping** above, especially price maintenance (`pricing.manage`) and discount-limit maintenance.
15. **Recording `product_price_id` on invoice lines,** and changing `buildJournal` to use stored line values. Both are accounting-engine changes and need approval first.
