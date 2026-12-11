# ADR-0012: P&L accumulates until year-end closing is implemented

Status: Accepted (interim)

**Decision.** Year-end closing (transferring P&L to retained earnings) is not implemented. The balance sheet therefore shows **unappropriated earnings**: all income minus all expenses up to the report date. This keeps the balance sheet balanced. The P&L report always covers the requested date range.

**Planned.** A closing service that posts a `period_closing` journal (source `financial_year`, event `closing`) to the `retained_earnings` mapping and locks the year.
