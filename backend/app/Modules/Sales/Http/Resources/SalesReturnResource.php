<?php

namespace App\Modules\Sales\Http\Resources;

use App\Modules\Sales\Models\SalesReturn;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SalesReturn
 */
class SalesReturnResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'return_number' => $this->return_number,
            'status' => $this->status->value,
            'origin' => $this->origin,
            'client_reference' => $this->client_reference,
            'return_date' => $this->return_date->toDateString(),
            'reason' => $this->reason,
            'net_total' => (string) $this->net_total,
            'tax_total' => (string) $this->tax_total,
            'grand_total' => (string) $this->grand_total,
            'invoice' => $this->whenLoaded('salesInvoice', fn () => $this->salesInvoice
                ? ['id' => $this->salesInvoice->ulid, 'invoice_number' => $this->salesInvoice->invoice_number]
                : null),
            'customer' => $this->whenLoaded('customer', fn () => ['id' => $this->customer->ulid, 'code' => $this->customer->code, 'name' => $this->customer->name]),
            'sales_representative' => $this->whenLoaded('salesRepresentative', fn () => $this->salesRepresentative
                ? ['id' => $this->salesRepresentative->ulid, 'code' => $this->salesRepresentative->code, 'name' => $this->salesRepresentative->name]
                : null),
            'posted_at' => $this->posted_at?->toIso8601ZuluString(),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item): array => [
                'line_number' => $item->line_number,
                'product_id' => $item->product?->ulid,
                'product_code' => $item->product?->code,
                'product_name' => $item->product?->name,
                'stock_condition' => $item->stock_condition,
                'quantity' => (string) $item->quantity,
                'unit_price' => (string) $item->unit_price,
                'net_amount' => (string) $item->net_amount,
                'tax_amount' => (string) $item->tax_amount,
                'line_total' => (string) $item->line_total,
                // Already taken off line_total; negative when an earlier deduction is given back.
                'free_issue_deduction' => (string) $item->free_issue_deduction,
            ])),
        ];
    }
}
