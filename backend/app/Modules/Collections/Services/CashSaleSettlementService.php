<?php

namespace App\Modules\Collections\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Core\Support\Decimal;
use App\Modules\MasterData\Models\PaymentMethod;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Enums\SaleType;
use App\Modules\Sales\Models\SalesInvoice;

/**
 * Decision BD-09: a cash sale is paid when it is made. Posting a cash invoice records a cash
 * receipt for what it owes (its total less goods returned with it), into the representative's cash float (or the branch cash account),
 * and settles the invoice with it. Reversing the invoice reverses that receipt first.
 *
 * Call both methods inside the invoice's posting or reversal transaction.
 */
class CashSaleSettlementService
{
    public function __construct(
        private readonly CustomerReceiptService $receipts,
        private readonly CollectionAccountPolicy $accounts,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Records and allocates the receipt of a posted cash invoice. Returns null when there is
     * nothing to collect (a credit sale, or a zero total such as an all-free-issue invoice), or
     * when no cash account or CASH method is configured (the invoice then stays unpaid).
     */
    public function settle(SalesInvoice $invoice): ?CustomerReceipt
    {
        if ($invoice->sale_type !== SaleType::Cash || ! Decimal::of($invoice->balance_due)->isPositive()) {
            return null;
        }

        $existing = CustomerReceipt::query()->where('cash_sale_invoice_id', $invoice->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $cash = PaymentMethod::query()->where('code', 'CASH')->where('is_active', true)->first();
        $account = $this->accounts->cashSaleAccount($invoice);
        if ($cash === null || $account === null) {
            // Never block a sale over configuration: it stays unpaid, and the audit log says why.
            $this->auditLogger->record('cash_sale_not_settled', 'collections', $invoice, description: $cash === null
                ? "Cash sale {$invoice->invoice_number} left unpaid: the CASH payment method is missing or inactive."
                : "Cash sale {$invoice->invoice_number} left unpaid: no active cash account. Set one up and record the receipt.");

            return null;
        }

        $receipt = $this->receipts->post($this->receipts->create([
            'branch_id' => (int) $invoice->branch_id,
            'customer_id' => (int) $invoice->customer_id,
            'receipt_date' => $invoice->invoice_date->toDateString(),
            'sales_representative_id' => $invoice->sales_representative_id !== null ? (int) $invoice->sales_representative_id : null,
            'cash_sale_invoice_id' => (int) $invoice->id,
            'origin' => $invoice->origin,
            'notes' => "Cash sale {$invoice->invoice_number}",
            'payments' => [[
                'payment_method_id' => (int) $cash->id,
                'cash_bank_account_id' => (int) $account->id,
                'amount' => (string) $invoice->balance_due,
            ]],
        ]));

        return $this->receipts->allocate($receipt, [(int) $invoice->id => (string) $invoice->balance_due]);
    }

    /**
     * Reverses the receipt that paid a cash invoice, so the invoice can itself be reversed.
     */
    public function reverseFor(SalesInvoice $invoice, string $reason): void
    {
        $receipt = CustomerReceipt::query()
            ->where('cash_sale_invoice_id', $invoice->id)
            ->where('status', DocumentStatus::Posted)
            ->first();

        if ($receipt !== null) {
            $this->receipts->reverse($receipt, "Cash sale {$invoice->invoice_number} reversed: {$reason}");
        }
    }
}
