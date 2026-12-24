<?php

namespace App\Modules\Reporting\Engine;

use App\Modules\Identity\Models\User;
use App\Modules\Reporting\Analytics\Collections;
use App\Modules\Reporting\Analytics\Financial;
use App\Modules\Reporting\Analytics\Inventory;
use App\Modules\Reporting\Analytics\Performance;
use App\Modules\Reporting\Analytics\Receivables;
use App\Modules\Reporting\Analytics\Sales;

/** Every report of the module, in the order the menu shows them. */
class ReportCatalogue
{
    /** @var list<class-string<Report>> */
    private const REPORTS = [
        Sales\SalesSummaryByGroupReport::class,
        Sales\DailySalesReport::class,
        Sales\MonthlySalesReport::class,
        Sales\SalesByRepresentativeReport::class,
        Sales\SalesByCustomerReport::class,
        Sales\SalesByProductReport::class,
        Sales\SalesByCategoryReport::class,
        Sales\SalesByRouteReport::class,
        Sales\InvoiceRegisterReport::class,
        Sales\ReturnsAndCancellationsReport::class,
        Sales\ReturnedItemsReport::class,
        Collections\CollectionSummaryReport::class,
        Collections\DailyCollectionsReport::class,
        Collections\CollectionsByRepresentativeReport::class,
        Collections\CollectionsByCustomerReport::class,
        Collections\ReceiptRegisterReport::class,
        Collections\PaymentMethodReport::class,
        Collections\ChequeMonitoringReport::class,
        Collections\ReceiptReversalsReport::class,
        Collections\UnallocatedReceiptsReport::class,
        Receivables\CustomerOutstandingReport::class,
        Receivables\ReceivablesAgeingDetailReport::class,
        Receivables\InvoiceCollectionStatusReport::class,
        Receivables\CreditUtilizationReport::class,
        Inventory\StockOverviewReport::class,
        Inventory\StockMovementReport::class,
        Inventory\StockValuationReport::class,
        Inventory\StockBatchesReport::class,
        Inventory\StockAgeingReport::class,
        Inventory\LowStockReport::class,
        Inventory\WarehouseStockReport::class,
        Financial\ProfitAndLossStatement::class,
        Financial\TrialBalanceStatement::class,
        Financial\GeneralLedgerStatement::class,
        Financial\BalanceSheetStatement::class,
        Financial\TaxSummaryReport::class,
        Financial\ExpenseReport::class,
        Performance\RepresentativePerformanceReport::class,
        Performance\RouteActivityReport::class,
    ];

    /** Asked for, but the system does not hold what they need. They are listed, never guessed. */
    public const UNAVAILABLE = [
        ['group' => 'performance', 'title' => 'Collection efficiency', 'dependency' => 'No approved business definition of collection efficiency.'],
        ['group' => 'performance', 'title' => 'Customer visits', 'dependency' => 'The system records no customer visits. GPS points are not visits.'],
    ];

    /** @return list<Report> */
    public function all(): array
    {
        return array_map(fn (string $class): Report => app($class), self::REPORTS);
    }

    public function find(string $key): ?Report
    {
        foreach ($this->all() as $report) {
            if ($report->key() === $key) {
                return $report;
            }
        }

        return null;
    }

    public function allows(Report $report, User $user): bool
    {
        foreach ($report->permissions() as $permission) {
            if (! $user->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<Report> */
    public function permitted(User $user): array
    {
        return array_values(array_filter($this->all(), fn (Report $report): bool => $this->allows($report, $user)));
    }
}
