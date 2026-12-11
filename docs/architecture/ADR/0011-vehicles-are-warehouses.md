# ADR-0011: Vehicles are warehouses

Status: Accepted

**Decision.** A vehicle that carries stock has a warehouse of type `vehicle` (`warehouses.vehicle_id` is unique). Loading and unloading are stock transfers (`transfer_type` `vehicle_load` / `vehicle_unload`). Van sales issue stock from the vehicle warehouse.

**Why.** One inventory ledger, valuation and negative-stock rule for every place stock can be. Vehicle stock appears in balances, reconciliation and valuation without special cases.
