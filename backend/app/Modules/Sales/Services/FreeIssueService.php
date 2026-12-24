<?php

namespace App\Modules\Sales\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Services\UnitConversionService;
use App\Modules\Sales\Models\FreeIssueScheme;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Works out the goods an invoice earns free from the products' free-issue schemes:
 * floor(paid base quantity / buy quantity) x free quantity, over all paid lines of a product.
 *
 * A free line carrying a scheme id belongs to the scheme and needs no permission; this class
 * is what guarantees it is earned. A free line without one is a manual free issue.
 */
class FreeIssueService
{
    /** How long a replaced or removed rule is still honoured for a phone that has not refreshed. */
    private const RETIRED_GRACE_DAYS = 7;

    public function __construct(private readonly UnitConversionService $units) {}

    /**
     * The invoice items with scheme free lines made right.
     *
     * With $apply the server owns them: any sent are replaced by the ones due now, added at the
     * end. Without it (a sale already printed elsewhere) none are added, and those sent are
     * refused unless the paid lines earn them.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function resolve(array $items, string $date, bool $apply): array
    {
        $manual = [];
        $claimed = [];
        foreach ($items as $item) {
            if (! (bool) ($item['is_free_issue'] ?? false)) {
                $item['free_issue_scheme_id'] = null;
                $manual[] = $item;
            } elseif (empty($item['free_issue_scheme_id'])) {
                $manual[] = $item;
            } else {
                $claimed[] = $item;
            }
        }

        if (! $apply) {
            $this->assertEarned($manual, $claimed, $date);

            return $items;
        }

        return [...$manual, ...array_map(fn (array $due): array => [
            'product_id' => (int) $due['free_product']->id,
            'unit_id' => (int) $due['free_product']->base_unit_id,
            'quantity' => (string) $due['quantity'],
            'is_free_issue' => true,
            'free_issue_scheme_id' => (int) $due['scheme']->id,
        ], $this->due($manual, $date))];
    }

    /**
     * What the paid lines earn under the active schemes. A scheme whose free product can no
     * longer be sold gives nothing, so it never blocks the sale of the paid product.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array{scheme: FreeIssueScheme, free_product: Product, quantity: BigDecimal}>
     */
    public function due(array $items, string $date): array
    {
        $bought = $this->paidBaseQuantities($items);
        if ($bought === []) {
            return [];
        }

        $schemes = $this->validOn(FreeIssueScheme::query()->with('freeProduct'), $date)
            ->where('is_active', true)->whereIn('product_id', array_keys($bought))->orderBy('product_id')->get();

        $due = [];
        foreach ($schemes as $scheme) {
            $quantity = $this->earned($scheme, $bought[$scheme->product_id]);
            $free = $scheme->freeProduct;
            if ($quantity->isZero() || $free === null || ! $free->is_sellable || $free->status !== 'active') {
                continue;
            }
            $due[] = ['scheme' => $scheme, 'free_product' => $free, 'quantity' => $quantity];
        }

        return $due;
    }

    /**
     * @param  list<array<string, mixed>>  $paid
     * @param  list<array<string, mixed>>  $claimed  free lines carrying a scheme id
     */
    private function assertEarned(array $paid, array $claimed, string $date): void
    {
        if ($claimed === []) {
            return;
        }

        $bought = $this->paidBaseQuantities($paid);
        $schemes = FreeIssueScheme::query()->whereIn('id', array_column($claimed, 'free_issue_scheme_id'))->get()
            ->filter(fn (FreeIssueScheme $scheme): bool => $this->honouredOn($scheme, $date))->keyBy('id');

        $given = [];
        foreach ($claimed as $item) {
            $scheme = $schemes->get((int) $item['free_issue_scheme_id']);
            if ($scheme === null || (int) $scheme->free_product_id !== (int) $item['product_id']) {
                throw $this->notEarned();
            }
            $given[$scheme->id] = ($given[$scheme->id] ?? BigDecimal::zero())->plus($this->baseQuantity($item));
            if ($given[$scheme->id]->isGreaterThan($this->earned($scheme, $bought[$scheme->product_id] ?? BigDecimal::zero()))) {
                throw $this->notEarned();
            }
        }
    }

    private function honouredOn(FreeIssueScheme $scheme, string $date): bool
    {
        $end = $scheme->valid_to;
        if ($end !== null && ! $scheme->is_active) {
            $end = $end->copy()->addDays(self::RETIRED_GRACE_DAYS);
        }

        return $scheme->valid_from->toDateString() <= $date && ($end === null || $end->toDateString() >= $date);
    }

    private function notEarned(): BusinessRuleException
    {
        return new BusinessRuleException('FREE_ISSUE_NOT_EARNED', 'A free line does not match the free-issue rule of the goods on this invoice.');
    }

    private function earned(FreeIssueScheme $scheme, BigDecimal $bought): BigDecimal
    {
        $times = $bought->dividedBy($scheme->buy_base_quantity, 0, RoundingMode::Down);

        return Decimal::quantity($times->multipliedBy($scheme->free_base_quantity));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<int, BigDecimal> product id => base quantity on chargeable lines
     */
    private function paidBaseQuantities(array $items): array
    {
        $totals = [];
        foreach ($items as $item) {
            if ((bool) ($item['is_free_issue'] ?? false)) {
                continue;
            }
            $id = (int) $item['product_id'];
            $totals[$id] = ($totals[$id] ?? BigDecimal::zero())->plus($this->baseQuantity($item));
        }

        return $totals;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function baseQuantity(array $item): BigDecimal
    {
        $product = Product::query()->findOrFail($item['product_id']);

        return Decimal::quantity(Decimal::quantity($item['quantity'])->multipliedBy($this->units->factorToBase($product, (int) $item['unit_id'])));
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Builder<FreeIssueScheme>
     *
     * @param  T  $query
     * @return T
     */
    private function validOn($query, string $date)
    {
        return $query->whereDate('valid_from', '<=', $date)
            ->where(fn ($inner) => $inner->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date));
    }
}
