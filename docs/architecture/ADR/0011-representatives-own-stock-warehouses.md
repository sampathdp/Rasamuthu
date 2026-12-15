# ADR-0011: Representatives own stock warehouses (there are no vehicles)

Status: Accepted. Supersedes the earlier "vehicles are warehouses" decision.

**Decision.** The system has no vehicle master data. A sales representative carries stock in their own warehouse of type `representative` (`warehouses.sales_representative_id` is unique). The warehouse is created with the representative. Loading and unloading are stock transfers (`transfer_type` `representative_load` / `representative_unload` / `representative_damage`). Rep sales issue stock from the representative's warehouse. Invoices, expenses, GPS points, route schedules and journal lines are dimensioned by representative only.

**Why.** The client does not manage vehicles. One inventory ledger, valuation and negative-stock rule for every place stock can be; stock follows the person who sells it, with no assignment history to keep consistent.

**Rules.** A representative cannot be deactivated while their warehouse holds stock. Their branch cannot change once their warehouse has stock movements. Representative warehouses are never created through the warehouse API.
