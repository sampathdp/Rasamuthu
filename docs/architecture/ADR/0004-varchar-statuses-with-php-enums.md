# ADR-0004: Status columns are VARCHAR mapped to PHP backed enums

Status: Accepted

**Decision.** Statuses and types are stored as `varchar` and cast to PHP backed enums (for example `JournalStatus`, `DocumentStatus`, `MovementType`). MySQL `ENUM` is not used.

**Why.** Adding a state is a code change, not an `ALTER TABLE` on a large table. Values stay readable in SQL, and enums give exhaustive `match` checks in PHP.
