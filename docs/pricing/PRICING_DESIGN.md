# Pricing Design

**Phase:** 2.2 · **Code:** `backend/app/Modules/Pricing`, `Products/Models/PriceList`, `Products/Models/ProductPrice` · **API:** [PRICING_TAX_API.md](../api/PRICING_TAX_API.md)

> No price, price list priority, discount limit or override threshold is assumed by the system. The behaviour described here is either the Phase 1 behaviour (kept as it was) or an explicit switch that is **off** until the business confirms it. See [the open decisions](#decisions-awaiting-the-business).

## Data model

| Table | Purpose |
|---|---|
| `price_lists` | Named list (`code`, `name`). It has:<ul><li>`currency_code` (must be the base currency, LKR);</li><li>`prices_include_tax` (the tax convention of every price on the list);</li><li>`is_default` (exactly one active default);</li><li>`is_active`.</li></ul> |
| `product_prices` | One effective-dated price of a product, in one unit, on one list. It has:<ul><li>`price` DECIMAL(18,4);</li><li>`minimum_price` DECIMAL(18,4);</li><li>`effective_from` / `effective_to`;</li><li>`is_active`;</li><li>`notes`;</li><li>a public `ulid`;</li><li>user stamps.</li></ul>UNIQUE (list, product, unit, effective_from). CHECK on non-negative values. |
| `customers.price_list_id` | Price list assigned to one customer. |
| `customer_categories.default_price_list_id` | Price list of a customer category. Used only when the switch below is on. |
| `discount_limits` | Maximum discount percent and/or amount per line. Can be scoped to a product, a customer and/or a customer category, effective-dated, with an active flag. Validation only. |

**Currency and unit.** Each price record takes its currency and tax convention from its list. The price unit must convert to the product's base unit (`UnitConversionService`). Money is always handled as `BigDecimal` strings and never as floats.

**History.** Records are never deleted. A price change is a new record (a "version"). Records can be deactivated. `GET pricing/products/{id}/price-history` returns every version, active or not, and the audit log records every change.

## Resolution (`PriceResolutionService`)

One price list is selected, in this fixed order. This is the order sales invoicing used in Phase 1.

| Step | Rule (`rule` in the API) | Source |
|---|---|---|
| 1 | `document_price_list` | the price list sent with the document or the lookup |
| 2 | `customer_price_list` | `customers.price_list_id` |
| 3 | `customer_category_price_list` | `customer_categories.default_price_list_id`. **Only if `erp.pricing.use_customer_category_price_list` is on (default off)** |
| 4 | `default_price_list` | the active list with `is_default` |

The first step that names a list selects it. Inside that list the service then looks for the **active** price record for the product and unit whose window contains the date:

- **Exactly one record:** that price, with `rule` and the steps considered (`steps[]`: step, list, outcome).
- **No record:** not found (`PRICE_NOT_FOUND` when invoicing). If `erp.pricing.fall_back_to_default_price_list` is on (default off), the default list is tried next, and the rule becomes `default_price_list_fallback`.
- **More than one record:** `409 PRICE_AMBIGUOUS`. The service never guesses. The maintenance API makes this impossible; it can only happen through direct SQL.
- **Selected list inactive or in another currency:** not found (`price_list_inactive`, `currency_not_supported`). It is never silently replaced.

The switches live in `config/erp.php` (`ERP_PRICING_USE_CUSTOMER_CATEGORY_LIST`, `ERP_PRICING_FALL_BACK_TO_DEFAULT_LIST`).

`Products\Services\PriceResolver` keeps its Phase 1 signature and delegates to this service. Sales invoicing passes the document's list and the customer, so the order above is exactly the Phase 1 order. Two things changed:

- inactive price records and inactive lists no longer apply;
- overlapping records raise `PRICE_AMBIGUOUS`, where Phase 1 picked the latest.

### Historical lookups and posted invoices

- `GET pricing/price-lookup?date=…` resolves for any past date against the configuration as it stands now.
- Invoice lines store `unit_price`, `gross_amount`, discounts and taxes. **No price change ever alters an invoice.** A test checks this: the invoice row stays byte-identical after a later price is entered.
- To keep historical lookups consistent with what was actually charged, a price is **locked once it has been used**. "Used" means that a non-cancelled sales invoice, dated inside the price's window, sold that product in that unit on that list (for the default list, also invoices that recorded no list). Once a price is locked:
  - its `price`, `minimum_price` and `effective_from` cannot change (`409 PRICE_IN_USE`);
  - its `effective_to` can only move to a date on or after the last use;
  - it cannot be superseded from a date before its last use.
- Limitation: invoice lines do not record which price record they used (no `product_price_id` column), so "used" is derived from the list, product, unit and date. This is documented as an accounting-integration item.

## Maintenance rules (`ProductPriceService`, `PriceListService`)

- **No overlapping active windows** for the same list, product and unit (`409 PRICE_PERIOD_OVERLAP`, with the conflicting records). Writes lock the product row, so concurrent writes for one product are serialised. A test runs six parallel processes and exactly one wins.
- **`supersede: true`** ends the single earlier price the day before the new price starts. This is allowed only if the new price covers the whole remaining period of the earlier one, so no date loses its price.
- `minimum_price` ≤ `price`, and `effective_to` ≥ `effective_from`.
- **Price lists:**
  - Base currency only.
  - `currency_code` and `prices_include_tax` are locked once the list holds prices (`PRICE_LIST_HAS_PRICES`).
  - `make-default` moves the default flag under a lock. It is audited.
  - The default list cannot be deactivated (`PRICE_LIST_IS_DEFAULT`).
  - A list still assigned to active customers or customer categories cannot be deactivated (`PRICE_LIST_IN_USE`).
- **Audit events:**
  - `price_list_created`, `price_list_updated`, `price_list_default_changed`, `price_list_activated`, `price_list_deactivated`;
  - `product_price_created`, `product_price_updated`, `product_price_superseded`, `product_price_activated`, `product_price_deactivated`.

## Discounts (`DiscountPolicyService`)

- A line discount can be a percentage or a fixed amount. This was already supported on invoices. The invoice-level discount is spread over the chargeable lines first. The check then runs on each chargeable line's **total** discount (its own discount plus its share of the invoice discount).
- A limit applies when it is active, the invoice date is inside its window, and every scope it sets (product, customer, customer category) matches the line. **Every applicable limit must be respected.** The strictest one decides, and no priority between limits is invented.
- **No applicable limit: the discount is not restricted.** This is the Phase 1 behaviour. Limits are a business decision and none are seeded.
- If a limit is exceeded, the result is `422 DISCOUNT_LIMIT_EXCEEDED` with the violated limits. A user with `sales.discounts.override` may exceed a limit. The override is audited as `discount_limit_overridden` against the invoice.
- `POST pricing/discount-check` previews the result for one line.
- Free-issue schemes (`free_issue_schemes`) are set on the product (buy X, get Y free; base units; repeats per full X). Web invoices add the free lines on the server (`FreeIssueService`). The mobile app adds them itself, so they are on the printed receipt, and the server only checks them; a replaced rule is honoured for 7 more days. A rule is never edited in place:  a change ends it and starts a new one.
- Returns against an invoice: free goods the kept quantity no longer earns, and not returned, are taken off the credit (same product: at the price paid; other product: at list price) and given back if returned later. Discounts and free issues keep their Phase 1 accounting. See [ACCOUNTING_INTEGRATION.md](../accounting/ACCOUNTING_INTEGRATION.md).

## Decisions awaiting the business

1. **Price-list priority:**
   - should the customer-category list be used?
   - should a missing price fall back to the default list?

   Both switches are off.
2. **Branch pricing.** There is no branch column on `price_lists` or `product_prices`. If branches need different prices, the options are a branch-specific list assigned per customer, or a schema change.
3. **Customer-specific prices** beyond a customer-specific list. Per-customer price records are not modelled.
4. **Discount limits and override authority.** None are configured. `sales.discounts.override` is held by administrators only.
5. **Who maintains prices.** `pricing.manage` is held by administrators only.
6. **Inclusive or exclusive prices** per list (`prices_include_tax`). The existing RETAIL convention must be confirmed before prices are loaded, because it is locked afterwards.
7. **Whether a document may name a price list other than the customer's own.** Today it may (Phase 1 behaviour).
