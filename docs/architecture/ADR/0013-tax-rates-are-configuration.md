# ADR-0013: Tax rates are client-maintained configuration

Status: Accepted

**Decision.** The system ships with tax **types** (VAT, SSCL) and **categories** (standard, zero-rated, exempt) but **no rates**. Rates are effective-dated rows entered and approved by the client's accountant. Every invoice line stores the rate and `tax_rate_id` it used, so later rate changes never alter history. The system does not claim statutory compliance and does not file returns.
