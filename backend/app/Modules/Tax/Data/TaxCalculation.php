<?php

namespace App\Modules\Tax\Data;

final readonly class TaxCalculation
{
    /**
     * @param  list<TaxComponent>  $components
     */
    public function __construct(
        public string $netAmount,
        public string $taxAmount,
        public string $grossAmount,
        public array $components,
    ) {}
}
