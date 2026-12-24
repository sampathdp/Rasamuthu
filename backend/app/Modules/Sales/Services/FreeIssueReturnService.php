<?php

namespace App\Modules\Sales\Services;

use App\Modules\Core\Support\Decimal;
use App\Modules\Customers\Models\Customer;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\PriceResolver;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Models\FreeIssueScheme;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoiceItem;
use App\Modules\Tax\Services\TaxCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Returning goods can take away the right to free goods: buy 10 get 1, return 5, and the free
 * one is no longer earned. Unless it comes back too, its value is taken off the credit. It is
 * given back if the free goods are returned later.
 *
 * The value is what the customer paid per unit of the same product; a different free product
 * is valued at its list price on the invoice date.
 */
class FreeIssueReturnService
{
    public function __construct(
        private readonly PriceResolver $prices,
        private readonly TaxCalculator $taxes,
    ) {}

    /**
     * Takes the deduction off (or adds it back onto) the amounts of the lines being returned.
     *
     * Each line holds the invoice item, baseQuantity, the net, tax and per-rate "taxes" being
     * credited, and a zero "deduction"; other keys are passed through.
     *
     * @template T of array<string, mixed>
     *
     * @param  list<T>  $lines
     * @return list<T>
     */
    public function apply(SalesInvoice $invoice, array $lines): array
    {
        foreach ($invoice->items->whereNotNull('free_issue_scheme_id')->groupBy('free_issue_scheme_id') as $schemeId => $free) {
            $scheme = FreeIssueScheme::query()->findOrFail($schemeId);
            $paid = $invoice->items->where('is_free_issue', false)->where('product_id', $scheme->product_id);
            $paidIds = $paid->pluck('id')->all();
            $ids = [...$paidIds, ...$free->pluck('id')->all()];
            $touched = array_keys(array_filter($lines, fn (array $line): bool => in_array($line['item']->id, $ids, true)));
            if ($paid->isEmpty() || $touched === []) {
                continue;
            }

            $returning = [];
            foreach ($touched as $key) {
                $returning[$lines[$key]['item']->id] = $lines[$key]['baseQuantity'];
            }
            $returned = fn (SalesInvoiceItem $item): BigDecimal => Decimal::of($item->returned_base_quantity)->plus($returning[$item->id] ?? 0);

            $paidKept = $this->sum($paid, fn (SalesInvoiceItem $item): BigDecimal => Decimal::of($item->base_quantity)->minus($returned($item)));
            $earned = $paidKept->dividedBy($scheme->buy_base_quantity, 0, RoundingMode::Down)->multipliedBy($scheme->free_base_quantity);
            $unearned = $this->sum($free, fn (SalesInvoiceItem $item): BigDecimal => Decimal::of($item->base_quantity)->minus($returned($item)))->minus($earned);

            $target = $unearned->isPositive() ? $this->value($invoice, $scheme, $paid, $free->first(), $unearned) : Decimal::money(0);
            $change = $target->minus($this->deductedBefore($invoice, $ids));

            $lines = $change->isPositive()
                ? $this->deduct($lines, array_values(array_filter($touched, fn (int $key): bool => in_array($lines[$key]['item']->id, $paidIds, true))), $change)
                : $this->giveBack($lines, $touched[0], $change->negated(), $paid);
        }

        return $lines;
    }

    /**
     * @param  Collection<int, SalesInvoiceItem>  $paid
     */
    private function value(SalesInvoice $invoice, FreeIssueScheme $scheme, Collection $paid, SalesInvoiceItem $free, BigDecimal $quantity): BigDecimal
    {
        if ((int) $scheme->free_product_id === (int) $scheme->product_id) {
            $gross = $this->sum($paid, fn (SalesInvoiceItem $item): BigDecimal => Decimal::of($item->line_total));
            $base = $this->sum($paid, fn (SalesInvoiceItem $item): BigDecimal => Decimal::of($item->base_quantity));

            return Decimal::money($gross->multipliedBy($quantity)->dividedBy($base, 6, RoundingMode::HalfUp));
        }

        $product = Product::query()->findOrFail($free->product_id);
        $date = $invoice->invoice_date->toDateString();
        $price = $this->prices->resolve((int) $product->id, (int) $product->base_unit_id, $invoice->price_list_id !== null ? (int) $invoice->price_list_id : null, $date, Customer::query()->findOrFail($invoice->customer_id));
        if ($price === null) {
            return Decimal::money(0);
        }

        return Decimal::money($this->taxes->calculate(
            (string) Decimal::money($quantity->multipliedBy($price['price'])),
            $product->tax_category_id !== null ? (int) $product->tax_category_id : null,
            $date,
            $price['includes_tax'],
        )->grossAmount);
    }

    /**
     * What earlier returns of this invoice already took off for the same free goods.
     *
     * @param  list<int>  $invoiceItemIds
     */
    private function deductedBefore(SalesInvoice $invoice, array $invoiceItemIds): BigDecimal
    {
        return Decimal::money(DB::table('sales_return_items as i')
            ->join('sales_returns as r', 'r.id', '=', 'i.sales_return_id')
            ->where('r.sales_invoice_id', $invoice->id)->where('r.status', DocumentStatus::Posted->value)
            ->whereIn('i.sales_invoice_item_id', $invoiceItemIds)
            ->sum('i.free_issue_deduction'));
    }

    /**
     * Spreads the deduction over the paid lines returned now, never below a zero credit. What
     * does not fit is taken by a later return.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  list<int>  $keys
     * @return list<array<string, mixed>>
     */
    private function deduct(array $lines, array $keys, BigDecimal $amount): array
    {
        foreach ($keys as $key) {
            $gross = $lines[$key]['net']->plus($lines[$key]['tax']);
            $take = $amount->isGreaterThan($gross) ? $gross : $amount;
            if (! $take->isPositive()) {
                continue;
            }
            $taxTaken = BigDecimal::zero();
            foreach ($lines[$key]['taxes'] as $rateId => $tax) {
                $part = $this->share($tax['tax'], $take, $gross);
                $lines[$key]['taxes'][$rateId]['tax'] = $tax['tax']->minus($part);
                $lines[$key]['taxes'][$rateId]['taxable'] = $tax['taxable']->minus($this->share($tax['taxable'], $take, $gross));
                $taxTaken = $taxTaken->plus($part);
            }
            $lines[$key]['tax'] = $lines[$key]['tax']->minus($taxTaken);
            $lines[$key]['net'] = $lines[$key]['net']->minus($take->minus($taxTaken));
            $lines[$key]['deduction'] = $take;
            $amount = $amount->minus($take);
        }

        return $lines;
    }

    /**
     * Returns an earlier deduction, with the tax make-up of what was paid.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  Collection<int, SalesInvoiceItem>  $paid
     * @return list<array<string, mixed>>
     */
    private function giveBack(array $lines, int $key, BigDecimal $amount, Collection $paid): array
    {
        if (! $amount->isPositive()) {
            return $lines;
        }

        $gross = $this->sum($paid, fn (SalesInvoiceItem $item): BigDecimal => Decimal::of($item->line_total));
        $added = BigDecimal::zero();
        foreach ($paid->flatMap(fn (SalesInvoiceItem $item) => $item->taxes)->groupBy('tax_rate_id') as $rateId => $rows) {
            $tax = $this->share($this->sum($rows, fn ($row): BigDecimal => Decimal::of($row->tax_amount)), $amount, $gross);
            $taxable = $this->share($this->sum($rows, fn ($row): BigDecimal => Decimal::of($row->taxable_amount)), $amount, $gross);
            $current = $lines[$key]['taxes'][$rateId] ?? ['type' => (int) $rows->first()->tax_type_id, 'rate' => (string) $rows->first()->rate, 'tax' => BigDecimal::zero(), 'taxable' => BigDecimal::zero()];
            $lines[$key]['taxes'][$rateId] = ['tax' => $current['tax']->plus($tax), 'taxable' => $current['taxable']->plus($taxable)] + $current;
            $added = $added->plus($tax);
        }
        $lines[$key]['tax'] = $lines[$key]['tax']->plus($added);
        $lines[$key]['net'] = $lines[$key]['net']->plus($amount->minus($added));
        $lines[$key]['deduction'] = $amount->negated();

        return $lines;
    }

    private function share(BigDecimal $of, BigDecimal $part, BigDecimal $whole): BigDecimal
    {
        return $whole->isZero() ? Decimal::money(0) : Decimal::money($of->multipliedBy($part)->dividedBy($whole, 6, RoundingMode::HalfUp));
    }

    private function sum(Collection $items, \Closure $value): BigDecimal
    {
        return $items->reduce(fn (BigDecimal $total, mixed $item): BigDecimal => $total->plus($value($item)), BigDecimal::zero());
    }
}
