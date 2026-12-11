# Tax Design

> **Important.** The system ships with **no tax rates**. It does not encode Sri Lankan tax law, does not claim statutory compliance, and does not submit returns. All rates, applicability rules and registration details must be entered and confirmed by the company's accountant or tax adviser. Rates used in automated tests are arbitrary fixtures, labelled `SYNTHETIC TEST FIXTURE`.

**API:** [PRICING_TAX_API.md](../api/PRICING_TAX_API.md) · **Decision record:** [ADR-0013](../architecture/ADR/0013-tax-rates-are-configuration.md)

## Configuration model

| Table | Purpose |
|---|---|
| `tax_types` | VAT, SSCL (seeded, no rates). Each type has:<ul><li>`applies_to` (sales/purchases/both);</li><li>`calculation_order`;</li><li>`is_compound`;</li><li>`is_recoverable`;</li><li>output, input and expense GL accounts;</li><li>public `ulid`.</li></ul> |
| `tax_categories` | STANDARD, ZERO_RATED, EXEMPT (seeded). Assigned to products (`products.tax_category_id`). Since Phase 2.2 a category also has `requires_tax_rate` (default false). |
| `tax_rates` | One rate per tax type and category. It has:<ul><li>rate, DECIMAL 9,4, between 0 and 100;</li><li>`effective_from` / `effective_to`;</li><li>legal reference;</li><li>`approved_by` / `approved_at`;</li><li>public `ulid`.</li></ul>UNIQUE (type, category, effective_from). CHECK on range and dates. |
| `tax_registrations` | Company registrations (TIN, VAT number) with validity. |
| `tax_periods` | Return periods. |
| `tax_transactions` | Append-only register of output and input tax per document line. |
| `tax_adjustments`, `tax_payments` | Tables only; services planned. |

## Calculation (`TaxCalculator::calculate`)

Inputs: amount, tax category, document date, whether the amount includes tax, and direction (sales or purchases).

1. Select **approved** rates (`approved_at` not null) for the category, of active tax types that apply to the direction, where `effective_from ≤ date ≤ effective_to (or open)`. A rate waiting for approval is never used. If approved periods overlap (possible only for data that existed before Phase 2.2), the **latest `effective_from` wins** for each tax type. The maintenance API no longer allows overlaps.
2. **Missing configuration.** If the category has `requires_tax_rate = true` and no approved rate applies on that date, the calculation fails with `422 TAX_RATE_NOT_CONFIGURED`. The invoice is refused and no default rate is used. If `requires_tax_rate = false`, the result is no tax, which is the Phase 1 behaviour for EXEMPT and for categories that are not configured yet. Whether a category needs a rate is a business setting, so no seeded category has it switched on.
3. Taxes are applied in `calculation_order`. A non-compound tax applies to the net amount. A compound tax applies to the net amount plus the earlier taxes.
4. **Exclusive prices.** Tax = base × rate / 100, rounded HALF_UP to 2 decimals for each component.
5. **Inclusive prices.** The net is found by dividing by the combined factor. Components are rounded and the **last component absorbs the rounding**, so net + tax always equals the original gross exactly.
6. Each component returns `tax_type_id`, `tax_rate_id`, rate, taxable amount and tax amount. Invoice lines store these in `sales_invoice_item_taxes`, so history never changes when rates change.

The calculator caches rates and categories within one request. Code that changes configuration and then calculates in the same request must call `flushCache()`; the maintenance services do this.

### Preview and readiness

- `POST tax/calculate` runs the same calculator without writing anything. It returns, for each component:
  - the tax type, the rate (ULID) and its effective window;
  - `taxable_basis`, which is `net` or `net_plus_previous_taxes`;
  - the taxable amount and the tax amount;
  - the rounding rule as text.

  The result also has a `status`: `calculated`, `no_tax_category`, `no_rate_in_effect` or the `TAX_RATE_NOT_CONFIGURED` error.
- `GET tax/configuration?date=&direction=` lists every category with the approved rates in effect on that date and a status:
  - `configured`;
  - `rate_required_but_missing`;
  - `no_rate_in_effect`.

  It also gives the number of rates waiting for approval. Use it to check readiness before invoicing starts.

## Controls on tax configuration

| Control | Rule | Error |
|---|---|---|
| Permissions | Maintaining types, categories and rates needs `tax.manage`. Approving rates needs `tax.rates.approve`. Changing the GL accounts of a type also needs `accounting.accounts.manage`. | 403 |
| Maker-checker | A new rate is **pending** until approved. If `erp.tax.require_independent_approval` is on (the default), the user who entered the rate cannot approve it. | `TAX_RATE_SELF_APPROVAL` |
| Accounts before approval | A rate can be approved only if its tax type has the GL accounts it would post to: the output account when the type applies to sales, and the input account when it applies to purchases and is recoverable. | `TAX_ACCOUNT_MISSING` |
| No overlap | Two rates for the same type and category may not have overlapping windows, whether pending or approved. `supersede: true` closes the earlier rate **when the new rate is approved**, never before. | `TAX_RATE_PERIOD_OVERLAP` (409) |
| No backdating over documents | A rate cannot be created, re-dated or approved for a window that contains non-cancelled sales or purchase invoices of that category. A rate cannot be ended before the last document that used it. | `TAX_PERIOD_HAS_DOCUMENTS` (409) |
| History is never overwritten | An approved rate's `rate` and `effective_from` cannot change, and an approved rate cannot be deleted. Only its `effective_to` can be set, and that needs `tax.rates.approve`. A pending rate can be edited or deleted. | `TAX_RATE_APPROVED`, `TAX_RATE_IN_USE` |
| Types in use | Once a type has been used, its `code`, `applies_to`, `calculation_order`, `is_compound` and `is_recoverable` cannot change. If draft invoices use the type, those fields cannot change and the type cannot be deactivated. | `TAX_TYPE_IN_USE`, `TAX_TYPE_USED_BY_DRAFTS` |
| Categories in use | The code of a category referenced by products or documents cannot change. | `TAX_CATEGORY_IN_USE` |
| Concurrency | Rate writes lock the tax type row, so two users cannot create overlapping rates at the same time. | — |
| Audit | `tax_rate_created`, `tax_rate_updated`, `tax_rate_deleted`, `tax_rate_approved`, `tax_rate_superseded`, plus the type and category change events. The audit log is append-only. | — |

Migration `2026_12_12_000100` marked any rate that already existed as approved (`approved_at = created_at`), so existing invoices keep calculating exactly as before.

## Posting

- Output tax is credited to `tax_types.output_account_id`, one journal line per tax type with the `tax_type_id` dimension.
- `TaxRecorder` writes the register in the same transaction. A reversal writes negated rows, so period totals net correctly.
- Input tax on purchases and expenses is planned. The schema has `purchase_invoice_item_taxes`, `input_account_id` and `expense_account_id` for non-recoverable tax.
- Phase 2.2 changed nothing in posting. See [ACCOUNTING_INTEGRATION.md](../accounting/ACCOUNTING_INTEGRATION.md).

## Requires business confirmation

- Which tax types apply to the company (VAT registration threshold, SSCL liability), with their rates and effective dates.
- Whether VAT is calculated on an SSCL-inclusive value. Set `is_compound` and `calculation_order` accordingly; the engine supports both.
- Which products belong to which category (standard / zero-rated / exempt), and which categories must refuse documents when no rate is configured (`requires_tax_rate`).
- Whether rates must be approved by a second person (`ERP_TAX_REQUIRE_INDEPENDENT_APPROVAL`, on by default), and who holds `tax.rates.approve`.
- Tax return period frequency and the layout of tax reports.
- Customer tax treatment. `customers.tax_category_id` exists but the calculator does not use it. Whether a customer can override a product's category (for example an exempt institution) is undecided.
