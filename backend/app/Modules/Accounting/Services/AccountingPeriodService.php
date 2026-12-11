<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\PeriodStatus;
use App\Modules\Accounting\Models\AccountingPeriod;
use App\Modules\Accounting\Models\FinancialYear;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Financial years and monthly accounting periods.
 *
 * Posting takes a SHARED lock on the period row; closing takes an EXCLUSIVE lock. A period
 * therefore cannot be closed while a posting into it is in flight, and nothing can be
 * posted into a closed period.
 */
class AccountingPeriodService
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function createFinancialYear(string $code, string $startDate): FinancialYear
    {
        $start = CarbonImmutable::parse($startDate)->startOfDay();
        if ($start->day !== 1) {
            throw new BusinessRuleException('INVALID_FINANCIAL_YEAR_START', 'A financial year must start on the first day of a month.');
        }
        $end = $start->addYear()->subDay();

        $overlaps = FinancialYear::query()
            ->where('start_date', '<=', $end->toDateString())
            ->where('end_date', '>=', $start->toDateString())
            ->exists();
        if ($overlaps) {
            throw new BusinessRuleException('FINANCIAL_YEAR_OVERLAP', 'The financial year overlaps an existing financial year.');
        }

        return DB::transaction(function () use ($code, $start, $end): FinancialYear {
            $year = FinancialYear::query()->create([
                'company_id' => Company::current()->id,
                'code' => $code,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'status' => PeriodStatus::Open,
            ]);

            for ($number = 1; $number <= 12; $number++) {
                $periodStart = $start->addMonths($number - 1);
                $year->periods()->create([
                    'period_number' => $number,
                    'name' => $periodStart->format('M Y'),
                    'start_date' => $periodStart->toDateString(),
                    'end_date' => $periodStart->endOfMonth()->toDateString(),
                    'status' => PeriodStatus::Open,
                ]);
            }

            $this->auditLogger->record('financial_year_created', 'accounting', $year, newValues: $year->only(['code', 'start_date', 'end_date']));

            return $year;
        });
    }

    /**
     * Returns the open period containing the date, holding a shared lock until commit.
     */
    public function lockOpenPeriodFor(string $date): AccountingPeriod
    {
        $period = AccountingPeriod::query()
            ->with('financialYear')
            ->where('start_date', '<=', $date)
            ->where('end_date', '>=', $date)
            ->sharedLock()
            ->first();

        if ($period === null) {
            throw new BusinessRuleException('NO_ACCOUNTING_PERIOD', "No accounting period exists for {$date}. Create the financial year first.");
        }

        if ($period->status !== PeriodStatus::Open || $period->financialYear->status !== PeriodStatus::Open) {
            throw new BusinessRuleException('PERIOD_CLOSED', "The accounting period {$period->name} is closed for posting.");
        }

        return $period;
    }

    public function isOpen(string $date): bool
    {
        return AccountingPeriod::query()
            ->where('start_date', '<=', $date)
            ->where('end_date', '>=', $date)
            ->where('status', PeriodStatus::Open)
            ->exists();
    }

    public function closePeriod(AccountingPeriod $period): AccountingPeriod
    {
        return DB::transaction(function () use ($period): AccountingPeriod {
            /** @var AccountingPeriod $locked */
            $locked = AccountingPeriod::query()->lockForUpdate()->findOrFail($period->id);

            $hasDrafts = DB::table('journal_entries')
                ->where('accounting_period_id', $locked->id)
                ->where('status', 'draft')
                ->exists();
            if ($hasDrafts) {
                throw new BusinessRuleException('PERIOD_HAS_DRAFTS', 'Post or delete draft journal entries in this period before closing it.');
            }

            $locked->forceFill(['status' => PeriodStatus::Closed, 'closed_at' => now(), 'closed_by' => Auth::id()])->save();
            $this->auditLogger->record('period_closed', 'accounting', $locked, ['status' => 'open'], ['status' => 'closed']);

            return $locked;
        });
    }

    public function reopenPeriod(AccountingPeriod $period, string $reason): AccountingPeriod
    {
        return DB::transaction(function () use ($period, $reason): AccountingPeriod {
            /** @var AccountingPeriod $locked */
            $locked = AccountingPeriod::query()->with('financialYear')->lockForUpdate()->findOrFail($period->id);
            if ($locked->financialYear->status !== PeriodStatus::Open) {
                throw new BusinessRuleException('FINANCIAL_YEAR_CLOSED', 'Periods of a closed financial year cannot be reopened.');
            }

            $locked->forceFill(['status' => PeriodStatus::Open, 'closed_at' => null, 'closed_by' => null])->save();
            $this->auditLogger->record('period_reopened', 'accounting', $locked, ['status' => 'closed'], ['status' => 'open'], $reason);

            return $locked;
        });
    }
}
