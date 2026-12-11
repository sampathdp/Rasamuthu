# ADR-0003: Single company, multiple branches

Status: Accepted

**Decision.** The database holds one legal entity (`companies`, resolved by `Company::current()`) with many `branches`. Branch is a dimension on documents and journal headers, not a separate ledger.

**Consequences.** Trial balance, P&L and balance sheet can be filtered by branch, but there are no inter-company eliminations. Multi-company would require `company_id` on accounts and documents, which is out of scope.
