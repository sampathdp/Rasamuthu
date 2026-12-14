<?php

namespace App\Modules\Collections\Console;

use App\Modules\Collections\Services\CustomerOpeningBalanceService;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Customers\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;

/**
 * Posts customer opening balances from a CSV file with the header "customer_code,amount".
 * A positive amount is a debit balance (the customer owes us); a negative amount is a credit
 * balance. Customers that already have an opening balance are skipped, so the command can be
 * re-run after fixing failed rows.
 */
class ImportCustomerOpeningBalancesCommand extends Command
{
    protected $signature = 'erp:customer-opening-balances
        {file : CSV file with the columns customer_code,amount}
        {--date= : Opening balance date (YYYY-MM-DD); defaults to today}
        {--user= : Id of the user recorded as posting the balances}';

    protected $description = 'Post customer opening balances (outstanding amounts brought forward) from a CSV file';

    public function handle(CustomerOpeningBalanceService $service): int
    {
        $file = (string) $this->argument('file');
        if (! is_readable($file)) {
            $this->error("Cannot read {$file}.");

            return self::FAILURE;
        }

        $date = $this->option('date') !== null
            ? CarbonImmutable::parse((string) $this->option('date'))->toDateString()
            : CarbonImmutable::now(config('erp.business_timezone'))->toDateString();
        if ($this->option('user') !== null) {
            Auth::onceUsingId((int) $this->option('user'));
        }

        $handle = fopen($file, 'r');
        $header = array_map(fn ($column) => strtolower(trim((string) $column, " \t\n\r\0\x0B\u{FEFF}")), fgetcsv($handle, escape: '') ?: []);
        if (! in_array('customer_code', $header, true) || ! in_array('amount', $header, true)) {
            $this->error('The file needs the header customer_code,amount.');
            fclose($handle);

            return self::FAILURE;
        }

        $counts = ['debit' => 0, 'credit' => 0, 'skipped' => 0, 'failed' => 0];
        $line = 1;
        while (($row = fgetcsv($handle, escape: '')) !== false) {
            $line++;
            if ($row === [null]) {
                continue;
            }
            $values = array_combine($header, array_pad($row, count($header), null));
            $code = trim((string) $values['customer_code']);
            $amount = str_replace(',', '', trim((string) $values['amount']));

            $customer = Customer::query()->where('code', $code)->first();
            if ($customer === null || ! is_numeric($amount)) {
                $this->warn("Line {$line}: ".($customer === null ? "customer {$code} not found" : "amount '{$values['amount']}' is not a number").'.');
                $counts['failed']++;

                continue;
            }
            if ($service->hasOpeningBalance((int) $customer->id)) {
                $counts['skipped']++;

                continue;
            }

            try {
                $result = $service->post($customer, $amount, $date);
                $counts[$result['type']]++;
            } catch (BusinessRuleException $exception) {
                $this->warn("Line {$line}: {$exception->getMessage()}");
                $counts['failed']++;
            }
        }
        fclose($handle);

        $this->table(['Debit balances', 'Credit balances', 'Already had one', 'Failed'], [array_values($counts)]);

        return $counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
