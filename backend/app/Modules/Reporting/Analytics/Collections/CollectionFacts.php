<?php

namespace App\Modules\Reporting\Analytics\Collections;

use App\Modules\Core\Support\Decimal;
use App\Modules\Reporting\Engine\ReportContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one definition of "collections" for reporting: the payment lines of customer receipts,
 * each in exactly one state, dated by the receipt date.
 *
 *  - posted    money of a posted receipt that is not in question
 *  - pending   a cheque of a posted receipt that has not cleared yet
 *  - returned  a cheque of a posted receipt that bounced. Returning a cheque leaves the receipt
 *              posted, so it is taken out here.
 *  - reversed  a line of a reversed receipt
 *  - draft     not posted
 *
 * Posted collections are "posted" plus "pending", which is what the accounts have credited to
 * the customer. Returned, reversed and draft lines are not collections.
 */
final class CollectionFacts
{
    private const COUNTED = "d.state IN ('posted', 'pending')";

    /** One row per payment line, aliased "d", with the customer as "c". Filters applied. */
    public static function filtered(ReportContext $context, bool $byPeriod = true): Builder
    {
        $lines = DB::table('customer_receipt_payments as p')
            ->join('customer_receipts as r', 'r.id', '=', 'p.customer_receipt_id')
            ->join('payment_methods as m', 'm.id', '=', 'p.payment_method_id')
            ->leftJoin('cheques as q', 'q.id', '=', 'p.cheque_id')
            ->selectRaw('r.id AS receipt_id, r.receipt_date, r.branch_id, r.customer_id, r.sales_representative_id')
            ->selectRaw('p.payment_method_id, p.cash_bank_account_id, m.method_type, p.amount')
            ->selectRaw("CASE WHEN r.status = 'reversed' THEN 'reversed' WHEN r.status <> 'posted' THEN 'draft' WHEN q.status = 'returned' THEN 'returned' WHEN q.id IS NOT NULL AND q.status <> 'cleared' THEN 'pending' ELSE 'posted' END AS state");

        $query = DB::query()->fromSub($lines, 'd')->join('customers as c', 'c.id', '=', 'd.customer_id');
        if ($byPeriod) {
            $query->whereBetween('d.receipt_date', [$context->from(), $context->to()]);
        }

        return $context->constrain($query, [
            'branch_id' => 'd.branch_id',
            'sales_representative_id' => 'd.sales_representative_id',
            'sales_route_id' => 'c.sales_route_id',
            'customer_id' => 'd.customer_id',
            'customer_category_id' => 'c.customer_category_id',
            'payment_method_id' => 'd.payment_method_id',
            'cash_bank_account_id' => 'd.cash_bank_account_id',
        ]);
    }

    public static function selectMeasures(Builder $query): Builder
    {
        $counted = self::COUNTED;
        $sum = fn (string $condition): string => "COALESCE(SUM(CASE WHEN {$condition} THEN d.amount ELSE 0 END), 0)";

        return $query
            ->selectRaw("COUNT(DISTINCT CASE WHEN {$counted} THEN d.receipt_id END) AS receipt_count")
            ->selectRaw($sum("{$counted} AND d.method_type = 'cash'").' AS cash')
            ->selectRaw($sum("{$counted} AND d.method_type = 'cheque'").' AS cheque')
            ->selectRaw($sum("{$counted} AND d.method_type = 'bank_transfer'").' AS bank')
            ->selectRaw($sum("{$counted} AND d.method_type NOT IN ('cash', 'cheque', 'bank_transfer')").' AS other')
            ->selectRaw($sum($counted).' AS collected')
            ->selectRaw($sum("d.state = 'pending'").' AS pending_cheques')
            ->selectRaw($sum("d.state = 'returned'").' AS returned_cheques')
            ->selectRaw($sum("d.state = 'reversed'").' AS reversed')
            ->selectRaw($sum("d.state <> 'draft'").' AS recorded')
            ->selectRaw('MAX(CASE WHEN '.$counted.' THEN d.receipt_date END) AS last_receipt_date');
    }

    /**
     * @return array<string, string|int>
     */
    public static function totals(ReportContext $context): array
    {
        $row = (array) self::selectMeasures(self::filtered($context))->first();

        $totals = ['receipt_count' => (int) $row['receipt_count']];
        foreach (['cash', 'cheque', 'bank', 'other', 'collected', 'pending_cheques', 'returned_cheques', 'reversed', 'recorded'] as $key) {
            $totals[$key] = (string) Decimal::money((string) $row[$key]);
        }

        return $totals;
    }
}
