# Stock Valuation

Method: **perpetual weighted average per product per warehouse** ([ADR-0006](../architecture/ADR/0006-weighted-average-costing.md)). Requires accountant confirmation as policy.

## Formulas

Let Q, V be the valuation quantity and value before a movement.

| Movement | Unit cost used | New Q | New V |
|---|---|---|---|
| Receipt of q at cost c | c (given) | Q + q | V + q·c |
| Issue of q (q < Q) | V / Q at scale 6 | Q − q | V − q·(V/Q) |
| Issue of the last units (q = Q) | V / Q | 0 | **0**: the whole remaining value is issued, so no residue is left behind |
| Transfer in | exact total cost of the paired transfer out | Q + q | V + cost_out |
| Reversal | original movement's unit cost | | |

Precision:

- unit cost DECIMAL(18,6);
- movement total cost and valuation value DECIMAL(20,4);
- journal amounts are rounded to 2 decimals (HALF_UP) when posted.

Any difference between Σ rounded journal amounts and the 4-decimal inventory value appears in the reconciliation `gl_difference`. With 2-decimal costs (the normal case) it is zero.

## Worked example (from `InventoryLedgerTest`)

| Step | Q | V | Avg |
|---|---|---|---|
| Receive 100 @ 50.00 | 100 | 5,000.0000 | 50.000000 |
| Receive 50 @ 62.00 | 150 | 8,100.0000 | 54.000000 |
| Issue 30 | 120 | 6,480.0000 | 54.000000 (issue cost 1,620.0000) |

## Packaging-level costing for manufactured goods

Phase 2 production will receive finished goods at actual cost: raw materials + packaging + labour/overhead absorbed, with variances to `production_variance`. Example: a 25 kg Sambol batch packed into 7 g packets yields about 3,571 packets before wastage. Until then, finished goods enter at a cost given on the opening/adjustment document.

## Negative stock

Disallowed by default. If a warehouse is configured with `allow_negative_stock`, issues below zero cost at the current average. **The value of negative stock is an estimate**, and later receipts true it up. Enabling it requires business approval.
