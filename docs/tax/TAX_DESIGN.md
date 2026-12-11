# Tax Design

> **Important.** The system ships with **no tax rates**. It does not encode Sri Lankan tax law, does not claim statutory compliance, and does not submit returns. All rates, applicability rules and registration details must be entered and confirmed by the company's accountant or tax adviser. Rates used in automated tests are arbitrary fixtures.

## Configuration model

| Table | Purpose |
|---|---|
| `tax_types` | VAT, SSCL (seeded, no rates): `applies_to` (sales/purchases/both), `calculation_order`, `is_compound`, `is_recoverable`, output / input / expense GL accounts |
| `tax_categories` | STANDARD, ZERO_RATED, EXEMPT (seeded): assigned to products (`products.tax_category_id`) |
| `tax_rates` | rate (DECIMAL 9,4, 0–100) per tax type and category, `effective_from` / `effective_to`, legal reference, approver. UNIQUE (type, category, effective_from); CHECK on range and dates |
| `tax_registrations` | company registrations (TIN, VAT number) with validity |
| `tax_periods` | return periods |
| `tax_transactions` | append-only register of output and input tax per document line |
| `tax_adjustments`, `tax_payments` | tables only; services planned |

## Calculation (`TaxCalculator::calculate`)

Inputs: amount, tax category, document date, whether the amount includes tax, direction (sales or purchases).

1. Select rates where `effective_from ≤ date ≤ effective_to (or open)` for the category, of active tax types applying to the direction. When periods overlap, the **latest `effective_from` wins** per tax type.
2. Order by `calculation_order`. A non-compound tax applies to the net amount; a compound tax applies to the net amount plus earlier taxes.
3. **Exclusive prices**: tax = base × rate / 100, rounded HALF_UP to 2 decimals per component.
4. **Inclusive prices**: the net is derived by dividing by the combined factor. Components are rounded, and the **last component absorbs the rounding**, so net + tax always equals the original gross exactly.
5. Each component returns `tax_type_id`, `tax_rate_id`, rate, taxable amount and tax amount. Invoice lines store these in `sales_invoice_item_taxes`, so history never changes when rates change.

No category, or a category without rates (EXEMPT, or anything before rates are configured), produces zero tax.

## Posting

- Output tax is credited to `tax_types.output_account_id`, one journal line per tax type with the `tax_type_id` dimension.
- `TaxRecorder` writes the register in the same transaction. A reversal writes negated rows, so period totals net correctly.
- Input tax on purchases and expenses is planned. The schema has `purchase_invoice_item_taxes`, `input_account_id` and `expense_account_id` for non-recoverable tax.

## Requires business confirmation

- Which tax types apply to the company (VAT registration threshold, SSCL liability) and their rates and effective dates.
- Whether VAT is calculated on an SSCL-inclusive value. Set `is_compound` and `calculation_order` accordingly; the engine supports both.
- Product category assignments (standard / zero-rated / exempt).
- Tax return period frequency and the layout of tax reports.
