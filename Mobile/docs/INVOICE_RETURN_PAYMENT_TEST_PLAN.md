# Test plan: returns and payments on mobile invoices

Scope: a representative's invoice built on the phone that also carries returned goods
(`returns`) and, on a credit sale, money taken now (`payments`). Covers the phone (draft rules,
totals, payload, offline balances, printed receipt) and the server (`SalesInvoiceSyncHandler`
posting the invoice, the return and the receipt in one transaction).

Out of scope: the web invoice editor, returns against an existing invoice (return screen),
unlinked returns, collections outside an invoice.

## Rules under test

1. Returned goods are valued at the configured price (or a typed credit price with
   `sales.prices.override`) and deducted from the invoice before any payment.
2. Payments belong to credit sales only. A cash sale is paid in full at the point of sale.
3. Paying more than the invoice owes is allowed. The server settles the invoice and keeps the
   excess on the receipt as unallocated customer credit. The phone shows the excess and never
   blocks saving for it.
4. A return worth more than the invoice settles the invoice in full; the rest is customer credit.
5. The credit-limit check uses the invoice total before returns (as the server does).
6. Everything posts once: a retried sync returns `duplicate` and creates nothing new.
7. A failure in any part (invoice, return, payment) posts nothing.

## Phone: automated (Mobile/test/features/invoice_return_payment_test.dart)

| ID | Case | Expected |
|----|------|----------|
| M1 | Return 1 unit on a 2-unit invoice | Return value = price x qty; payable = net - return |
| M2 | Return worth more than the invoice | Payable is 0, never negative; invoice still submittable |
| M3 | Return quantity cleared / zero | Blocks with "Return CODE: Enter the returned quantity." |
| M4 | Typed credit price not a positive number | Blocks with credit-price message |
| M5 | Same product returned twice | Second add ignored |
| M6 | Return price lookup fails | Not blocking; return counts 0 in preview |
| M7 | Credit sale, partial payment | Balance = payable - paid; no excess |
| M8 | Credit sale, payment above total | Submittable; excess = paid - payable |
| M9 | Full payment entered, then a return added (client report) | Submittable; excess = return value |
| M10 | Prices exclude tax and tax not previewed | Total unknown: no excess shown, still submittable |
| M11 | Switch credit to cash with payments entered | Payments not sent; payload has no `payments` |
| M12 | Change customer | Payments dropped; same customer keeps them |
| M13 | Payload with returns and payments | Field names, 4-dp quantity, 2-dp amounts, `unit_price` only when typed, condition, cheque date |
| M14 | Submit offline with return and overpayment | Customer balance = before + (net - returns) - payments |
| M15 | Snapshot refresh with that invoice still pending | Re-applied with the same amount as M14 (net after returns) |
| M16 | Remove return / remove payment | Totals and excess update |

## Server: automated (backend/tests/Feature/MobileSync/MobileSyncReturnPaymentTest.php)

| ID | Case | Expected |
|----|------|----------|
| B1 | Cash sale with a sellable return | Invoice paid; return posted against it; cash collected = total - return; stock back in van |
| B2 | Cash sale with a damaged return | Same money; stock not restocked |
| B3 | Cash sale, return worth more than the invoice | Invoice paid by the return; no cash; excess return is customer credit |
| B4 | Credit sale, return + partial payment | Return first, then payment; balance = total - return - paid |
| B5 | Credit sale, payment above the total | Invoice paid; receipt keeps excess unallocated; customer balance negative |
| B6 | Credit sale, full payment then return (client report) | Invoice paid; excess = return value unallocated |
| B7 | Payment on a cash sale | `PAYMENT_ON_CASH_SALE`; nothing posted |
| B8 | Return without `sales.returns.create` | `RETURN_NOT_ALLOWED`; nothing posted |
| B9 | Credit price above configured, no override | `PRICE_OVERRIDE_NOT_ALLOWED`; invoice, return, receipt all rolled back |
| B10 | Retry the same transaction | `duplicate`; one invoice, one return, one receipt |
| B11 | Bad stock condition | Rejected by validation |
| B12 | Every case | Journals balance; receivables subledger = control account |

## Manual checks on a device

| ID | Case | Expected |
|----|------|----------|
| D1 | Full payment, then a return | Yellow notice with the extra amount; "Kept as customer credit" row; Review enabled |
| D2 | Review sheet | Returns, payments, balance and kept-as-credit rows correct |
| D3 | Printed receipt | Returned items, returns total, payments, balance |
| D4 | Airplane mode submit, then reconnect | Invoice saved, sent later once; customer balance on phone matches server after refresh |
