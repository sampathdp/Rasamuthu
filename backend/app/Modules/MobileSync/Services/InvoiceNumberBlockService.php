<?php

namespace App\Modules\MobileSync\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Core\Support\BusinessClock;
use App\Modules\MobileSync\Models\InvoiceNumberBlock;
use App\Modules\MobileSync\Models\MobileDevice;
use App\Modules\Representatives\Models\SalesRepresentative;
use Illuminate\Support\Facades\DB;

/**
 * Reserves invoice numbers for a sales representative's phone so it can number and print
 * invoices offline.
 *
 * The numbers come from a per-representative yearly sequence (INV-<rep code>-<year>-<number>),
 * locked like every other document sequence, so two phones can never receive the same number.
 * When an offline invoice is synchronised, {@see self::assertReserved()} accepts only a number
 * that lies inside a block issued to that representative.
 */
class InvoiceNumberBlockService
{
    public const NUMBER_PATTERN = '/^(?<prefix>.+)-(?<year>\d{4})-(?<number>\d+)$/';

    public function __construct(
        private readonly DocumentNumberService $sequences,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Allocates a new block. $remaining is how many numbers the phone still holds; a phone that
     * still has plenty is refused so numbers are not hoarded.
     */
    public function allocate(MobileDevice $device, int $salesRepresentativeId, int $remaining = 0): InvoiceNumberBlock
    {
        $size = (int) config('erp.sync.invoice_number_block_size', 100);
        $lowWater = (int) config('erp.sync.invoice_number_low_water', 30);
        if ($remaining > $lowWater) {
            throw new BusinessRuleException('NUMBER_BLOCK_NOT_NEEDED', "This phone still has {$remaining} invoice numbers; ask again when fewer than {$lowWater} remain.", status: 409);
        }

        $representative = SalesRepresentative::query()->findOrFail($salesRepresentativeId);
        $today = BusinessClock::todayString();
        $year = (int) substr($today, 0, 4);
        $prefix = 'INV-'.$representative->code;

        return DB::transaction(function () use ($device, $representative, $year, $prefix, $size, $today): InvoiceNumberBlock {
            $reserved = $this->sequences->reserveBlock('sales_invoice_rep', $today, $prefix, $size, "R{$representative->id}");

            $block = InvoiceNumberBlock::query()->create([
                'sales_representative_id' => $representative->id,
                'mobile_device_id' => $device->id,
                'year' => $year,
                'prefix' => $prefix,
                'padding' => $reserved['padding'],
                'start_number' => $reserved['start'],
                'end_number' => $reserved['start'] + $size - 1,
                'allocated_at' => now(),
            ]);
            $this->auditLogger->record('invoice_number_block_allocated', 'mobile', $block, newValues: [
                'representative' => $representative->code, 'from' => $block->format($block->start_number), 'to' => $block->format($block->end_number),
            ]);

            return $block;
        });
    }

    /**
     * Throws unless $invoiceNumber belongs to a block issued to the representative.
     */
    public function assertReserved(string $invoiceNumber, int $salesRepresentativeId): void
    {
        if (! preg_match(self::NUMBER_PATTERN, $invoiceNumber, $m)) {
            $this->refuse($invoiceNumber, $salesRepresentativeId, 'The invoice number is not in the expected format.');
        }

        $inBlock = InvoiceNumberBlock::query()
            ->where('sales_representative_id', $salesRepresentativeId)
            ->where('prefix', $m['prefix'])
            ->where('year', (int) $m['year'])
            ->where('start_number', '<=', (int) $m['number'])
            ->where('end_number', '>=', (int) $m['number'])
            ->exists();
        if (! $inBlock) {
            $this->refuse($invoiceNumber, $salesRepresentativeId, 'The invoice number was not issued to this sales representative.');
        }
    }

    private function refuse(string $invoiceNumber, int $salesRepresentativeId, string $message): never
    {
        $this->auditLogger->record('invoice_number_rejected', 'mobile', null, newValues: ['invoice_number' => $invoiceNumber, 'sales_representative_id' => $salesRepresentativeId]);

        throw new BusinessRuleException('INVOICE_NUMBER_NOT_ALLOWED', $message, status: 403);
    }
}
