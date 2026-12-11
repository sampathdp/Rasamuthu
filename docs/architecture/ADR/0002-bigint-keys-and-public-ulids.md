# ADR-0002: BIGINT primary keys, ULID public identifiers

Status: Accepted

**Decision.** Every table uses an auto-increment BIGINT `id` for joins and foreign keys. Entities exposed through the API also have a unique `ulid` CHAR(26) column (`publicId()` macro, `HasPublicUlid` trait). Route model binding resolves by ULID, and API resources return the ULID as `id`.

**Why.** Compact, ordered clustered indexes for InnoDB. Sequential ids, which reveal business volumes, are never exposed through resources. Mobile clients can generate ULIDs offline (`client_transaction_id`).

**Known gap.** Some write endpoints still accept internal integer ids for referenced master data (`branch_id`, `customer_id` …): sales invoices, stock adjustments and transfers, expenses, receipts and device approval. Mobile sync payloads already use ULIDs throughout.

**Phase 2.1 update.** The master-data APIs exist now and take ULIDs only. The seven reference tables that had no public id (`product_categories`, `units_of_measure`, `tax_categories`, `customer_categories`, `payment_terms`, `price_lists`, `sales_routes`) received a backfilled `ulid`, so every record a client can reference now has one. The older endpoints are unchanged so existing clients keep working. The migration path: add ULID-accepting versions of those endpoints under `/api/v2` (or accept both forms in v1 for a deprecation period), migrate the web client, then retire the integer form.

**Web client update.** The "accept both forms in v1" path is in use for the endpoints the web client calls. `PublicIdInput::toInternalIds()` replaces a ULID with the internal id before validation, so the existing integer rules still apply and an unknown ULID fails validation like an unknown id. It covers sales invoice creation (branch, customer, warehouse, representative, vehicle, price list, and item product and unit), the sales invoice list filters (customer, representative), and the inventory balance and movement filters (product, warehouse). Stock adjustments and transfers, expenses, receipts and device approval still take integer ids. The new goods received note API (`purchasing/grns`) takes ULIDs only.
