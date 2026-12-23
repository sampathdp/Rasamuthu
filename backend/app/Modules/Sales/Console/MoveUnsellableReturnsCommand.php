<?php

namespace App\Modules\Sales\Console;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Sales\Enums\DocumentStatus;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Services\UnsellableReturnStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Corrects returns posted before expired and damaged goods had a store. Lists the lines by
 * default and changes them only with --apply; running it again finds nothing left to do.
 */
class MoveUnsellableReturnsCommand extends Command
{
    protected $signature = 'erp:returns-to-damaged-store
        {--reclassify=* : Return number whose resaleable lines were really expired or damaged}
        {--as=expired : Condition for the reclassified lines (expired or damaged)}
        {--apply : Make the changes; without it they are only listed}';

    protected $description = 'Move already posted expired/damaged customer returns into the Returns & Damages store';

    public function handle(UnsellableReturnStore $store): int
    {
        $as = (string) $this->option('as');
        if (! in_array($as, ['expired', 'damaged'], true)) {
            $this->error('--as must be expired or damaged.');

            return self::INVALID;
        }

        $changes = array_map(fn ($line): array => [$line, $line->stock_condition], $store->linesOutsideStore());
        foreach (array_unique((array) $this->option('reclassify')) as $number) {
            $return = SalesReturn::query()->with('items.product')->where('return_number', $number)->first();
            $lines = $return?->status === DocumentStatus::Posted ? $return->items->where('stock_condition', 'sellable') : collect();
            if ($lines->isEmpty()) {
                $this->error("{$number}: no posted return with resaleable lines was found.");

                return self::FAILURE;
            }
            foreach ($lines as $line) {
                $changes[] = [$line, $as];
            }
        }

        if ($changes === []) {
            $this->info('Nothing to move.');

            return self::SUCCESS;
        }

        $numbers = SalesReturn::query()->whereIn('id', array_map(fn (array $c) => $c[0]->sales_return_id, $changes))->pluck('return_number', 'id');
        $this->table(['Return', 'Line', 'Product', 'Base quantity', 'Condition now', 'Condition after'], array_map(fn (array $c): array => [
            $numbers[$c[0]->sales_return_id], $c[0]->line_number, $c[0]->product->name, $c[0]->base_quantity, $c[0]->stock_condition, $c[1],
        ], $changes));

        if (! $this->option('apply')) {
            $this->warn('Nothing was changed. Run again with --apply to move these lines.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($changes, $store): void {
                foreach ($changes as [$line, $condition]) {
                    $store->moveIn($line, $condition);
                }
            });
        } catch (BusinessRuleException $exception) {
            $this->error($exception->getMessage().' Nothing was changed.');

            return self::FAILURE;
        }
        $this->info(count($changes).' line(s) moved.');

        return self::SUCCESS;
    }
}
