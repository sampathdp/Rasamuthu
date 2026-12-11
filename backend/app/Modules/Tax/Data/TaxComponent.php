<?php

namespace App\Modules\Tax\Data;

final readonly class TaxComponent
{
    public function __construct(
        public int $taxTypeId,
        public string $taxTypeCode,
        public int $taxRateId,
        public string $rate,
        public string $taxableAmount,
        public string $taxAmount,
        public ?int $outputAccountId,
        public ?int $inputAccountId,
        public ?int $expenseAccountId,
        public bool $isRecoverable,
    ) {}
}
