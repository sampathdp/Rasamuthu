import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/features/reports/data/sales_summary.dart';
import 'package:rasamuthu_erp_mobile/features/reports/presentation/sales_summary_pdf.dart';

void main() {
  final lines = [
    SalesSummaryLine.fromJson({'group_label': '2026-12-05', 'invoice_count': 2, 'net_sales': '1000.00', 'gross_sales': '1100.00', 'returns_total': '0.00'}),
    // A day with only a return is negative.
    SalesSummaryLine.fromJson({'group_label': '2026-12-10', 'invoice_count': 0, 'net_sales': '-400.00', 'gross_sales': '-440.00', 'returns_total': '440.00'}),
  ];

  test('totals add up, including negative days', () {
    final total = totalOf(lines);

    expect(total.invoices, 2);
    expect(total.net.toFixed(2), '600.00');
    expect(total.total.toFixed(2), '660.00');
    expect(total.returns.toFixed(2), '440.00');
  });

  test('builds a PDF', () async {
    final bytes = await salesSummaryPdf(query: (from: '2026-12-01', to: '2026-12-31', groupBy: 'day'), lines: lines, preparedBy: 'Rep');

    expect(String.fromCharCodes(bytes.take(4)), '%PDF');
  });
}
