# Invoice Workflow

## Principle

The server is authoritative for prices, discounts, discount limits, tax, credit, stock, invoice numbers and postings. The app collects the representative's choices (customer, warehouse, products, quantities, discount %, payment type), shows server-provided previews, and submits. The figures on a confirmed invoice are always the ones the server returns.

## Steps in the app

| Step | What the app does | Endpoint |
|---|---|---|
| 1. Customer | Representative picks from their own customers (backend scope) | `GET master-data/customers` |
| 2. Warehouse | Active, sellable-stock warehouses | `GET master-data/warehouses?is_active=1&is_sellable_stock=1` |
| 3. Payment type | Cash, or Credit if the customer allows credit | — |
| 4. Products | Sellable, active products | `GET master-data/products?is_sellable=1` |
| 5. Price per line | Resolved for the customer, sales unit and today | `GET pricing/price-lookup` |
| 6. Stock per line | Balance in the chosen warehouse (warning only) | `GET inventory/balances` |
| 7. Discount | Line discount % checked against configured limits | `POST pricing/discount-check` |
| 8. Tax | Preview only if the user has `tax.view`; otherwise "calculated by the server" | `POST tax/calculate` |
| 9. Credit | For credit sales, exposure check with the preview amount | `GET commercial/customers/{id}/credit-check` |
| 10. Review | Summary sheet; explicit "Submit invoice" | — |
| 11. Submit | Saved to the outbox, then sent | `POST mobile/sync` (`sales_invoice`) |
| 12. Result | Server invoice (number, totals, tax breakdown) | `GET sales/invoices/{server_id}` |

Representatives with the default role do not hold `tax.view`, so in practice tax is not previewed; the final tax appears on the posted invoice. See audit gap G7 and backend requirement 6 (an invoice preview endpoint).

Preview figures (subtotal, discounts, net) are labelled "preview". Subtotal = server price × entered quantity, rounded to 2 decimals with exact decimal arithmetic. The discount amount is the one the discount-check endpoint returns.

## Blocking checks before submission (user experience only)

The app disables "Review invoice" when:

- no customer, no warehouse or no line;
- a quantity is empty, zero, negative or has more than 4 decimals (server rule `decimal:0,4`, `gt:0`);
- a discount is outside 0–100 %;
- the price lookup failed, found no price, or answered `PRICE_AMBIGUOUS`;
- the discount check says the limit is exceeded and the user cannot override;
- a credit sale is chosen for a customer without credit, or the credit check says `not_allowed`, or `requires_override` without override permission;
- the device is not approved.

Insufficient stock is only a warning: the server makes the stock decision at posting.

These checks never replace server validation. Every rule is enforced again by the server.

## Submission payload

Exactly the `SalesInvoiceSyncHandler::rules()` contract:

```json
{
  "batch_id": "<ULID>",
  "app_version": "1.0.0+1",
  "items": [{
    "client_transaction_id": "<ULID>",
    "type": "sales_invoice",
    "client_created_at": "2026-12-12T04:15:00.000Z",
    "payload": {
      "customer_id": "<customer ULID>",
      "warehouse_id": "<warehouse ULID>",
      "sale_type": "cash | credit",
      "invoice_date": "2026-12-12",
      "latitude": 6.7341235, "longitude": 81.1012346,
      "notes": "optional",
      "items": [
        {"product_id": "<ULID>", "unit_code": "BTL", "quantity": "2.5000", "discount_percent": "3.0000", "is_free_issue": false}
      ]
    }
  }]
}
```

Header: `X-Device-Id: <device_identifier>`. No price, tax or total is sent; the server ignores client prices for mobile invoices anyway. Latitude/longitude are included only when tracking has a fix less than 5 minutes old. `invoice_date` is today in Asia/Colombo.

The server creates **and posts** the invoice in one step, using the representative assigned to the device.

## Exactly-once guarantee

1. A new ULID `client_transaction_id` is generated per invoice.
2. The id and the exact payload JSON are written to the local `outbox` table **before** the first request.
3. Every retry sends the same id and the same bytes. The server stores a SHA-256 of the payload and answers `duplicate` with the original invoice reference if it already applied it. A changed payload under the same id would be rejected (`CLIENT_ID_CONFLICT`), which cannot happen because the stored bytes are reused.
4. Status handling:

| Server answer | Outbox status | App behaviour |
|---|---|---|
| `processed` | synced | Shows the server invoice |
| `duplicate` | synced | Shows the server invoice (already posted earlier) |
| `rejected` | rejected | Shows the backend error code and message. Never resent. User may remove it and create a corrected invoice |
| `failed` | pending | "Not confirmed"; retry is safe |
| network error, timeout, 5xx, 401, 403 | pending | "Not confirmed"; retry is safe |

5. "Submit" is guarded against double taps (controller flag and disabled button). A test sends two concurrent submits and verifies one request and one outbox row.
6. Pending invoices cannot be discarded from the phone, because the server may already hold them. They are re-sent when the Invoices tab opens, when the app resumes, or with "Retry now".
7. The app never creates a local invoice record after the server confirmed one; the server invoice is fetched by its id.

## Error messages

Backend codes mapped to plain messages (the server message is appended because it names the product, customer or limit): `INSUFFICIENT_STOCK`, `PRODUCT_NOT_SELLABLE`, `CUSTOMER_NOT_ACTIVE`, `WAREHOUSE_NOT_SELLABLE`, `PRICE_NOT_FOUND`, `PRICE_BELOW_MINIMUM`, `PRICE_AMBIGUOUS`, `INVALID_DISCOUNT`, `DISCOUNT_LIMIT_EXCEEDED`, `TAX_RATE_NOT_CONFIGURED`, `CREDIT_NOT_ALLOWED`, `CREDIT_LIMIT_EXCEEDED`, `PERIOD_CLOSED`, `VALIDATION_FAILED`, `FORBIDDEN`, `DEVICE_NOT_ACTIVE`, `DEVICE_NOT_ASSIGNED_TO_USER`, `CLIENT_ID_CONFLICT`.

## History and preview

- Invoices tab: server list (`GET sales/invoices`), filters All / Today / Unpaid / Part paid, search by invoice number, plus a "Not confirmed by the server" section for outbox entries.
- Invoice screen: document-style preview of the server invoice (lines, per-line tax, gross, discounts, net, tax, total, paid, balance), with "Copy as text" for sharing through any app. PDF and Bluetooth printing are not in this release.

## Prerequisites on the backend for a working demo

- The representative's user is linked to a `sales_representatives` row (`user_id`).
- The device is approved and assigned to that representative (`POST mobile/devices/{id}/approve` with `sales_representative_id`). Without the assignment, mobile invoices have no representative and do not appear in the representative's invoice list (audit G8).
- Approved tax rates, prices on the price list, stock in the selected warehouse, and an open accounting period for today.
