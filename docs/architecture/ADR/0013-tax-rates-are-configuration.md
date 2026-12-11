# ADR-0013: Tax rates are client-maintained configuration

Status: Accepted

**Decision.** The system ships with tax **types** (VAT, SSCL) and **categories** (standard, zero-rated, exempt) but **no rates**. Rates are effective-dated rows entered and approved by the client's accountant. Every invoice line stores the rate and `tax_rate_id` it used, so later rate changes never alter history. The system does not claim statutory compliance and does not file returns.

**Amendment (Phase 2.2).** Rates are now maker-checker: a rate entered through the API is pending until a user with `tax.rates.approve` approves it, and while `ERP_TAX_REQUIRE_INDEPENDENT_APPROVAL` is on that user must not be the one who entered it. Only approved rates are used. Rates cannot overlap or be backdated over existing documents. An approved rate's value and start date cannot change. A category may be marked `requires_tax_rate`, so that documents are refused when no rate is configured, rather than being taxed at zero. See [TAX_DESIGN.md](../../tax/TAX_DESIGN.md#controls-on-tax-configuration).
