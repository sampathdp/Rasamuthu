<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Products\Models\PriceList;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for price lists.
 *
 * - Prices are in the base currency only (multi-currency is not implemented).
 * - The currency and the tax convention (prices_include_tax) are locked once the list holds
 *   prices: changing them would change the meaning of every existing price.
 * - Exactly one active list can be the default. The default list cannot be deactivated, and a
 *   list still assigned to active customers or customer categories cannot be deactivated
 *   (their invoices would stop finding prices).
 */
class PriceListService
{
    private const PRICE_LOCKED_FIELDS = ['currency_code', 'prices_include_tax'];

    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): PriceList
    {
        return DB::transaction(function () use ($data): PriceList {
            $data['currency_code'] ??= config('erp.base_currency');
            $this->assertBaseCurrency((string) $data['currency_code']);

            $priceList = PriceList::query()->create($data + ['is_default' => false, 'is_active' => true])->refresh();
            $this->auditLogger->record('price_list_created', 'pricing', $priceList, newValues: $priceList->only(['code', 'name', 'currency_code', 'prices_include_tax', 'is_active']));

            return $priceList;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(PriceList $priceList, array $data): PriceList
    {
        return DB::transaction(function () use ($priceList, $data): PriceList {
            /** @var PriceList $priceList */
            $priceList = PriceList::query()->lockForUpdate()->findOrFail($priceList->id);
            $priceList->fill($data);

            if ($priceList->isDirty('currency_code')) {
                $this->assertBaseCurrency((string) $priceList->currency_code);
            }
            $locked = array_values(array_filter(self::PRICE_LOCKED_FIELDS, fn (string $field): bool => $priceList->isDirty($field)));
            if ($locked !== [] && $priceList->prices()->exists()) {
                throw new BusinessRuleException('PRICE_LIST_HAS_PRICES', "Price list {$priceList->code} already holds prices; its currency and tax convention can no longer change.", ['fields' => $locked], 409);
            }

            if ($priceList->isDirty()) {
                $this->auditLogger->recordModelChanges('price_list_updated', 'pricing', $priceList);
                $priceList->save();
            }

            return $priceList;
        });
    }

    public function makeDefault(PriceList $priceList): PriceList
    {
        return DB::transaction(function () use ($priceList): PriceList {
            $lists = PriceList::query()->where(fn ($query) => $query->where('is_default', true)->orWhereKey($priceList->id))
                ->orderBy('id')->lockForUpdate()->get();
            /** @var PriceList $priceList */
            $priceList = $lists->firstWhere('id', $priceList->id);
            if (! $priceList->is_active) {
                throw new BusinessRuleException('PRICE_LIST_INACTIVE', "Price list {$priceList->code} is inactive and cannot be the default.");
            }
            if ($priceList->is_default) {
                return $priceList;
            }

            $previous = $lists->where('is_default', true)->pluck('code')->all();
            PriceList::query()->whereKey($lists->pluck('id'))->whereKeyNot($priceList->id)->update(['is_default' => false]);
            $priceList->is_default = true;
            $priceList->save();
            $this->auditLogger->record('price_list_default_changed', 'pricing', $priceList, ['default' => $previous], ['default' => [$priceList->code]]);

            return $priceList;
        });
    }

    public function setActive(PriceList $priceList, bool $active): PriceList
    {
        return DB::transaction(function () use ($priceList, $active): PriceList {
            /** @var PriceList $priceList */
            $priceList = PriceList::query()->lockForUpdate()->findOrFail($priceList->id);
            if ($priceList->is_active === $active) {
                return $priceList;
            }

            if (! $active) {
                if ($priceList->is_default) {
                    throw new BusinessRuleException('PRICE_LIST_IS_DEFAULT', "Price list {$priceList->code} is the default list. Make another list the default first.", status: 409);
                }
                $assigned = [
                    'customers' => DB::table('customers')->where('price_list_id', $priceList->id)->whereNull('deleted_at')->where('status', 'active')->count(),
                    'customer_categories' => DB::table('customer_categories')->where('default_price_list_id', $priceList->id)->where('is_active', true)->count(),
                ];
                if (array_sum($assigned) > 0) {
                    throw new BusinessRuleException('PRICE_LIST_IN_USE', "Price list {$priceList->code} is still assigned to active customers or customer categories.", $assigned, 409);
                }
            }

            $priceList->is_active = $active;
            $this->auditLogger->recordModelChanges($active ? 'price_list_activated' : 'price_list_deactivated', 'pricing', $priceList);
            $priceList->save();

            return $priceList;
        });
    }

    private function assertBaseCurrency(string $currencyCode): void
    {
        if ($currencyCode !== config('erp.base_currency')) {
            throw new BusinessRuleException('CURRENCY_NOT_SUPPORTED', 'Price lists must use the base currency '.config('erp.base_currency').'; multi-currency pricing is not implemented.');
        }
    }
}
