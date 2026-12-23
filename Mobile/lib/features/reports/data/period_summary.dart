import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../../core/utils/json.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../invoices/data/invoice_outbox.dart';

/// One day or month of `GET reports/period-summary`. Sales are invoiced totals before returns;
/// collections include the automatic receipts of cash sales.
class PeriodLine {
  const PeriodLine({
    required this.period,
    required this.invoices,
    required this.sales,
    required this.cashSales,
    required this.creditSales,
    required this.returns,
    required this.returnsTotal,
    required this.receipts,
    required this.collections,
    required this.creditCollections,
  });

  factory PeriodLine.fromJson(Map<String, dynamic> json) => PeriodLine(
        period: asString(json['period']) ?? '',
        invoices: asInt(json['invoice_count']) ?? 0,
        sales: Dec.parse(asString(json['total_sales'])),
        cashSales: Dec.parse(asString(json['cash_sales'])),
        creditSales: Dec.parse(asString(json['credit_sales'])),
        returns: asInt(json['return_count']) ?? 0,
        returnsTotal: Dec.parse(asString(json['returns_total'])),
        receipts: asInt(json['receipt_count']) ?? 0,
        collections: Dec.parse(asString(json['total_collections'])),
        creditCollections: Dec.parse(asString(json['credit_collections'])),
      );

  /// `YYYY-MM-DD` for a day, `YYYY-MM` for a month. Empty for the totals line.
  final String period;
  final int invoices;
  final Dec sales;
  final Dec cashSales;
  final Dec creditSales;
  final int returns;
  final Dec returnsTotal;
  final int receipts;
  final Dec collections;

  /// Money taken against earlier credit sales, not at the point of a cash sale.
  final Dec creditCollections;

  /// Sales less returns.
  Dec get netSales => sales - returnsTotal;
}

class PeriodSummary {
  const PeriodSummary({required this.totals, required this.rows});

  factory PeriodSummary.fromJson(Map<String, dynamic> json) => PeriodSummary(
        totals: PeriodLine.fromJson(asMap(json['totals']) ?? const {}),
        rows: asMapList(json['rows']).map(PeriodLine.fromJson).toList(),
      );

  final PeriodLine totals;
  final List<PeriodLine> rows;
}

/// What to report on. The server limits a representative to their own documents.
typedef PeriodQuery = ({String from, String to, String groupBy});

final periodSummaryProvider = FutureProvider.autoDispose.family<PeriodSummary, PeriodQuery>((ref, query) async {
  if (!ref.watch(sessionProvider).can(Perm.salesReportsView)) throw const ReportsUnavailable();
  ref.watch(documentsRevisionProvider);
  final data = await ref.watch(apiClientProvider).getData('reports/period-summary', query: {
    'date_from': query.from,
    'date_to': query.to,
    'group_by': query.groupBy,
  });
  return PeriodSummary.fromJson(asMap(data) ?? const {});
});

class ReportsUnavailable implements Exception {
  const ReportsUnavailable();

  @override
  String toString() => 'Not available for your role.';
}

/// First day of the month of [ymd], and the Colombo business date for "today".
String monthStart(String ymd) => '${ymd.substring(0, 8)}01';

/// Today's figures: one day, so the first row (if any) is today.
final todayPeriodProvider = Provider.autoDispose<AsyncValue<PeriodLine>>((ref) {
  final today = todayColombo();
  return ref.watch(periodSummaryProvider((from: today, to: today, groupBy: 'day'))).whenData((s) => s.totals);
});

/// This month to date.
final monthPeriodProvider = Provider.autoDispose<AsyncValue<PeriodLine>>((ref) {
  final today = todayColombo();
  return ref.watch(periodSummaryProvider((from: monthStart(today), to: today, groupBy: 'month'))).whenData((s) => s.totals);
});
