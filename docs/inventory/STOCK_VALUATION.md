# Stock Valuation

Method: **perpetual FIFO per warehouse** ([ADR-0014](../architecture/ADR/0014-fifo-costing.md)). Requires accountant confirmation as policy.

## Layers

A receipt creates a layer: quantity, unit cost, date, batch reference and batch sale prices. Issues take the oldest layer first (date, then creation order). `inventory_valuations` holds the total quantity and value per product and warehouse; its average cost is for information and for receipts that state no cost.

| Movement | Effect on layers |
|---|---|
| Receipt, production, opening, gain | New layer at the given cost |
| Sale, write-off, loss | Oldest layers first |
| Transfer | The same layers move, keeping date, cost and prices |
| Return against an invoice | Back into the layers the sale took, last taken first |
| Return without an invoice | New layer dated the return day, at the average cost |
| Reversal | Exact opposite, per layer. Refused if the stock has since been used |

Precision: unit cost DECIMAL(18,6); movement total and layer value DECIMAL(20,4); taking the rest of a layer takes its whole remaining value, so no residue is left. Journal amounts are rounded to 2 decimals (HALF_UP).

## Worked example (from `InventoryLedgerTest`)

| Step | Layers | Issue cost |
|---|---|---|
| Receive 100 @ 50.00 | 100@50 | |
| Receive 50 @ 62.00 | 100@50, 50@62 | |
| Issue 30 | 70@50, 50@62 | 1,500.0000 |
| Issue 80 | 40@62 | 4,120.0000 |

## Cutover from weighted average

Migration `2027_01_02_000100` made one opening layer per product, warehouse and batch, dated the migration day, with the quantity and value then held. Earlier documents and journals are unchanged.

## Packaging-level costing for manufactured goods

Phase 2 production will receive finished goods at actual cost: raw materials + packaging + labour/overhead absorbed, with variances to `production_variance`. Example: a 25 kg Sambol batch packed into 7 g packets yields about 3,571 packets before wastage. Until then, finished goods enter at a cost given on the opening/adjustment document.

## Negative stock

Not allowed. A layer cannot be below zero, so the warehouse setting `allow_negative_stock` is no longer applied and was removed from the screens. The cutover migration stops if any stock is negative.
