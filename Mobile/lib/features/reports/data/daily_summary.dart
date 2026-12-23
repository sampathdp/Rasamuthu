import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/json.dart';
import '../../invoices/data/invoice_outbox.dart';

/// The cash taken in one day, split by what it paid.
class CashCollections {
  const CashCollections({required this.total, required this.todaySales, required this.oldBills, required this.advance});

  factory CashCollections.fromJson(Map<String, dynamic> json) => CashCollections(
        total: Dec.parse(asString(json['total'])),
        todaySales: Dec.parse(asString(json['today_sales'])),
        oldBills: Dec.parse(asString(json['old_bills'])),
        advance: Dec.parse(asString(json['advance'])),
      );

  final Dec total;

  /// Cash sales, and cash paid the same day against that day's credit invoices.
  final Dec todaySales;

  /// Cash paid against invoices of earlier days and opening balances.
  final Dec oldBills;

  /// Cash not set against any bill yet.
  final Dec advance;
}

/// `GET reports/daily-summary` for one business day. Amounts are the server's decimal strings.
class DailySummary {
  const DailySummary({
    required this.invoices,
    required this.totalSales,
    required this.cashSales,
    required this.creditSales,
    required this.returns,
    required this.returnsTotal,
    required this.receipts,
    required this.totalCollections,
    required this.creditCollections,
    required this.byMethod,
    this.cash,
    this.cashByCustomer = const [],
  });

  factory DailySummary.fromJson(Map<String, dynamic> json) => DailySummary(
        invoices: asInt(json['invoice_count']) ?? 0,
        totalSales: asString(json['total_sales']),
        cashSales: asString(json['cash_sales']),
        creditSales: asString(json['credit_sales']),
        returns: asInt(json['return_count']) ?? 0,
        returnsTotal: asString(json['returns_total']),
        receipts: asInt(json['receipt_count']) ?? 0,
        totalCollections: asString(json['total_collections']),
        creditCollections: asString(json['credit_collections']),
        byMethod: [for (final m in asMapList(json['collections_by_method'])) (name: asString(m['name']) ?? 'Other', total: asString(m['total']))],
        cash: switch (asMap(json['cash_collections'])) { final cash? => CashCollections.fromJson(cash), null => null },
        cashByCustomer: [
          for (final row in asMapList(json['cash_by_customer']))
            (
              id: asString(asMap(row['customer'])?['id']) ?? '',
              name: asString(asMap(row['customer'])?['name']) ?? '',
              cash: CashCollections.fromJson(row),
            ),
        ],
      );

  final int invoices;
  final String? totalSales;
  final String? cashSales;
  final String? creditSales;
  final int returns;
  final String? returnsTotal;
  final int receipts;
  final String? totalCollections;

  /// Money taken other than at the point of a cash sale.
  final String? creditCollections;
  final List<({String name, String? total})> byMethod;

  /// Null when the server is older than this figure.
  final CashCollections? cash;

  /// The same cash per customer, largest first.
  final List<({String id, String name, CashCollections cash})> cashByCustomer;
}

final dailySummaryProvider = FutureProvider.autoDispose.family<DailySummary, String>((ref, date) async {
  ref.watch(documentsRevisionProvider);
  final data = await ref.watch(apiClientProvider).getData('reports/daily-summary', query: {'date': date});
  return DailySummary.fromJson(asMap(data) ?? const {});
});
