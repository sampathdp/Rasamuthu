# Pricing, Tax and Commercial API (Phase 2.2)

All endpoints are under `/api/v1`. They need a bearer token and the permission shown. The general rules in [API_STANDARDS.md](API_STANDARDS.md) and the conventions in [MASTER_DATA_API.md](MASTER_DATA_API.md) apply:

- ULIDs in `id` fields and `<thing>_id` references;
- partial `PATCH`;
- `Idempotency-Key` on creates;
- `search`, `sort`, `page` and `per_page` on lists;
- an audit row for every change.

Exact schemas are in [openapi.json](openapi.json). The rules behind the endpoints are in [PRICING_DESIGN.md](../pricing/PRICING_DESIGN.md) and [TAX_DESIGN.md](../tax/TAX_DESIGN.md).

Money values are strings: prices have up to 4 decimals, amounts 2. Floats are never accepted or returned.

## Pricing — `/api/v1/pricing`

| Endpoint | Permission | Notes |
|---|---|---|
| `GET price-lists`, `GET price-lists/{id}` | `pricing.view` | Filters: `is_active`, `is_default`. Each list includes `prices_count`. |
| `POST price-lists` | `pricing.manage` | `code`, `name`, `currency_code` (base currency only), `prices_include_tax`. |
| `PATCH price-lists/{id}` | `pricing.manage` | `currency_code` and `prices_include_tax` cannot change once the list has prices (`PRICE_LIST_HAS_PRICES`). |
| `POST price-lists/{id}/activate`, `/deactivate` | `pricing.manage` | Deactivation is refused for the default list (`PRICE_LIST_IS_DEFAULT`) and for a list assigned to active customers or categories (`PRICE_LIST_IN_USE`). |
| `POST price-lists/{id}/make-default` | `pricing.manage` | Moves the single default flag. |
| `GET prices`, `GET prices/{id}` | `pricing.view` | Filters: `price_list_id`, `product_id`, `unit_id`, `is_active`, `effective_on` (records in effect on a date). `search` matches the product code or name. |
| `GET products/{id}/price-history` | `pricing.view` | Every version, newest first, active or not. Filters: `price_list_id`, `unit_id`. |
| `POST prices` | `pricing.manage` | Fields:<ul><li>`price_list_id`, `product_id`, `unit_id`;</li><li>`price`, `minimum_price`;</li><li>`effective_from`, `effective_to`;</li><li>`notes`;</li><li>`supersede`.</li></ul>Overlapping windows: `409 PRICE_PERIOD_OVERLAP`. |
| `PATCH prices/{id}` | `pricing.manage` | `price`, `minimum_price`, `effective_from`, `effective_to`, `notes`. A price that has been used: `409 PRICE_IN_USE`. |
| `POST prices/{id}/activate`, `/deactivate` | `pricing.manage` | Activation checks for overlap again. |
| `GET price-lookup` | `pricing.view` | Query: `product_id` (required), `unit_id` (defaults to the sales unit, then the base unit), `customer_id`, `price_list_id`, `date` (today by default; past dates allowed). |
| `GET discount-limits`, `GET discount-limits/{id}` | `pricing.view` | Filters: `is_active`, `product_id`, `customer_id`, `effective_on`. |
| `POST discount-limits`, `PATCH discount-limits/{id}` | `pricing.discounts.manage` | Fields:<ul><li>`code`, `name`;</li><li>scope (optional): `product_id`, `customer_id`, `customer_category_id`;</li><li>limit (at least one): `max_discount_percent`, `max_discount_amount`;</li><li>`effective_from`, `effective_to`;</li><li>`notes`.</li></ul> |
| `POST discount-limits/{id}/activate`, `/deactivate` | `pricing.discounts.manage` | |
| `POST discount-check` | `pricing.view` | Previews one line: `product_id`, `customer_id`, `date`, `gross_amount`, and either `discount_amount` or `discount_percent`. |

**Price lookup response.**

```json
{
  "found": true,
  "date": "2026-12-01",
  "product": {"id": "01J…", "code": "P-001", "name": "…"},
  "unit": {"id": "01J…", "code": "PCS", "name": "…"},
  "customer": null,
  "price_list": {"id": "01J…", "code": "RETAIL", "name": "…"},
  "price": {"id": "01J…", "price": "130.0000", "minimum_price": "0.0000", "currency_code": "LKR",
            "prices_include_tax": false, "effective_from": "2026-11-01", "effective_to": null},
  "rule": "default_price_list",
  "explanation": "The default price list was used.",
  "steps": [
    {"step": "document_price_list", "price_list": null, "outcome": "not_configured"},
    {"step": "customer_price_list", "price_list": null, "outcome": "not_configured"},
    {"step": "customer_category_price_list", "price_list": null, "outcome": "disabled"},
    {"step": "default_price_list", "price_list": "RETAIL", "outcome": "price_found"}
  ]
}
```

- Possible `outcome` values: `disabled`, `not_configured`, `price_list_inactive`, `currency_not_supported`, `no_price`, `price_found`.
- If no price is found, the response has `found: false` and `price: null`. No other price is put in its place.
- If more than one record matches, the response is `409 PRICE_AMBIGUOUS`, with the records involved.

**Discount check response.**

```json
{
  "gross_amount": "100.00",
  "discount_amount": "15.00",
  "discount_percent": "15.0000",
  "limits_configured": true,
  "within_limits": false,
  "applicable_limits": [{"id": "01J…", "code": "…", "max_discount_percent": "10.0000", "max_discount_amount": null}],
  "violations": [ … ],
  "can_override": false
}
```

`limits_configured: false` means no limit applies, so the discount is not restricted.

## Tax — `/api/v1/tax`

| Endpoint | Permission | Notes |
|---|---|---|
| `GET types`, `GET types/{id}` | `tax.view` | Filter: `is_active`. |
| `POST types`, `PATCH types/{id}` | `tax.manage` | Fields:<ul><li>`code`, `name`;</li><li>`applies_to` (`sales` / `purchases` / `both`);</li><li>`is_recoverable`, `calculation_order`, `is_compound`;</li><li>accounts: `output_account_id`, `input_account_id`, `expense_account_id`;</li><li>`notes`.</li></ul>Setting accounts also needs `accounting.accounts.manage`. |
| `POST types/{id}/activate`, `/deactivate` | `tax.manage` | Deactivation is refused when draft invoices use the type. |
| `GET categories`, `GET categories/{id}` | `tax.view` | |
| `POST categories`, `PATCH categories/{id}` | `tax.manage` | `code`, `name`, `description`, `requires_tax_rate`. |
| `POST categories/{id}/activate`, `/deactivate` | `tax.manage` | |
| `GET rates`, `GET rates/{id}` | `tax.view` | Filters: `tax_type_id`, `tax_category_id`, `status` (`pending` / `approved`), `effective_on`. |
| `POST rates` | `tax.manage` | Fields:<ul><li>`tax_type_id`, `tax_category_id`;</li><li>`rate` (0–100, 4 decimals);</li><li>`effective_from`, `effective_to`;</li><li>`legal_reference`, `notes`;</li><li>`supersede`.</li></ul>A new rate is created **pending**. |
| `PATCH rates/{id}` | `tax.manage` | A pending rate accepts any field. An approved rate accepts only `effective_to`, and that also needs `tax.rates.approve`. |
| `DELETE rates/{id}` | `tax.manage` | Pending rates only. |
| `POST rates/{id}/approve` | `tax.rates.approve` | The rate's creator cannot approve it (`TAX_RATE_SELF_APPROVAL`) while independent approval is on. Approval closes a superseded predecessor. |
| `GET configuration` | `tax.view` | Query: `date`, `direction` (`sales` / `purchases`). Each category is reported as `configured`, `rate_required_but_missing` or `no_rate_in_effect`. |
| `POST calculate` | `tax.view` | Preview only, nothing is stored. Fields:<ul><li>`amount`;</li><li>`amount_includes_tax`;</li><li>`tax_category_id` or `product_id`;</li><li>`date`;</li><li>`direction`.</li></ul> |

Tax rate resources return:

- `status` (`pending` / `approved`);
- `period_status` (`scheduled` / `current` / `expired`);
- `entered_by`, `approved_by`, `approved_at`.

## Commercial checks — `/api/v1/commercial` (read-only)

| Endpoint | Permission | Notes |
|---|---|---|
| `GET configuration` | `pricing.view` | Shows:<ul><li>the price resolution order and the switches;</li><li>the default list;</li><li>the discount and credit enforcement rules and their override permissions;</li><li>tax approval settings and the rate counts;</li><li>the list of `pending_business_decisions`.</li></ul> |
| `GET customers/{id}/credit-check` | `master_data.customers.view` (with the customer row scope) | Query: `amount`. Returns:<ul><li>the customer's credit settings;</li><li>outstanding balance, exposure, available credit;</li><li>`decision` (`allowed` / `requires_override` / `not_allowed`) and `can_override`;</li><li>warnings: `CREDIT_DAYS_DIFFER_FROM_PAYMENT_TERM`, `CREDIT_LIMIT_ZERO`, `PAYMENT_TERM_NOT_CREDIT`.</li></ul> |
| `GET products/{id}/eligibility` | `pricing.view` | Query: `customer_id`, `date`. Returns:<ul><li>`can_sell` and `sale_blocked_by`: `PRODUCT_NOT_ACTIVE`, `PRODUCT_NOT_SELLABLE`, `PRICE_NOT_FOUND`, `CUSTOMER_NOT_ACTIVE`, `TAX_RATE_NOT_CONFIGURED`;</li><li>`can_purchase` and `purchase_blocked_by`;</li><li>the tax category and the resolved price;</li><li>warnings, such as `NO_TAX_CATEGORY`.</li></ul> |

## Changes to existing endpoints

`POST /api/v1/sales/invoices` and its posting endpoint have the same request and response shapes as before. They can now return:

| Code | When |
|---|---|
| `409 PRICE_AMBIGUOUS` | More than one active price matches a line. |
| `422 DISCOUNT_LIMIT_EXCEEDED` | A line's total discount is above an applicable limit, and the user does not have `sales.discounts.override`. |
| `422 TAX_RATE_NOT_CONFIGURED` | The line's category has `requires_tax_rate` and no approved rate applies. |

Price records and price lists that are inactive no longer apply.

## Error codes added in Phase 2.2

| Status | Codes |
|---|---|
| 409 | <ul><li>`PRICE_PERIOD_OVERLAP`, `PRICE_IN_USE`, `PRICE_AMBIGUOUS`;</li><li>`PRICE_LIST_HAS_PRICES`, `PRICE_LIST_IN_USE`, `PRICE_LIST_IS_DEFAULT`;</li><li>`TAX_RATE_PERIOD_OVERLAP`, `TAX_PERIOD_HAS_DOCUMENTS`, `TAX_RATE_APPROVED`, `TAX_RATE_ALREADY_APPROVED`, `TAX_RATE_IN_USE`;</li><li>`TAX_TYPE_IN_USE`, `TAX_TYPE_USED_BY_DRAFTS`, `TAX_CATEGORY_IN_USE`.</li></ul> |
| 422 | <ul><li>`PRICE_LIST_INACTIVE`, `CURRENCY_NOT_SUPPORTED`, `MINIMUM_PRICE_ABOVE_PRICE`, `INVALID_EFFECTIVE_DATES`;</li><li>`DISCOUNT_LIMIT_EMPTY`, `DISCOUNT_LIMIT_EXCEEDED`;</li><li>`TAX_ACCOUNT_MISSING`, `TAX_RATE_NOT_CONFIGURED`.</li></ul> |
| 403 | `TAX_RATE_SELF_APPROVAL`, `FORBIDDEN` (changing the end date of an approved rate without `tax.rates.approve`). |
