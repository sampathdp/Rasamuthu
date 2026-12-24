<?php

namespace App\Modules\Products\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Support\CostVisibility;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductUnit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'code' => $this->code,
            'barcode' => $this->barcode,
            'name' => $this->name,
            'short_name' => $this->short_name,
            'description' => $this->description,
            'product_type' => $this->product_type->value,
            'branch' => $this->whenLoaded('branch', fn () => PublicReference::of($this->branch)),
            'category' => $this->whenLoaded('category', fn () => PublicReference::of($this->category)),
            'base_unit' => $this->whenLoaded('baseUnit', fn () => PublicReference::of($this->baseUnit)),
            'sales_unit' => $this->whenLoaded('salesUnit', fn () => PublicReference::of($this->salesUnit)),
            'purchase_unit' => $this->whenLoaded('purchaseUnit', fn () => PublicReference::of($this->purchaseUnit)),
            'tax_category' => $this->whenLoaded('taxCategory', fn () => PublicReference::of($this->taxCategory)),
            'is_stock_tracked' => $this->is_stock_tracked,
            'is_batch_tracked' => $this->is_batch_tracked,
            'is_sellable' => $this->is_sellable,
            'is_purchasable' => $this->is_purchasable,
            'is_manufactured' => $this->is_manufactured,
            'valuation_method' => $this->valuation_method,
            'net_weight_grams' => $this->net_weight_grams !== null ? (string) $this->net_weight_grams : null,
            'shelf_life_days' => $this->shelf_life_days,
            'reorder_level' => (string) $this->reorder_level,
            'reorder_quantity' => (string) $this->reorder_quantity,
            'negative_stock_limit' => (string) ($this->negative_stock_limit ?? '100.0000'),
            'standard_cost' => $this->when(CostVisibility::allows($request), fn (): string => (string) $this->standard_cost),
            'status' => $this->status,
            'units' => $this->whenLoaded('units', fn () => $this->units->map(fn (ProductUnit $unit): array => [
                'unit' => PublicReference::of($unit->unit),
                'factor_to_base' => (string) $unit->factor_to_base,
                'barcode' => $unit->barcode,
                'is_sales_unit' => $unit->is_sales_unit,
                'is_purchase_unit' => $unit->is_purchase_unit,
            ])->values()),
            'free_issue' => $this->whenLoaded('freeIssueScheme', fn (): ?array => $this->freeIssueScheme === null ? null : [
                'buy_quantity' => (string) $this->freeIssueScheme->buy_base_quantity,
                'free_quantity' => (string) $this->freeIssueScheme->free_base_quantity,
                'code' => $this->freeIssueScheme->code,
                'free_product' => PublicReference::of($this->freeIssueScheme->freeProduct),
                // The free quantity is in this unit (the free product's base unit).
                'free_unit' => PublicReference::of($this->freeIssueScheme->freeProduct?->baseUnit),
                'free_product_available' => $this->freeIssueScheme->freeProduct?->is_sellable === true
                    && $this->freeIssueScheme->freeProduct->status === 'active',
                'valid_from' => $this->freeIssueScheme->valid_from->toDateString(),
                'valid_to' => $this->freeIssueScheme->valid_to?->toDateString(),
            ]),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
