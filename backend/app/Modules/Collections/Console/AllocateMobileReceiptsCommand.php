<?php

namespace App\Modules\Collections\Console;

use App\Modules\Collections\Models\CustomerReceipt;
use App\Modules\Collections\Services\CustomerReceiptService;
use App\Modules\Sales\Enums\DocumentStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Allocates collections that phones sent without invoices while offline. Only mobile receipts
 * are touched: an advance left open in the office is deliberate. Lists the result by default
 * and keeps it only with --apply; running it again finds nothing left to do.
 */
class AllocateMobileReceiptsCommand extends Command
{
    protected $signature = 'erp:allocate-mobile-receipts
        {--apply : Make the changes; without it they are only listed}';

    protected $description = 'Allocate unallocated mobile collections to the oldest debts of their customers';

    public function handle(CustomerReceiptService $receipts): int
    {
        // The preview runs the real allocation and rolls it back, so it shows exactly what --apply does.
        DB::beginTransaction();

        try {
            $rows = [];
            $pending = CustomerReceipt::query()
                ->with('customer')
                ->where('origin', 'mobile')
                ->where('status', DocumentStatus::Posted)
                ->where('unallocated_amount', '>', 0)
                ->whereNull('cash_sale_invoice_id')
                ->orderBy('receipt_date')->orderBy('id')
                ->get();

            foreach ($pending as $receipt) {
                $after = $receipts->autoAllocate($receipt)->refresh();
                if ($after->unallocated_amount !== $receipt->unallocated_amount) {
                    $rows[] = [
                        $receipt->receipt_number, $receipt->customer->name, $receipt->unallocated_amount,
                        $after->opening_allocated_amount, $after->allocated_amount, $after->unallocated_amount,
                    ];
                }
            }

            $this->option('apply') ? DB::commit() : DB::rollBack();
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        if ($rows === []) {
            $this->info('Nothing to allocate.');

            return self::SUCCESS;
        }

        $this->table(['Receipt', 'Customer', 'Unallocated before', 'To opening balance', 'To invoices', 'Left as credit'], $rows);

        if ($this->option('apply')) {
            $this->info(count($rows).' receipt(s) allocated.');
        } else {
            $this->warn('Nothing was changed. Run again with --apply to allocate these receipts.');
        }

        return self::SUCCESS;
    }
}
