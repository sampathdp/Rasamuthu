import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:printing/printing.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../data/sales_summary.dart';
import 'sales_summary_pdf.dart';

class SalesSummaryScreen extends ConsumerStatefulWidget {
  const SalesSummaryScreen({super.key});

  @override
  ConsumerState<SalesSummaryScreen> createState() => _SalesSummaryScreenState();
}

class _SalesSummaryScreenState extends ConsumerState<SalesSummaryScreen> {
  // Month to date until the user picks a period.
  late String _to = todayColombo();
  late String _from = '${_to.substring(0, 8)}01';
  String _groupBy = 'day';

  Future<void> _pickPeriod() async {
    final picked = await showDateRangePicker(
      context: context,
      firstDate: DateTime(2020),
      lastDate: DateTime.parse(todayColombo()),
      initialDateRange: DateTimeRange(start: DateTime.parse(_from), end: DateTime.parse(_to)),
    );
    if (picked == null) return;
    setState(() {
      _from = DateFormat('yyyy-MM-dd').format(picked.start);
      _to = DateFormat('yyyy-MM-dd').format(picked.end);
    });
  }

  @override
  Widget build(BuildContext context) {
    final query = (from: _from, to: _to, groupBy: _groupBy);
    final report = ref.watch(salesSummaryProvider(query));
    final lines = report.valueOrNull ?? const <SalesSummaryLine>[];

    return Scaffold(
      appBar: AppBar(title: const Text('Sales summary'), actions: [
        IconButton(
          tooltip: 'Share PDF',
          icon: const Icon(Icons.picture_as_pdf_outlined),
          onPressed: lines.isEmpty
              ? null
              : () async => Printing.sharePdf(
                    bytes: await salesSummaryPdf(query: query, lines: lines, preparedBy: ref.read(sessionProvider).user?.name),
                    filename: 'sales-summary-$_from-$_to.pdf',
                  ),
        ),
      ]),
      body: ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 32), children: [
        OutlinedButton.icon(
          onPressed: _pickPeriod,
          icon: const Icon(Icons.date_range_rounded),
          label: Text('${businessDate(_from)} – ${businessDate(_to)}'),
        ),
        const SizedBox(height: 8),
        SegmentedButton<String>(
          segments: const [ButtonSegment(value: 'day', label: Text('By day')), ButtonSegment(value: 'customer', label: Text('By customer'))],
          selected: {_groupBy},
          onSelectionChanged: (s) => setState(() => _groupBy = s.first),
        ),
        const SizedBox(height: 12),
        ...report.when(
          loading: () => [const LoadingView()],
          error: (e, _) => [ErrorView(error: e, onRetry: () => ref.invalidate(salesSummaryProvider(query)))],
          data: (data) => data.isEmpty
              ? [const EmptyView(title: 'Nothing to report', message: 'No posted sales or returns in this period.')]
              : [
                  _LineCard(title: 'Total', line: totalOf(data)),
                  for (final l in data) _LineCard(title: lineLabel(query, l), line: l),
                ],
        ),
      ]),
    );
  }
}

class _LineCard extends StatelessWidget {
  const _LineCard({required this.title, required this.line});

  final String title;
  final SalesSummaryLine line;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 8),
        child: SectionCard(
          title: title,
          trailing: Text('${line.invoices} inv.', style: const TextStyle(color: AppColors.fgMuted)),
          child: Column(children: [
            InfoRow('Net sales', moneyDec(line.net)),
            InfoRow('Returns', moneyDec(line.returns)),
            InfoRow('Total incl. tax', moneyDec(line.total), emphasize: true),
          ]),
        ),
      );
}
