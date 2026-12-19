import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../../../core/utils/json.dart';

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
}

final dailySummaryProvider = FutureProvider.autoDispose.family<DailySummary, String>((ref, date) async {
  final data = await ref.watch(apiClientProvider).getData('reports/daily-summary', query: {'date': date});
  return DailySummary.fromJson(asMap(data) ?? const {});
});
