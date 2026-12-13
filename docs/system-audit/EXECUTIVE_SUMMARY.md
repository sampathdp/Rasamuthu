# Executive Summary: System Gap Audit

**System:** Rasamuthu ERP (the brief calls it "Wellawaya ERP"; the code is mid-rename) · **Date:** 2026-12-13 · **Type:** audit and planning only. No code, data, database or environment was changed.

## 1. Overall status

The **foundation is strong, the product is incomplete, and it is not ready for production.**

- **Backend (Laravel 13):** a well-engineered core. It has:
  - real double-entry accounting with period locks and immutable journals;
  - a ledger-based inventory at weighted-average cost that is reconciled daily;
  - concurrency-safe document numbering;
  - idempotent mobile sync;
  - RBAC on every route;
  - an append-only audit log;
  - effective-dated tax with maker-checker approval.

  Many business workflows exist only as API or only as tables: payables, returns, banking, year-end, stock counts.
- **ERP web (Next.js 16):** about 30 screens, all on live data with no mock screens. It covers master data, stock viewing, GRNs, sales invoices, distribution routes, GPS monitoring and device approval. There are **no screens** for users and roles, accounting, pricing and tax maintenance, adjustments and transfers, receipts or expenses. There are **no automated frontend tests**.
- **Mobile (Flutter):** online selling works end to end: login, device approval, customers, server pricing, discount and credit checks, invoice sync with exactly-once delivery, and GPS tracking. **Offline selling does not work yet**: drafting needs the network, there is no number reservation, and printing happens only after sync. Collections are blocked by missing lookup and list APIs.

## 2. Feature counts (98 rows in the master matrix)

| COMPLETE | PARTIAL | UI ONLY | API ONLY | MISSING | BLOCKED | NEEDS VERIFICATION |
|---:|---:|---:|---:|---:|---:|---:|
| 45 | 14 | 0 | 17 | 17 | 2 | 3 |

| Component | Assessment |
|---|---|
| Backend | Core engines complete and tested. 17 capabilities are API only and 11 are missing (AP, returns, banking, year-end, stock counts, lookups, offline download). |
| ERP web | 26 of 36 audited features complete. Major gaps are the administration, accounting, commercial, inventory-document and finance screens. |
| Flutter | 17 of 34 complete (online selling, GPS). Offline selling, collections and number reservation are open. |

## 3. Critical security issues

| Severity | Issue |
|---|---|
| High | **A file holding user account details is committed to git** (`user details.txtx`). Rotate the credentials and remove the file. |
| High | **Representatives can mark invoice lines as free issue through mobile sync** with no scheme or permission. The invoice posts automatically, and stock leaves at zero price. |
| Medium | Sync does not limit customers or warehouses to the representative. Representatives can set the price and the representative on web invoices. Receipts and expenses have an IDOR. Sync posts documents the role has no permission to post, into any cash account. Device approval is checked only on sync. |
| Fixed (code) | The earlier **invoice IDOR** and **cost-field exposure** are fixed in code, with regression tests. Those tests were not re-run in this audit. |

Detail: [SECURITY_AUDIT.md](SECURITY_AUDIT.md).

## 4. Accounting and inventory risks

- **GRNs credit a clearing account that nothing ever clears.** There are no purchase invoices or supplier payments, so supplier balances do not exist.
- **Cash sales remain in receivables** until a receipt is recorded, and representatives cannot record receipts yet.
- **No returns or credit notes:** only full reversal of an unpaid invoice is possible.
- No year-end closing and no opening-balance import.
- The posting engines themselves are sound. Stock cannot drift from the ledger through application code.

Detail: [ACCOUNTING_INVENTORY_AUDIT.md](ACCOUNTING_INVENTORY_AUDIT.md).

## 5. Offline invoice numbering

Today numbers are safe, assigned by the server under a lock with a unique constraint. They are useless offline, because a customer cannot receive a numbered printed invoice. Server-reserved number blocks per device can be built safely on the existing sequence code. They also need two more things:

1. an **offline master-data cache**, without which nothing can be drafted offline;
2. a business decision that **printed invoices are accepted as printed** and differences are reviewed, instead of being rejected.

Estimated effort: about 25 person-days. It is blocked by five decisions (BD-01 to BD-05). Detail: [INVOICE_NUMBERING_AUDIT.md](INVOICE_NUMBERING_AUDIT.md).

## 6. Major integration gaps

| Scenario | State |
|---|---|
| A: Purchasing | Stops at stock and inventory GL. No supplier balance. |
| B: Online sales | Works. Missing: loading vans from the ERP, approved tax rates, cash-sale treatment. |
| C: Offline sales | Not supported (only offline *sending*) |
| D: Collections | Backend ready. No lookup or list APIs and no screens on either client. |
| E: Distribution | Works end to end, without customer coordinates, by scope decision |

## 7. Business decisions required

There are 30 entries in [BUSINESS_DECISION_REGISTER.md](BUSINESS_DECISION_REGISTER.md). Blocking ones:

- the number series, block policy, accept-as-printed rule, printer and year rollover (BD-01 to BD-05);
- the chart of accounts (BD-06);
- cash-sale treatment (BD-09);
- the representative cash accounts (BD-12);
- tax types, rates, compounding and inclusive pricing (BD-T1 to BD-T3);
- document number formats (BD-24).

## 8. Recommended next stage

**Stage 1a: security and transaction integrity** (about 12 person-days). No blocking decision is needed. It closes all open security findings and adds a CI test gate before deploy. Hold a decision workshop at the same time for the blocking items above.

## 9. Effort by stage (technical person-days)

| Stage | Days |
|---|---:|
| 1a Security and integrity | 12 |
| 2 Administration screens | 11 |
| 6a Customer receipts (moved up) | 16 |
| 4a Van loading (moved up) | 5 |
| 3 Commercial configuration | 12–16 |
| 4b Returns, adjustments, counts | 21 |
| 8 + 1b Mobile offline and numbering | 36 |
| 6b Expenses and payables (+ banking 10) | 18 |
| 7 Accounting administration and opening balances | 24 |
| 5 Distribution remaining | 7 |
| 9 Reports | 12 |
| 10 Production readiness | 22 |
| **Total** | **196–200 (206–210 with banking)** |

These are technical estimates. They do not change the agreed commercial investment. Detail: [COMPLETION_MASTER_PLAN.md](COMPLETION_MASTER_PLAN.md).

## 10. Production readiness

**Not ready.** Deployment automation exists (GitHub Actions to cPanel, signed APK publishing). The following are missing:

- a test gate before deploy;
- backups and a restore drill;
- monitoring and alerting;
- rollback;
- a data-retention policy.

Migrations can fail silently during deploy. Detail: [PRODUCTION_READINESS.md](PRODUCTION_READINESS.md).

## Verification limits of this audit

- **Run and passing:** Flutter tests (70/70), `flutter analyze` (0 errors or warnings), ESLint and TypeScript (clean).
- **Not run:**
  - the backend PHPUnit suite, because it migrates its test database, which the audit rules forbid, and the local PHP 8.2 cannot load Laravel 13;
  - Larastan, for the same PHP reason.

Backend test results are quoted from the 2026-12-11 report (205 passing). A static count now finds 254 test methods.

## Document set

1. [MASTER_FEATURE_MATRIX.md](MASTER_FEATURE_MATRIX.md)
2. [SECURITY_AUDIT.md](SECURITY_AUDIT.md)
3. [ACCOUNTING_INVENTORY_AUDIT.md](ACCOUNTING_INVENTORY_AUDIT.md)
4. [INVOICE_NUMBERING_AUDIT.md](INVOICE_NUMBERING_AUDIT.md)
5. [API_GAP_ANALYSIS.md](API_GAP_ANALYSIS.md)
6. [DATABASE_AUDIT.md](DATABASE_AUDIT.md)
7. [END_TO_END_WORKFLOW_AUDIT.md](END_TO_END_WORKFLOW_AUDIT.md)
8. [TESTING_AND_QA_REPORT.md](TESTING_AND_QA_REPORT.md)
9. [PRODUCTION_READINESS.md](PRODUCTION_READINESS.md)
10. [BUSINESS_DECISION_REGISTER.md](BUSINESS_DECISION_REGISTER.md)
11. [COMPLETION_MASTER_PLAN.md](COMPLETION_MASTER_PLAN.md)
12. [FILE_REFERENCE_INDEX.md](FILE_REFERENCE_INDEX.md)
