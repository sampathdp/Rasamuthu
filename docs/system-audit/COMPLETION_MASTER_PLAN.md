# Completion Master Plan

**Date:** 2026-12-13 · Estimates are **technical effort in person-days** for one developer who already knows the codebase, including tests. They are not commercial quotations, and they do not change the agreed project investment. They assume decisions arrive on time. Blocked work is marked.

## Changes to the proposed stage order, and why

1. **Stage 1 is split into 1a and 1b.**
   - **1a** covers the security and integrity fixes that need no decision, or only a quick one. Start it now.
   - **1b** is offline number reservation. It is **blocked** by BD-01 to BD-05, and it is useless without the Stage 8 offline master-data cache, so 1b is scheduled **together with the Stage 8 cache work**.
2. **The receipts part of Stage 6 moves up, right after Stage 2.** Most of its backend already exists: the receipt service and the sync handler. Without it, cash sales sit in receivables (ACC-03) and representatives cannot record collections. It is the cheapest high-value gap.
3. **Van loading (stock transfers UI, part of Stage 4) moves up next to receipts.** Real van sales need stock on the van, and the ERP cannot put it there today.
4. **Purchasing completion is added to Stage 6:** purchase invoices and supplier payments (ACC-01). The proposed list did not include it, but scenario A cannot finish without it.
5. **Stage 5 (Distribution) is mostly done** (routes, schedules, assignment, GPS monitoring). It shrinks to the remaining items.
6. **Stage 10 items that are cheap and protective move into Stage 1a:** the CI test gate and credential rotation.

Resulting order: **1a → 2 → 6a (receipts) + 4a (van loading) → 3 → 4b → 8 + 1b → 6b → 7 → 5 (remaining) → 9 → 10**

---

## Stage 1a: Security and transaction integrity (no blocking decision)

- **Objective:** close the open security and integrity findings.
- **Functionality:** fixes for SEC-01 to SEC-07, the free-issue control, the CI gate.
- **Backend:**
  - receipt and expense row scope (SEC-05);
  - free-issue guard (SEC-02);
  - customer and warehouse scope in the sync handlers (SEC-03);
  - representative cannot set the price or representative on web invoices (SEC-04);
  - per-type permissions on sync and a restricted cash account (SEC-06);
  - no device approval without a representative (SEC-07);
  - sync limit keyed on user (SEC-14);
  - `server_public_id` on duplicates (G15);
  - lock down `ops.php` (SEC-08);
  - CORS config (SEC-10).
- **ERP frontend:** Origin check in the proxy (SEC-09); require a representative in device approval.
- **Flutter:** none, apart from handling the new rejection codes.
- **Database:** permissions migration (`collections.receipts.view_all`, `expenses.view_all`, an optional free-issue permission); `sync_transactions.server_public_id`.
- **Ops:** rotate the credentials in the committed file and remove it (SEC-01). CI job running PHPUnit (MySQL 8.4), Larastan, Pint, eslint, tsc and flutter test before deploy.
- **Dependencies:** none.
- **Approvals:** BD-10 (free issue), BD-16 (scope), BD-12 for the account restriction (an interim "representative's own cash account" rule is possible).
- **Acceptance:** every SEC test listed in the security audit passes; deploy is blocked when tests fail; no credential file in the repository.
- **Tests:** new `RepresentativeDataSecurityTest` cases; route sweep for cost keys; sync scope tests.
- **Priority:** **Critical**.
- **Effort:** backend 6, frontend 1, CI and ops 2, tests 3 → **12 days**

## Stage 2: Administration and access control

- **Objective:** run the system without API calls by hand.
- **Functionality:** users (create, edit, deactivate, reset password, assign roles); roles and the permission matrix; audit-log viewer; units of measure screen; device screen improvements.
- **Backend:** small additions only (filters on `audit-logs`, user search).
- **ERP:** 4 screens.
- **Flutter:** none.
- **Database:** none.
- **Dependencies:** 1a.
- **Approvals:** BD-17 (role matrix), BD-19 (password and token policy).
- **Acceptance:** an administrator can onboard a representative end to end (user, representative, device approval) in the UI.
- **Tests:** backend already covered. Add the first frontend tests here, after choosing a test runner (needs dependency approval).
- **Priority:** High.
- **Effort:** backend 1, ERP 8, tests 2 → **11 days**

## Stage 6a (moved up): Customer receipts

- **Objective:** record and reverse collections from the ERP and the phone.
- **Backend:**
  - `GET collections/receipts` (row-scoped);
  - payment-method and cash/bank lookups;
  - representative cash-account rule;
  - cash-sale auto-receipt if BD-09 chooses it.
- **ERP:** receipts list, create (allocation to open invoices), detail, reversal.
- **Flutter:** collections screen, offline outbox for `customer_receipt` (the sync handler already exists), receipt history, dashboard collections figure.
- **Database:** none beyond permissions, unless the auto-receipt option is chosen.
- **Dependencies:** 1a (SEC-05, SEC-06).
- **Approvals:** **BD-09, BD-12 (blocking)**.
- **Acceptance:**
  - Scenario D passes on staging.
  - Outstanding falls by the allocated amount.
  - Reversal restores it.
  - Journals balance.
- **Tests:** receipt list scope; mobile outbox for receipts (Flutter); allocation edge cases.
- **Priority:** **High**.
- **Effort:** backend 4, ERP 4, Flutter 6, tests 2 → **16 days**

## Stage 4a (moved up): Van loading

- **Objective:** move stock from the store to vehicle warehouses in the ERP.
- **Backend:** `GET inventory/transfers` list.
- **ERP:** transfer create, post, list and detail.
- **Dependencies:** 1a (warehouse scope).
- **Acceptance:** a representative sees van stock after a transfer is posted; the ledger reconciles.
- **Priority:** High.
- **Effort:** **5 days**

## Stage 3: Commercial configuration

- **Objective:** maintain prices, discounts, tax and credit without API calls.
- **ERP:**
  - price lists and prices, with history and supersede;
  - discount limits;
  - tax types, categories and rates, with an approval queue;
  - credit management view.
- **Backend:** price approval workflow **only if BD-25 asks for it**.
- **Flutter:** none.
- **Dependencies:** Stage 2.
- **Approvals:** **BD-T1 to BD-T3 (blocking for live tax)**, BD-11, BD-23, BD-25, BD-06 (tax GL accounts).
- **Acceptance:** the accountant enters a rate, a second user approves it, and a new invoice shows the tax.
- **Priority:** High (go-live prerequisite).
- **Effort:** ERP 10, backend 0–4 (approval workflow), tests 2 → **12–16 days**

## Stage 4b: Inventory and sales operations

- **Functionality:** stock adjustments UI; reconciliation screen and alert (INV-01); **sales returns and credit notes** (ACC-05); posted-GRN reversal (INV-03); stock counts.
- **Backend:** returns and credit-note services on the existing tables (stock in, journal, customer ledger, tax register); adjustment list; stock count service.
- **ERP:** 4 screens.
- **Flutter:** optional returns capture (later).
- **Dependencies:** 4a.
- **Approvals:** return reasons and policy, damaged-stock handling.
- **Acceptance:** a partial return reduces the invoice balance and puts the stock back, with balanced journals.
- **Priority:** Medium-High.
- **Effort:** backend 10, ERP 7, tests 4 → **21 days**

## Stage 8 + 1b: Mobile completion and offline invoice numbering (together)

- **Objective:** real offline selling with printed, numbered invoices.
- **Backend:**
  - master-data delta endpoints (A11);
  - `mobile/me` (A9);
  - `mobile/dashboard` (A10);
  - invoice preview (A8);
  - number blocks, sync validation and the accept-as-printed review queue (INVOICE_NUMBERING_AUDIT §3).
- **ERP:** number block admin (list, revoke, void, missing-number report); "printed invoice differences" review queue.
- **Flutter:**
  - local cache with schema versioning;
  - offline drafting from the cache;
  - number store with transactional consumption;
  - offline print and reprint;
  - profile, dashboard, tax preview;
  - optional SQLCipher (BD-20).
- **Database:** `invoice_number_blocks`, `reserved_invoice_numbers`, `sales_invoices.number_source`.
- **Field verification:** GPS on physical devices (Doze, OEM battery savers); the certified printer; a two-device offline run of Scenario C.
- **Dependencies:** 1a, 6a.
- **Approvals:** **BD-01 to BD-05, BD-14 (blocking)**, BD-20.
- **Acceptance:** Scenario C passes on two devices: no duplicates, numbers unchanged, reprint identical, a lost-device drill handled.
- **Tests:** INVOICE_NUMBERING_AUDIT §3.7.
- **Priority:** **High** (core business requirement).
- **Effort:** backend 10, ERP 4, Flutter 14, field testing 4, tests 4 → **36 days**. This includes the 25 days estimated in the numbering audit.

## Stage 6b: Finance operations (rest)

- **Functionality:** expenses (list, approve, reject, post UI; maker-checker; input VAT); **purchase invoices and supplier payments** (ACC-01); optional banking (cheques, deposits, bank reconciliation).
- **Approvals:** BD-15, BD-26, BD-T1.
- **Acceptance:** Scenario A reaches supplier balances; the GRNI clearing account clears to zero for matched GRNs.
- **Priority:** Medium-High.
- **Effort:** expenses 6, AP 12, banking 10 (optional) → **18 days without banking, 28 with it**

## Stage 7: Accounting administration

- **ERP:** chart of accounts, journals (draft, post, reverse), financial years and periods, TB, GL, P&L, balance sheet.
- **Backend:** year-end closing; opening-balance import (GL, stock at cost, AR by invoice).
- **Approvals:** BD-06, BD-07, BD-08.
- **Acceptance:** opening balances load and the trial balance balances; a test year closes and retained earnings carry forward.
- **Priority:** High before go-live (opening balances), Medium for the rest.
- **Effort:** ERP 12, backend 9, tests 3 → **24 days**

## Stage 5: Distribution (remaining)

- **Functionality:** vehicle-to-rep assignment UI (W11); "today's route and visit order" on the phone; planned versus actual visit report. No customer coordinates.
- **Approvals:** BD-21 (GPS privacy).
- **Priority:** Medium.
- **Effort:** **7 days**

## Stage 9: Reports and analytics

- **Functionality:** representative performance; inventory valuation as at a date, slow movers; GL-based financial overview; ERP dashboard summary endpoint (A16); CSV/Excel export.
- **Priority:** Medium.
- **Effort:** **12 days**

## Stage 10: Production readiness

- **Functionality:**
  - security re-verification (external pen test recommended);
  - E2E acceptance of scenarios A to E on staging;
  - backups and a restore drill;
  - monitoring and alerting;
  - rollback procedure;
  - in-app update check and minimum version;
  - UAT;
  - training and user manuals;
  - operations runbook.
- **Approvals:** BD-22, BD-24, BD-27.
- **Acceptance:** the readiness checklist in PRODUCTION_READINESS is all "Implemented"; UAT is signed off.
- **Priority:** **Critical before go-live**.
- **Effort:** **22 days** (the CI gate moved to 1a)

## Summary

| Order | Stage | Priority | Blocked by | Effort (days) |
|---:|---|---|---|---:|
| 1 | 1a Security and integrity | Critical | — | 12 |
| 2 | 2 Administration | High | BD-17 (non-blocking) | 11 |
| 3 | 6a Receipts | High | BD-09, BD-12 | 16 |
| 4 | 4a Van loading | High | — | 5 |
| 5 | 3 Commercial configuration | High | BD-T1 to BD-T3 | 12–16 |
| 6 | 4b Inventory and sales operations | Medium-High | return policy | 21 |
| 7 | 8 + 1b Mobile offline and numbering | High | BD-01 to BD-05, BD-14 | 36 |
| 8 | 6b Expenses and AP (+ banking) | Medium-High | BD-15, BD-26 | 18 (28) |
| 9 | 7 Accounting administration | High / Medium | BD-06 to BD-08 | 24 |
| 10 | 5 Distribution remaining | Medium | BD-21 | 7 |
| 11 | 9 Reports | Medium | — | 12 |
| 12 | 10 Production readiness | Critical | BD-22, BD-24, BD-27 | 22 |
| | **Total** | | | **196–200 (206–210 with banking)** |

Some stages can overlap: frontend and Flutter work can run in parallel with backend work. With two developers, calendar time would be roughly 55–65% of the total, depending on how fast decisions arrive.

**Recommended next step:** Stage 1a. It needs no blocking decision, and it closes the open security findings. In parallel, schedule the decision workshop for BD-01 to BD-05, BD-09, BD-12 and BD-T1 to BD-T3, because they gate the three most valuable later stages.
