import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../../core/utils/json.dart';

/// One line of `GET reports/sales-summary`. Amounts are net of posted returns.
class SalesSummaryLine {
  const SalesSummaryLine({required this.label, required this.invoices, required this.returns, required this.net, required this.total});

  factory SalesSummaryLine.fromJson(Map<String, dynamic> json) => SalesSummaryLine(
        label: asString(json['group_label']) ?? 'Not assigned',
        invoices: asInt(json['invoice_count']) ?? 0,
        returns: Dec.parse(asString(json['returns_total'])),
        net: Dec.parse(asString(json['net_sales'])),
        total: Dec.parse(asString(json['gross_sales'])),
      );

  final String label;
  final int invoices;
  final Dec returns;
  final Dec net;
  final Dec total;
}

/// What to report on. The server limits a representative to their own sales.
typedef SalesSummaryQuery = ({String from, String to, String groupBy});

/// Name of a line on screen and in the PDF.
String lineLabel(SalesSummaryQuery query, SalesSummaryLine line) => query.groupBy == 'day' ? businessDate(line.label) : line.label;

SalesSummaryLine totalOf(List<SalesSummaryLine> lines) => SalesSummaryLine(
      label: 'Total',
      invoices: lines.fold(0, (a, l) => a + l.invoices),
      returns: lines.fold(Dec.zero, (a, l) => a + l.returns),
      net: lines.fold(Dec.zero, (a, l) => a + l.net),
      total: lines.fold(Dec.zero, (a, l) => a + l.total),
    );

final salesSummaryProvider = FutureProvider.autoDispose.family<List<SalesSummaryLine>, SalesSummaryQuery>((ref, query) async {
  final data = await ref.watch(apiClientProvider).getData('reports/sales-summary', query: {
    'date_from': query.from,
    'date_to': query.to,
    'group_by': query.groupBy,
  });
  return asMapList(asMap(data)?['rows']).map(SalesSummaryLine.fromJson).toList();
});
