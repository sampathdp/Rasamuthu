import 'dart:typed_data';

import 'package:pdf/pdf.dart';
import 'package:pdf/widgets.dart' as pw;

import '../../../core/utils/format.dart';
import '../data/sales_summary.dart';

/// The report as an A4 PDF. The built-in font covers Latin text only.
Future<Uint8List> salesSummaryPdf({required SalesSummaryQuery query, required List<SalesSummaryLine> lines, String? preparedBy}) {
  List<String> cells(String label, SalesSummaryLine l) => [
        label,
        '${l.invoices}',
        moneyDec(l.returns, withCurrency: false),
        moneyDec(l.net, withCurrency: false),
        moneyDec(l.total, withCurrency: false),
      ];

  final document = pw.Document()
    ..addPage(pw.MultiPage(
      pageFormat: PdfPageFormat.a4,
      build: (_) => [
        pw.Text('Sales summary (LKR)', style: pw.TextStyle(fontSize: 16, fontWeight: pw.FontWeight.bold)),
        pw.Text('${businessDate(query.from)} to ${businessDate(query.to)}${preparedBy == null ? '' : ' - $preparedBy'}'),
        pw.SizedBox(height: 12),
        pw.TableHelper.fromTextArray(
          headers: [query.groupBy == 'day' ? 'Day' : 'Customer', 'Invoices', 'Returns', 'Net sales', 'Total incl. tax'],
          data: [for (final l in lines) cells(lineLabel(query, l), l), cells('Total', totalOf(lines))],
          headerStyle: pw.TextStyle(fontWeight: pw.FontWeight.bold, fontSize: 10),
          cellStyle: const pw.TextStyle(fontSize: 9),
          cellAlignments: {for (var i = 1; i < 5; i++) i: pw.Alignment.centerRight},
        ),
      ],
      footer: (context) => pw.Align(alignment: pw.Alignment.centerRight, child: pw.Text('Page ${context.pageNumber} of ${context.pagesCount}', style: const pw.TextStyle(fontSize: 8))),
    ));
  return document.save();
}
