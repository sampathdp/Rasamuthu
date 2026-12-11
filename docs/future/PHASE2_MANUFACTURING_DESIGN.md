# Phase 2: Manufacturing (Design Only)

> **Not implemented.** This is the database and posting design Phase 1 was built to accommodate. No manufacturing workflow exists in the code. Quantities and yields below are illustrations, not company data.

## Existing Phase 1 hooks

| Hook | Where |
|---|---|
| Product types `raw_material`, `packaging_material`, `semi_finished`, `finished_good`; `is_manufactured` | `products` |
| Unit conversions with 8-decimal factors (KG ↔ G ↔ packet) | `product_units`, `units_of_measure` |
| Warehouse types `raw_material`, `work_in_progress`, `packing`, `finished_goods`, `damaged` | `warehouses` |
| Movement types `production_issue`, `production_receipt`, `production_wastage` | `stock_movements` |
| Batches with manufacture/expiry dates | `inventory_batches` |
| Account mappings `work_in_progress`, `production_variance`; accounts 1310 raw materials, 1320 packaging, 1330 WIP, 5020 wastage, 5030 variances, 5040 direct labour | chart of accounts |
| Journal source `manufacturing` | `JournalSource` enum |

## Proposed tables

| Table | Key columns |
|---|---|
| `bills_of_materials` | ulid, product_id (output), version, output_quantity, output_unit_id, expected_yield_percent, status (draft/active/archived), effective_from/to, approved_by |
| `bom_components` | bom_id, component_product_id, quantity per output, unit_id, scrap_percent, component_role (raw_material / packaging) |
| `production_stages` | code, name, sequence (mixing, cooking, packing …) |
| `work_centers` | code, name, branch_id, cost_rate_per_hour (unitCost) |
| `production_orders` | ulid, order_number (`PRD-YYYY-NNNNNN`), bom_id, product_id, planned_quantity, planned_date, source/WIP/output warehouse ids, status (draft/released/in_progress/completed/closed/cancelled), batch_id |
| `production_material_issues` + items | order_id, product, quantity, warehouse, batch, posted stamps: each posts `production_issue` movements |
| `production_outputs` | order_id, product_id, quantity, batch_id, warehouse_id, unit_cost: posts `production_receipt` |
| `production_wastage` | order_id, product_id, quantity, reason, stage_id: posts `production_wastage` |
| `production_labour` / `production_overheads` | order_id, work_center_id, hours/amount (Phase 3 links to employees) |
| `quality_checks` | order_id or batch_id, parameter, result, passed, checked_by |

## Example: Sambol 25 kg batch to 7 g packets

1. Release a production order for one 25 kg Sambol batch.
2. **Issue** raw materials per BOM from the raw-material store to WIP (`production_issue` out of the raw-material store, in to the WIP warehouse at the same cost).
3. Cook 25 kg of Sambol (semi-finished, tracked in KG in WIP).
4. **Pack**: issue 25 kg semi-finished plus packaging film and cartons. The theoretical output is 25,000 g ÷ 7 g ≈ 3,571 packets. Record actual packets (for example 3,520) and wastage (51 packets' worth, `production_wastage`).
5. **Receive** finished packets into the finished-goods store (`production_receipt`). Unit cost = (materials + packaging + absorbed labour/overhead) ÷ good output.

## Posting design (single `JournalPostingService`, source `production_order`)

| Event | Dr | Cr |
|---|---|---|
| Material issue | WIP (1330) | Raw materials / packaging inventory |
| Labour & overhead absorption | WIP | Direct labour (5040) / overhead absorbed |
| Finished goods receipt | Finished goods inventory | WIP (at standard or actual cost) |
| Abnormal wastage | Production wastage (5020) | WIP |
| Order close (residual WIP) | Production variance (5030) | WIP (or reverse) |

Invariant: a closed order leaves WIP at zero for that order. The reconciliation service gets a WIP check.

## Decisions requiring business confirmation

Actual vs standard costing; how labour and overheads are absorbed; whether yield loss is normal (absorbed in cost) or abnormal (expensed); batch numbering and expiry rules; quality check parameters.
