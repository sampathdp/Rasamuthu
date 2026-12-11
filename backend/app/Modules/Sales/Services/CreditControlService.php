<?php

namespace App\Modules\Sales\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Collections\Services\CustomerLedgerService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\MasterData\Models\PaymentTerm;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;

/**
 * Customer credit control.
 *
 * assertCreditAvailable() is the check SalesInvoiceService has applied to credit invoices since
 * Phase 1 (moved here unchanged so it can be previewed): credit must be allowed, and the open
 * AR balance plus the invoice must not exceed the credit limit unless the user holds
 * "sales.credit_limit.override" (audited).
 *
 * evaluate() reports the same decision without changing anything, plus warnings for settings
 * whose business rule is not confirmed yet. Warnings never block a sale.
 */
class CreditControlService
{
    public const OVERRIDE_PERMISSION = 'sales.credit_limit.override';

    public const DECISION_ALLOWED = 'allowed';

    public const DECISION_REQUIRES_OVERRIDE = 'requires_override';

    public const DECISION_NOT_ALLOWED = 'not_allowed';

    public function __construct(
        private readonly CustomerLedgerService $customerLedger,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Call inside the posting transaction, with the customer row locked.
     */
    public function assertCreditAvailable(Customer $customer, BigDecimal $invoiceTotal): void
    {
        if (! $customer->is_credit_allowed) {
            throw new BusinessRuleException('CREDIT_NOT_ALLOWED', "Customer {$customer->code} is not allowed credit sales.");
        }

        $outstanding = Decimal::of($this->customerLedger->balance((int) $customer->id));
        $exposure = $outstanding->plus($invoiceTotal);

        if ($exposure->isGreaterThan($customer->credit_limit)) {
            $user = Auth::user();
            if ($user instanceof User && $user->hasPermission(self::OVERRIDE_PERMISSION)) {
                $this->auditLogger->record('credit_limit_overridden', 'sales', $customer, newValues: [
                    'credit_limit' => (string) $customer->credit_limit,
                    'exposure' => (string) Decimal::money($exposure),
                ]);

                return;
            }

            throw new BusinessRuleException('CREDIT_LIMIT_EXCEEDED', "Credit limit of {$customer->code} would be exceeded.", [
                'credit_limit' => (string) $customer->credit_limit,
                'outstanding' => (string) Decimal::money($outstanding),
                'invoice_total' => (string) Decimal::money($invoiceTotal),
            ]);
        }
    }

    /**
     * Read-only credit check for a proposed credit sale of $amount.
     *
     * @return array<string, mixed>
     */
    public function evaluate(Customer $customer, string $amount, ?User $user): array
    {
        $proposed = Decimal::money($amount);
        $outstanding = Decimal::money($this->customerLedger->balance((int) $customer->id));
        $limit = Decimal::money($customer->credit_limit);
        $exposure = $outstanding->plus($proposed);
        $canOverride = $user !== null && $user->hasPermission(self::OVERRIDE_PERMISSION);

        $decision = match (true) {
            ! $customer->is_credit_allowed => self::DECISION_NOT_ALLOWED,
            $exposure->isGreaterThan($limit) => self::DECISION_REQUIRES_OVERRIDE,
            default => self::DECISION_ALLOWED,
        };

        /** @var PaymentTerm|null $term */
        $term = $customer->payment_term_id !== null ? PaymentTerm::query()->find($customer->payment_term_id) : null;
        $warnings = [];
        if ($term !== null && (int) $term->due_days !== (int) $customer->credit_days) {
            $warnings[] = ['code' => 'CREDIT_DAYS_DIFFER_FROM_PAYMENT_TERM', 'message' => "Credit days ({$customer->credit_days}) differ from the payment term {$term->getAttribute('code')} ({$term->due_days} days). Invoices use credit days; the rule is awaiting business confirmation."];
        }
        if ($customer->is_credit_allowed && $limit->isZero()) {
            $warnings[] = ['code' => 'CREDIT_LIMIT_ZERO', 'message' => 'Credit is allowed but the credit limit is zero, so every credit sale needs an override.'];
        }
        if ($customer->is_credit_allowed && $term !== null && ! $term->is_credit) {
            $warnings[] = ['code' => 'PAYMENT_TERM_NOT_CREDIT', 'message' => "Credit is allowed but the payment term {$term->getAttribute('code')} is not a credit term."];
        }

        return [
            'is_credit_allowed' => $customer->is_credit_allowed,
            'credit_limit' => (string) $limit,
            'credit_days' => (int) $customer->credit_days,
            'payment_term' => $term !== null ? ['id' => $term->ulid, 'code' => $term->getAttribute('code'), 'name' => $term->getAttribute('name'), 'due_days' => $term->due_days, 'is_credit' => $term->is_credit] : null,
            'outstanding_balance' => (string) $outstanding,
            'proposed_amount' => (string) $proposed,
            'exposure' => (string) Decimal::money($exposure),
            'available_credit' => (string) Decimal::money(BigDecimal::max(BigDecimal::zero(), $limit->minus($outstanding))),
            'decision' => $decision,
            'can_override' => $decision === self::DECISION_REQUIRES_OVERRIDE ? $canOverride : false,
            'warnings' => $warnings,
        ];
    }
}
