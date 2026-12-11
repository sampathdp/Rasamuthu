# ADR-0010: Document numbering: per type, yearly reset, gap-free within committed documents

Status: Accepted. The prefixes and the reset rule **require business confirmation**.

**Decision.** Numbers have the format `{PREFIX}-[{BRANCH}-]{YYYY}-{NNNNNN}` (for example `INV-2026-000123`), configured in `config/erp.php`. The sequence row is locked `FOR UPDATE` inside the caller's transaction, so a rolled-back document releases its number. The first row of a new year is created on a separate autocommit connection, which avoids a deadlock found by the parallel-process tests. The calendar year of the document date is used, not the financial year.

**Consequences.** Numbering serialises per document type. This was tested with 8 parallel processes allocating 200 numbers: all unique and contiguous.
