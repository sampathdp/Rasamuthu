<?php

namespace App\Modules\Sales\Http\Resources;

use App\Modules\Core\Http\PublicReference;
use App\Modules\Core\Support\Decimal;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SalesInvoice
 */
class SalesInvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'invoice_number' => $this->invoice_number,
            'sale_type' => $this->sale_type->value,
            'status' => $this->status->value,
            'payment_status' => $this->payment_status->value,
            'origin' => $this->origin,
            'client_reference' => $this->client_reference,
            'invoice_date' => $this->invoice_date->toDateString(),
            'due_date' => $this->due_date->toDateString(),
            'customer' => $this->whenLoaded('customer', fn () => ['id' => $this->customer->ulid, 'code' => $this->customer->code, 'name' => $this->customer->name]),
            'sales_representative' => $this->whenLoaded('salesRepresentative', fn () => $this->salesRepresentative
                ? ['id' => $this->salesRepresentative->ulid, 'code' => $this->salesRepresentative->code, 'name' => $this->salesRepresentative->name]
                : null),
            'warehouse' => $this->whenLoaded('warehouse', fn () => ['id' => $this->warehouse->ulid, 'code' => $this->warehouse->code, 'name' => $this->warehouse->name]),
            'branch' => $this->whenLoaded('branch', fn () => [
                'id' => $this->branch->ulid,
                'code' => $this->branch->code,
                'name' => $this->branch->name,
                'legal_name' => $this->branch->legal_name,
                'taxpayer_identification_number' => $this->branch->taxpayer_identification_number,
                'vat_registration_number' => $this->branch->vat_registration_number,
                'address_line1' => $this->branch->address_line1,
                'address_line2' => $this->branch->address_line2,
                'city' => $this->branch->city,
                'phone' => $this->branch->phone,
            ]),
            'notes' => $this->notes,
            'prices_include_tax' => $this->prices_include_tax,
            'gross_total' => (string) $this->gross_total,
            'discount_total' => (string) Decimal::money(Decimal::of($this->line_discount_total)->plus($this->invoice_discount_amount)),
            'invoice_discount_amount' => (string) $this->invoice_discount_amount,
            'net_total' => (string) $this->net_total,
            'tax_total' => (string) $this->tax_total,
            'grand_total' => (string) $this->grand_total,
            'amount_paid' => (string) $this->amount_paid,
            'amount_credited' => (string) $this->amount_credited,
            'balance_due' => (string) $this->balance_due,
            'posted_at' => $this->posted_at?->toIso8601ZuluString(),
            'payments' => $this->whenLoaded('receiptAllocations', fn () => $this->payments()),
            'returns' => $this->whenLoaded('salesReturns', fn () => $this->salesReturns->flatMap(fn ($return) => $return->items->map(fn ($item): array => [
                'return_number' => $return->return_number,
                'product_code' => $item->product?->code,
                'product_name' => $item->product?->name,
                'quantity' => (string) $item->quantity,
                'unit_price' => (string) $item->unit_price,
                'line_total' => (string) $item->line_total,
            ]))->values()),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item): array => [
                'line_number' => $item->line_number,
                'product_id' => $item->product?->ulid,
                'product_code' => $item->product?->code,
                'product_name' => $item->product?->name,
                'unit' => $item->relationLoaded('unit') ? PublicReference::of($item->unit) : null,
                'quantity' => (string) $item->quantity,
                'unit_price' => (string) $item->unit_price,
                'price_source' => $item->price_source,
                'discount_percent' => (string) $item->discount_percent,
                'gross_amount' => (string) $item->gross_amount,
                'discount_amount' => (string) $item->discount_amount,
                'net_amount' => (string) $item->net_amount,
                'tax_amount' => (string) $item->tax_amount,
                'line_total' => (string) $item->line_total,
                'is_free_issue' => $item->is_free_issue,
                // Added by a free-issue scheme: the server works it out again when the invoice is saved.
                'is_scheme_free_issue' => $item->free_issue_scheme_id !== null,
                'taxes' => $item->relationLoaded('taxes') ? $item->taxes->map(fn ($tax): array => [
                    'tax_type_id' => $tax->tax_type_id, 'rate' => (string) $tax->rate,
                    'taxable_amount' => (string) $tax->taxable_amount, 'tax_amount' => (string) $tax->tax_amount,
                ]) : [],
            ])),
        ];
    }

    /**
     * What has been paid towards this invoice, tender by tender. A receipt that was split over
     * several invoices shows as one line with the amount that went to this one.
     *
     * @return list<array<string, mixed>>
     */
    private function payments(): array
    {
        $lines = [];
        foreach ($this->receiptAllocations as $allocation) {
            $receipt = $allocation->receipt;
            $line = [
                'receipt_number' => $receipt->receipt_number,
                'date' => $receipt->receipt_date->toDateString(),
            ];

            if (! Decimal::of($receipt->total_amount)->isEqualTo($allocation->amount)) {
                $lines[] = $line + [
                    'method' => $receipt->payments->map(fn ($p) => $p->paymentMethod->name)->unique()->implode(' + '),
                    'amount' => (string) $allocation->amount,
                    'reference' => null,
                    'cheque_date' => null,
                ];

                continue;
            }

            foreach ($receipt->payments as $payment) {
                $lines[] = $line + [
                    'method' => $payment->paymentMethod->name,
                    'amount' => (string) $payment->amount,
                    'reference' => $payment->reference,
                    'cheque_date' => $payment->cheque?->cheque_date->toDateString(),
                ];
            }
        }

        return $lines;
    }
}
