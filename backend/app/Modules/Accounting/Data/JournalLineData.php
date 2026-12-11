<?php

namespace App\Modules\Accounting\Data;

use App\Modules\Core\Support\Decimal;
use Brick\Math\BigDecimal;

/**
 * One debit OR credit line. Amounts are numeric strings; dimensions are optional ids used
 * for sub-ledger analysis (customer, supplier, vehicle, representative...).
 */
final readonly class JournalLineData
{
    /**
     * @param  array{customer_id?: int|null, supplier_id?: int|null, cash_bank_account_id?: int|null, warehouse_id?: int|null, vehicle_id?: int|null, sales_representative_id?: int|null, tax_type_id?: int|null}  $dimensions
     */
    public function __construct(
        public int $accountId,
        public string $debit = '0',
        public string $credit = '0',
        public ?string $description = null,
        public array $dimensions = [],
    ) {}

    /**
     * @param  array<string, int|null>  $dimensions
     */
    public static function debit(int $accountId, BigDecimal|string $amount, ?string $description = null, array $dimensions = []): self
    {
        return new self($accountId, (string) Decimal::money($amount), '0', $description, $dimensions);
    }

    /**
     * @param  array<string, int|null>  $dimensions
     */
    public static function credit(int $accountId, BigDecimal|string $amount, ?string $description = null, array $dimensions = []): self
    {
        return new self($accountId, '0', (string) Decimal::money($amount), $description, $dimensions);
    }
}
