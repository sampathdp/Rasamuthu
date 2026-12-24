<?php

namespace App\Modules\Sales\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Support\Decimal;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Models\FreeIssueScheme;
use Illuminate\Support\Str;

/**
 * Single writer for free-issue schemes. A scheme is never changed or deleted: phones may have
 * printed it offline. A change ends it and starts a new one.
 */
class FreeIssueSchemeService
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * Sets the active scheme of a product, or ends it when $data is null.
     *
     * Must run inside the caller's transaction, with the product row locked.
     *
     * @param  array{buy_quantity: string, free_quantity: string, free_product_id?: int|null, valid_from?: string|null, valid_to?: string|null}|null  $data
     */
    public function set(Product $product, ?array $data): void
    {
        $current = FreeIssueScheme::query()->where('product_id', $product->id)->where('is_active', true)->first();

        if ($data === null) {
            if ($current !== null) {
                $before = $this->snapshot($current);
                $this->retire($current);
                $this->auditLogger->record('free_issue_scheme_removed', 'master_data', $product, ['free_issue' => $before]);
            }

            return;
        }

        $freeProduct = $this->freeProduct($product, $data['free_product_id'] ?? null);
        $terms = [
            'free_product_id' => (int) $freeProduct->id,
            'buy_base_quantity' => (string) Decimal::quantity($data['buy_quantity']),
            'free_base_quantity' => (string) Decimal::quantity($data['free_quantity']),
            'valid_from' => $data['valid_from'] ?? $current?->valid_from->toDateString() ?? now()->toDateString(),
            'valid_to' => array_key_exists('valid_to', $data) ? $data['valid_to'] : $current?->valid_to?->toDateString(),
        ];
        if ($terms['valid_to'] !== null && $terms['valid_to'] < $terms['valid_from']) {
            throw new BusinessRuleException('FREE_ISSUE_DATES_INVALID', 'The free issue cannot end before it starts.', ['fields' => ['free_issue.valid_to']]);
        }

        $before = $current !== null ? $this->snapshot($current) : null;
        if ($before === $terms) {
            return;
        }

        $attributes = $terms + ['name' => mb_substr("Free issue - {$product->name}", 0, 150)];
        if ($current !== null) {
            $this->retire($current);
        }
        FreeIssueScheme::query()->create($attributes + [
            // Random, not numbered: phones send it back to say which rule they printed.
            'code' => 'FI-'.Str::ulid(),
            'product_id' => $product->id,
            'is_active' => true,
        ]);

        $this->auditLogger->record('free_issue_scheme_saved', 'master_data', $product, $before !== null ? ['free_issue' => $before] : [], ['free_issue' => $terms]);
    }

    private function freeProduct(Product $product, ?int $freeProductId): Product
    {
        if ($freeProductId === null || $freeProductId === (int) $product->id) {
            return $product;
        }

        $free = Product::query()->findOrFail($freeProductId);
        if (! $free->is_sellable || $free->status !== 'active' || ($free->branch_id !== null && $free->branch_id !== $product->branch_id)) {
            throw new BusinessRuleException('FREE_PRODUCT_INVALID', "Product {$free->code} cannot be given free with {$product->code}: it must be an active, sellable product of the same branch.", ['fields' => ['free_issue.free_product_id']]);
        }

        return $free;
    }

    /**
     * Ended today, so a receipt printed offline before now is still honoured.
     */
    private function retire(FreeIssueScheme $scheme): void
    {
        $end = max(now()->toDateString(), $scheme->valid_from->toDateString());
        $current = $scheme->valid_to?->toDateString();
        $scheme->update(['is_active' => false, 'valid_to' => $current !== null && $current < $end ? $current : $end]);
    }

    /**
     * @return array{free_product_id: int, buy_base_quantity: string, free_base_quantity: string, valid_from: string, valid_to: string|null}
     */
    private function snapshot(FreeIssueScheme $scheme): array
    {
        return [
            'free_product_id' => (int) $scheme->free_product_id,
            'buy_base_quantity' => (string) $scheme->buy_base_quantity,
            'free_base_quantity' => (string) $scheme->free_base_quantity,
            'valid_from' => $scheme->valid_from->toDateString(),
            'valid_to' => $scheme->valid_to?->toDateString(),
        ];
    }
}
