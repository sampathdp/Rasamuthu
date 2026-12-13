# Technical Completion Report: ERP Backend & Database Foundation

**Project:** Rasamuthu Integrated ERP · **By:** CodePlay Studios · **Scope:** backend, database and API foundation (no frontend, no mobile app) · **Date:** 2026-12-10

## Summary

A working Laravel 13 / MySQL 8.4 modular-monolith backend is in place. It has a 116-table schema and real double-entry accounting, a ledger-based inventory with weighted-average valuation, concurrency-safe numbering, idempotent APIs, an offline mobile sync protocol, RBAC, audit logging, and effective-dated tax calculation with no rates invented.

**Verification:**

- 91 automated tests (438 assertions) pass against an isolated MySQL 8.4 test database. They include real multi-process concurrency tests, which found and fixed two deadlocks.
- Larastan level 5 reports 0 errors.
- Pint passes.
- The OpenAPI document is generated from code.

This is a **foundation**, not a finished ERP. Purchasing, returns, banking, master-data APIs, year-end closing, manufacturing and payroll are designed in the schema but their workflows are not implemented. Nothing has been deployed to production.

Legend: ✅ done · ◐ partial · ○ not done · — not applicable

## Deliverables

| # | Deliverable | Implemented | Tested | Documented | Planned but not implemented | Requires business confirmation |
|---|---|---|---|---|---|---|
| 1 | Working Laravel backend foundation | ✅ Laravel 13, PHP ≥ 8.3, Redis, scheduler, error envelope, request ids, structured API log | ✅ 91 tests | ✅ ARCHITECTURE | Queue-based sync processing; production deployment | Hosting environment |
| 2 | MySQL database schema | ✅ 116 tables, MySQL 8.4/InnoDB, DECIMAL money, FKs, CHECKs, triggers | ✅ DatabaseIntegrityTest (no floats, precision, FK indexes, checks, append-only) | ✅ DATABASE_DESIGN | Partitioning of growth tables | — |
| 3 | Complete migrations | ✅ 17 ordered migrations with working `down()` | ✅ fresh migrate, full reset and re-migrate verified; migrated on every test run | ✅ DATABASE_DESIGN | — | — |
| 4 | Entity relationship diagram | ✅ | — | ✅ ERD.md (Mermaid, by domain) | — | — |
| 5 | Table catalog and data dictionary | ✅ generated from the live schema (`erp:schema-docs`) | ✅ generator run, 0 undocumented tables | ✅ TABLE_CATALOG, DATA_DICTIONARY | — | — |
| 6 | Modular backend structure | ✅ 20 modules under `app/Modules`, single-writer services | ✅ indirectly by all feature tests | ✅ MODULE_ARCHITECTURE, ADR-0001 | Services for Purchasing, Returns/Credit notes, Banking, Tax adjustments/payments (tables exist) | — |
| 7 | Authentication foundation | ✅ Sanctum bearer tokens with expiry, lockout, login history, password policy, change password, device-linked tokens, `erp:create-admin` (no default credentials) | ✅ AuthenticationTest (8) | ✅ SECURITY | Self-service password reset, 2FA | Password policy, token lifetime |
| 8 | Role and permission foundation | ✅ 51 permissions, 8 roles, Gate integration, cached resolver, row-level rep scope, device ownership | ✅ AuthorizationTest (9): every route authenticated and permission-guarded | ✅ SECURITY, ADR-0007 | Branch-level data scoping | Role-to-permission matrix per job |
| 9 | Audit logging foundation | ✅ append-only `audit_logs` (DB triggers), secret redaction, events for login, roles, postings, reversals, periods, devices, overrides | ✅ tamper-proof and no-secrets tests | ✅ SECURITY | Audit report UI/export; per-field diff for all master data | Retention period |
| 10 | Accounting engine foundation | ✅ CoA (57 accounts), mappings, periods, single posting service, balance and duplicate guards, reversal, immutability triggers; trial balance, GL, P&L, balance sheet; postings for sales, receipts, expenses, stock | ✅ JournalPostingTest, JournalApiTest, sales/receipt tests (sub-ledger = control) | ✅ ACCOUNTING_DESIGN, JOURNAL_POSTING_RULES, FINANCIAL_REPORT_LOGIC | Year-end closing, opening-balance import, purchasing and returns postings, bank reconciliation, input tax on expenses, multi-currency | Chart of accounts, mappings, FY start month, cash-sale and free-issue treatment |
| 11 | Inventory ledger foundation | ✅ append-only stock ledger, projections, weighted average, negative-stock guard, adjustments, transfers / vehicle loading, reversal, reconciliation (ledger and GL) | ✅ InventoryLedgerTest, StockDocumentsTest, parallel stock issue test | ✅ INVENTORY_DESIGN, STOCK_VALUATION | Stock count posting, GRN, returns, batch/expiry picking (FEFO), reservations | Weighted average as policy; negative stock per warehouse |
| 12 | Transaction and document numbering | ✅ locked sequences, yearly reset, per-branch option, deadlock-free first-of-year creation | ✅ 8 processes × 25 numbers: unique and gap-free | ✅ ADR-0010 | — | Prefixes, yearly reset, per-branch numbering |
| 13 | Idempotency foundation | ✅ `Idempotency-Key` middleware (replay, conflict, in-progress), unique client references for mobile, unique source keys for journals and stock | ✅ IdempotencyTest (6), mobile duplicate tests, parallel duplicate sync | ✅ API_STANDARDS, OFFLINE_SYNC_DESIGN | — | — |
| 14 | API versioning foundation | ✅ `/api/v1`, uniform envelopes and error codes, rate limits | ✅ envelope and validation tests | ✅ API_STANDARDS | Master-data CRUD endpoints; ULID inputs for web write endpoints | — |
| 15 | OpenAPI documentation | ✅ Scramble, 55 paths exported | ○ no contract tests | ✅ OPENAPI, openapi.json | Richer examples per endpoint | — |
| 16 | Automated testing infrastructure | ✅ isolated tmpfs MySQL, `_test` guard, fixtures, factories, multi-process concurrency harness, Larastan, Pint | ✅ 91 passing | ✅ TESTING_GUIDE | CI pipeline configuration | — |
| 17 | Database setup and deployment documentation | ✅ Docker Compose for local and test | ◐ local only; no staging or production run | ✅ DEPLOYMENT_GUIDE, DEVELOPMENT_GUIDE | Staging deployment, backup automation, monitoring setup | Hosting, backup retention |
| 18 | Future manufacturing database design | ✅ design document + Phase 1 hooks in schema | — | ✅ PHASE2_MANUFACTURING_DESIGN | All manufacturing workflows (Phase 2) | Costing method, yields, overhead absorption |
| 19 | Future HR and payroll database design | ✅ design document + Phase 1 hooks | — | ✅ PHASE3_HR_PAYROLL_DESIGN | All HR/payroll workflows (Phase 3) | All statutory rates (EPF/ETF/APIT), policies |
| 20 | Technical completion report | ✅ this document | — | ✅ | — | — |

## Defects found and fixed during verification

1. **Deadlock creating the first document number of a year** under parallel load (`INSERT IGNORE` + `FOR UPDATE`). Fixed: the missing sequence row is created on a separate autocommit connection, then locked.
2. **Deadlock in the inventory ledger** when concurrent postings ran `INSERT IGNORE` on existing projection rows (shared lock upgrade). Fixed: only missing rows are inserted; existing rows go straight to exclusive locks in sorted order. Residual deadlocks map to a retryable `409 CONCURRENCY_CONFLICT`.
3. **Reconciliation reported "balanced" despite a GL difference.** Fixed: `balanced` now requires the ledger, the projections and the GL to agree; separate flags are reported.
4. **A mobile device could be used by another user's token.** Fixed: a device assigned to a representative accepts only that representative's user.
5. **Stock document APIs exposed raw models with internal ids.** Fixed with API resources.

## Known limitations

- Web write endpoints accept internal integer ids for referenced master data (`branch_id`, `customer_id` …) because master-data APIs do not exist yet. Mobile sync uses ULIDs.
- Expenses post their full amount to expense, so input VAT on expenses is not recovered yet.
- Every sales invoice, including cash sales, goes through Trade Receivables and is settled by a receipt.
- The balance sheet shows unappropriated earnings, because year-end closing is not implemented.
- Mobile sync is processed synchronously in the request (200-item cap).
- Logout and password change assume bearer-token authentication. Stateful SPA cookie authentication is not supported.

## Requires business confirmation (consolidated)

1. Chart of accounts, account mappings and financial year start (default April).
2. Tax: which taxes apply, rates and effective dates, compounding (VAT on an SSCL-inclusive value or not), product tax categories. **No rates are seeded.**
3. Inventory policy: weighted average; whether any warehouse may go negative.
4. Document number prefixes and the yearly reset.
5. Credit policy: who may override credit limits; credit days per customer category.
6. Free-issue and discount accounting.
7. GPS tracking: privacy notice, consent and retention period.
8. Password policy, token lifetime, lockout thresholds.
9. Role definitions per job function.

## Recommended next steps (Phase 1 continuation)

1. Master-data APIs (products, prices, customers, suppliers, warehouses, vehicles, representatives, tax rates) with ULID references, plus mobile download endpoints.
2. Purchasing (PO, GRN, purchase invoice, supplier payment) on the existing tables and posting rules.
3. Sales returns and credit notes; cheque lifecycle, bank deposits and reconciliation.
4. Year-end closing and opening-balance import.
5. A CI pipeline running Pint, Larastan and the test suite on MySQL 8.4.
6. Staging deployment with backups and monitoring.
