# End-to-End Workflow Audit

**Date:** 2026-12-13 · **Method:** each step traced through UI → API → service → tables. **No workflow was executed against a database in this audit.** "Works" means the full code path exists and has a backend test. It does not mean someone ran it end to end on staging.

Legend: ✅ path complete · ◐ partial · ❌ missing · ⛔ blocked by a decision

## Scenario A: Purchasing

| # | Step | Status | Evidence / gap |
|---|---|---|---|
| 1 | Create supplier | ✅ | ERP `/suppliers` → `POST master-data/suppliers` (SupplierApiTest) |
| 2 | Create GRN | ✅ | `/purchasing/grn#new` → `POST purchasing/grns` |
| 3 | Receive products | ✅ | GRN lines with unit cost |
| 4 | Post GRN | ✅ | `POST grns/{id}/post` (GoodsReceivedNoteApiTest) |
| 5 | Stock increase | ✅ | `InventoryLedgerService` priced receipt; WAC updated |
| 6 | Accounting entries | ◐ | Dr Inventory / Cr GRNI clearing only (ACC-01) |
| 7 | Supplier balance | ❌ | No purchase invoice, AP or supplier payment |

**Missing:** purchase invoice, supplier payment, supplier statement, posted-GRN reversal. **Tests missing:** a GRN-to-invoice-to-payment flow. **Risk:** payables invisible in the GL.

## Scenario B: Sales (online mobile)

| # | Step | Status | Evidence / gap |
|---|---|---|---|
| 1 | Configure customer | ✅ | ERP customers |
| 2 | Configure product | ✅ | ERP products |
| 3 | Configure price list | ◐ | Only "selling price on the default list" from the product form. Price lists, effective dates and discount limits are API only. |
| 4 | Configure tax | ◐ / ⛔ | API only. **No rates are seeded.** Rates need the accountant's input and a second person's approval (BD-T1). |
| 5 | Configure credit limit | ✅ | `PUT customers/{id}/credit` from the customer form |
| 6 | Assign representative | ✅ | Customer default representative, route assignment, device approval |
| 7 | Create mobile invoice | ✅ | `invoice_create_screen.dart` (online) |
| 8 | Print invoice | ◐ | Prints **after sync** only. Uncommitted code. Not checked on a physical printer. |
| 9 | Synchronise | ✅ | `POST mobile/sync` (MobileSyncTest) |
| 10 | Post invoice | ✅ | Automatic on sync |
| 11 | Stock deduction | ✅ | From the selected warehouse. That warehouse is **not checked** against the representative's van (SEC-03). The ERP **cannot load vans** (transfers are API only). |
| 12 | Accounting entries | ✅ | `buildJournal` (SalesInvoicePostingTest) |
| 13 | Customer outstanding | ✅ / ◐ | Updated. Cash sales also show as outstanding (ACC-03). |

**Blocking gaps for real operation:** van loading UI (W17), tax configuration, cash-sale treatment.

## Scenario C: Offline sales

| # | Step | Status | Evidence / gap |
|---|---|---|---|
| 1 | Allocated number range | ⛔ | Not built (BD-01 to BD-05) |
| 2 | Disconnect | — | — |
| 3 | Create invoice offline | ❌ | Drafting needs live price, discount and credit calls. No local cache (M22, M34). |
| 4 | Print offline | ❌ | Printing needs a server invoice |
| 5 | More offline invoices | ❌ | — |
| 6 | Reconnect | — | — |
| 7 | Synchronise | ✅ | Outbox resends invoices that *were drafted online* and failed to send |
| 8 | Retry | ✅ | The same `client_transaction_id` and bytes are resent. `duplicate` counts as confirmed. |
| 9 | No duplicates | ✅ | Three unique constraints, plus a parallel test |
| 10 | Numbers unchanged | ⛔ | Numbers are assigned at sync today |

**Conclusion:** today the app supports *offline sending*, not *offline selling*. Building offline selling needs Stage 1b and the Stage 8 cache together.

## Scenario D: Collections

| # | Step | Status | Evidence / gap |
|---|---|---|---|
| 1 | Open customer outstanding | ✅ | Mobile customer detail; ERP ageing |
| 2 | Record receipt | ◐ | Backend: `POST collections/receipts` (web) and the `customer_receipt` sync type. **No ERP screen, no mobile screen.** |
| 3 | Select payment method | ❌ | No lookup API (A2) |
| 4 | Select cash/bank account | ❌ | No lookup API. No rule for which accounts reps may use (BD-12). |
| 5 | Post receipt | ✅ (API) | `CustomerReceiptService::post` |
| 6 | Outstanding reduced | ✅ (API) | Allocation, explicit or oldest-first (CustomerReceiptTest) |
| 7 | Accounting entries | ✅ (API) | Dr cash/bank, Cr AR |
| 8 | Reverse receipt | ✅ (API) | `POST receipts/{id}/reverse` restores invoice balances |

**Missing:** receipts list (A1), lookups (A2), row scope (SEC-05), UI on both clients, cheque lifecycle and deposits.

## Scenario E: Distribution

| # | Step | Status | Evidence / gap |
|---|---|---|---|
| 1 | Create route | ✅ | ERP `/distribution/routes` (RouteManagementTest) |
| 2 | Visiting days | ✅ | Weekday schedules |
| 3 | Assign representative | ✅ | Per weekday, overlap-checked |
| 4 | Assign vehicle | ✅ | Per weekday on the schedule. The standing `vehicle_assignments` table is API only. |
| 5 | Assign customers | ✅ | Assign, move, remove, with history |
| 6 | Visit order | ✅ | `PUT routes/{id}/customers/sequence` |
| 7 | Start mobile GPS | ✅ | tracking_controller (emulator-tested) |
| 8 | Upload GPS points | ✅ | `gps_points` sync |
| 9 | View history in ERP | ✅ | `/gps/history` (GpsMonitoringTest) |

**Gap:** the phone does not show "today's route and visit order" to the representative. Planned versus actual visits are not compared. No customer coordinates are involved, by scope decision.

## Cross-cutting tests missing

There is no automated **cross-application** test. A staging run of scenarios A, B and D, plus a two-device run of C once it is built, belongs in Stage 10 UAT.
