<?php

use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Representatives\Services\SalesRepresentativeService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('representatives:ensure-floats', function (SalesRepresentativeService $representatives) {
    $created = 0;
    $skipped = 0;
    SalesRepresentative::query()->where('status', 'active')->orderBy('id')->each(function (SalesRepresentative $representative) use ($representatives, &$created, &$skipped): void {
        $hadFloat = CashBankAccount::query()->where('sales_representative_id', $representative->id)->where('is_active', true)->exists();
        if ($hadFloat) {
            return;
        }
        $float = $representatives->ensureFloat($representative);
        if ($float === null) {
            $skipped++;
            $this->warn("{$representative->code}: no ledger account available for a float (check account 1030).");

            return;
        }
        $created++;
        $this->info("{$representative->code}: created float {$float->code}.");
    });
    $this->line("Floats created: {$created}. Skipped: {$skipped}.");
})->purpose('Create the cash float for every active sales representative that has none');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
