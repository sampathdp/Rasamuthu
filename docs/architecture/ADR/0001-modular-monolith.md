# ADR-0001: Modular monolith

Status: Accepted

**Context.** A small team builds and runs the system for one company. Accounting, inventory, sales and tax postings must commit atomically together.

**Decision.** One Laravel application with modules under `app/Modules/*`, sharing one MySQL database. Cross-module work happens through service calls inside one database transaction.

**Consequences.** A sales invoice posting (stock, journal, AR sub-ledger, tax register) is a single ACID transaction with no distributed transactions or eventual consistency. Module boundaries are a discipline enforced by review and by the single-writer services. They are not enforced by the network. A module can be extracted later if it ever needs independent scaling.
