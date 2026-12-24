# ADR-0014: Perpetual FIFO costing with stock layers

Status: Accepted. Replaces [ADR-0006](0006-weighted-average-costing.md).

**Decision.** Stock is held in layers per product and warehouse (`stock_layers`). Issues are costed from the oldest layer first, by receipt or production date. `InventoryLedgerService` remains the only writer; `StockLayerService` picks the layers and `stock_layer_entries` records what each movement did. A warehouse's `allow_negative_stock` setting is not applied.

**Billing below zero.** A sales invoice may take a product below zero up to `products.negative_stock_limit` (default 100 base units, per warehouse; 0 blocks it). No other movement may, and batch tracked products never do. The shortfall is a layer with a negative remaining quantity, costed at the warehouse's average cost, else the standard cost. The next stock to arrive fills it first; the difference to the real cost stays in the value of the stock that is left over.

**Why.** The business sells food in production order and each batch carries its own sale price.

**Requires business confirmation.** The company accountant must confirm FIFO as the inventory accounting policy.
