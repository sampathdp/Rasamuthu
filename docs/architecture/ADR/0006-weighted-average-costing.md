# ADR-0006: Perpetual weighted-average costing per product and warehouse

Status: Accepted. FIFO/batch costing is a possible future option and is not implemented.

**Decision.** Each (product, warehouse) has a running quantity and value in `inventory_valuations`. Receipts add at their cost; issues remove at the current average; the last unit out removes the whole remaining value. Transfers move the exact value issued from the source (`inheritCostFromIndex`).

**Why.** It suits a food manufacturer and distributor with frequent small issues and many vehicle stores, it is simple to explain to accountants, and it reconciles exactly to the GL. See [STOCK_VALUATION.md](../../inventory/STOCK_VALUATION.md).

**Requires business confirmation.** The company accountant must confirm weighted average as the inventory accounting policy.
