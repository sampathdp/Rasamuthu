# ADR-0005: Database triggers protect posted and append-only data

Status: Accepted

**Decision.** Triggers created by `DatabaseGuards::createTrigger`:

- `journal_entries`: an update to `posted` requires SUM(debit) = SUM(credit) > 0 over its lines; posted rows may only move to `reversed` and record reversal metadata (number, date, amounts, source, narration and posting stamps are frozen); a draft cannot jump to `reversed`; only drafts can be deleted.
- `journal_entry_lines`: insert/update/delete only while the parent entry is a draft.
- `stock_movements`, `audit_logs`, `customer_ledger_entries`, `supplier_ledger_entries`, `tax_transactions`: no UPDATE, no DELETE.

Violations raise SQLSTATE `45000`, which the API maps to `409 INTEGRITY_GUARD`.

**Why.** "Posted journals cannot be silently edited or deleted" must hold even for a bug, a console session or a direct SQL client. Application checks alone cannot guarantee that.

**Consequences.** MySQL needs `log_bin_trust_function_creators=1` (or SUPER) to create triggers when binary logging is on (`SET PERSIST log_bin_trust_function_creators = 1` on a local server with binary logging, required in production). Corrections are made by reversal entries, never by editing. `TRUNCATE` bypasses triggers, so production database users must not be granted `DROP`.
