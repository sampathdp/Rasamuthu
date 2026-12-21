import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../data/period_summary.dart';

/// Sales and collections of a period, one card per day ([monthly] false) or per month.
class PeriodReportScreen extends ConsumerStatefulWidget {
  const PeriodReportScreen({super.key, required this.monthly});

  final bool monthly;

  @override
  ConsumerState<PeriodReportScreen> createState() => _PeriodReportScreenState();
}

enum _View { sales, collections }

class _Preset {
  const _Preset(this.label, this.range);

  final String label;
  final ({String from, String to}) Function(DateTime today) range;
}

String _ymd(DateTime d) => DateFormat('yyyy-MM-dd').format(d);

final _dailyPresets = [
  _Preset('Today', (t) => (from: _ymd(t), to: _ymd(t))),
  _Preset('Last 7 days', (t) => (from: _ymd(t.subtract(const Duration(days: 6))), to: _ymd(t))),
  _Preset('This month', (t) => (from: _ymd(DateTime(t.year, t.month)), to: _ymd(t))),
  _Preset('Last month', (t) => (from: _ymd(DateTime(t.year, t.month - 1)), to: _ymd(DateTime(t.year, t.month, 0)))),
];

final _monthlyPresets = [
  _Preset('This year', (t) => (from: _ymd(DateTime(t.year)), to: _ymd(t))),
  _Preset('Last 6 months', (t) => (from: _ymd(DateTime(t.year, t.month - 5)), to: _ymd(t))),
  _Preset('Last year', (t) => (from: _ymd(DateTime(t.year - 1)), to: _ymd(DateTime(t.year, 1, 0)))),
];

class _PeriodReportScreenState extends ConsumerState<PeriodReportScreen> {
  late final List<_Preset> _presets = widget.monthly ? _monthlyPresets : _dailyPresets;
  late final DateTime _today = DateTime.parse(todayColombo());
  late int _preset = widget.monthly ? 0 : 2;
  late String _from;
  late String _to;
  _View _view = _View.sales;

  @override
  void initState() {
    super.initState();
    _apply(_preset);
  }

  void _apply(int index) {
    final r = _presets[index].range(_today);
    _preset = index;
    _from = r.from;
    _to = r.to;
  }

  Future<void> _pickPeriod() async {
    final picked = await showDateRangePicker(
      context: context,
      firstDate: DateTime(2020),
      lastDate: _today,
      initialDateRange: DateTimeRange(start: DateTime.parse(_from), end: DateTime.parse(_to)),
    );
    if (picked == null) return;
    setState(() {
      _preset = -1;
      _from = _ymd(picked.start);
      _to = _ymd(picked.end);
    });
  }

  @override
  Widget build(BuildContext context) {
    final query = (from: _from, to: _to, groupBy: widget.monthly ? 'month' : 'day');
    final report = ref.watch(periodSummaryProvider(query));
    final sales = _view == _View.sales;

    return Scaffold(
      appBar: AppBar(title: Text(widget.monthly ? 'Monthly report' : 'Daily report')),
      body: RefreshIndicator(
        onRefresh: () => ref.refresh(periodSummaryProvider(query).future),
        child: ListView(physics: const AlwaysScrollableScrollPhysics(), padding: const EdgeInsets.fromLTRB(16, 4, 16, 32), children: [
          Wrap(spacing: 8, children: [
            for (var i = 0; i < _presets.length; i++)
              ChoiceChip(label: Text(_presets[i].label), selected: _preset == i, onSelected: (_) => setState(() => _apply(i))),
          ]),
          const SizedBox(height: 8),
          OutlinedButton.icon(
            onPressed: _pickPeriod,
            icon: const Icon(Icons.date_range_rounded),
            label: Text(_from == _to ? businessDate(_from) : '${businessDate(_from)} – ${businessDate(_to)}'),
          ),
          const SizedBox(height: 8),
          SegmentedButton<_View>(
            segments: const [
              ButtonSegment(value: _View.sales, label: Text('Sales'), icon: Icon(Icons.trending_up_rounded)),
              ButtonSegment(value: _View.collections, label: Text('Collections'), icon: Icon(Icons.payments_rounded)),
            ],
            selected: {_view},
            onSelectionChanged: (s) => setState(() => _view = s.first),
          ),
          const SizedBox(height: 12),
          ...report.when(
            loading: () => [const LoadingView()],
            error: (e, _) => [ErrorView(error: e, onRetry: () => ref.invalidate(periodSummaryProvider(query)))],
            data: (data) => data.rows.isEmpty
                ? [const EmptyView(title: 'Nothing to report', message: 'No posted sales or collections in this period.')]
                : [
                    _TotalsCard(totals: data.totals, sales: sales),
                    ..._rows(data.rows.reversed.toList(), sales),
                  ],
          ),
        ]),
      ),
    );
  }

  List<Widget> _rows(List<PeriodLine> rows, bool sales) {
    Dec valueOf(PeriodLine l) => sales ? l.sales : l.collections;
    var max = Dec.zero;
    for (final l in rows) {
      if (valueOf(l) > max) max = valueOf(l);
    }
    return [
      for (final l in rows)
        Padding(
          padding: const EdgeInsets.only(bottom: 8),
          child: SectionCard(
            title: _title(l.period),
            trailing: Text(
              sales ? '${l.invoices} inv.' : '${l.receipts} rec.',
              style: const TextStyle(color: AppColors.fgMuted),
            ),
            child: Column(children: [
              _Bar(value: valueOf(l), max: max, color: sales ? AppColors.accent : AppColors.success),
              const SizedBox(height: 6),
              if (sales) ...[
                InfoRow('Cash sales', moneyDec(l.cashSales)),
                InfoRow('Credit sales', moneyDec(l.creditSales)),
                InfoRow('Returns', moneyDec(l.returnsTotal), valueColor: l.returnsTotal > Dec.zero ? AppColors.danger : null),
                InfoRow('Total sales', moneyDec(l.sales), emphasize: true),
              ] else ...[
                InfoRow('Against credit sales', moneyDec(l.creditCollections)),
                InfoRow('Cash sale receipts', moneyDec(l.collections - l.creditCollections)),
                InfoRow('Total collections', moneyDec(l.collections), emphasize: true),
              ],
            ]),
          ),
        ),
    ];
  }

  String _title(String period) {
    final parsed = DateTime.tryParse(widget.monthly ? '$period-01' : period);
    if (parsed == null) return period;
    return DateFormat(widget.monthly ? 'MMMM yyyy' : 'EEE, d MMM yyyy').format(parsed);
  }
}

class _TotalsCard extends StatelessWidget {
  const _TotalsCard({required this.totals, required this.sales});

  final PeriodLine totals;
  final bool sales;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 8),
        child: SectionCard(
          title: 'Total',
          trailing: Text(sales ? '${totals.invoices} inv.' : '${totals.receipts} rec.', style: const TextStyle(color: AppColors.fgMuted)),
          child: Column(children: [
            if (sales) ...[
              InfoRow('Cash sales', moneyDec(totals.cashSales)),
              InfoRow('Credit sales', moneyDec(totals.creditSales)),
              InfoRow('Total sales', moneyDec(totals.sales), emphasize: true),
              InfoRow('Returns (${totals.returns})', moneyDec(totals.returnsTotal)),
              InfoRow('Net of returns', moneyDec(totals.netSales), emphasize: true),
            ] else ...[
              InfoRow('Against credit sales', moneyDec(totals.creditCollections)),
              InfoRow('Cash sale receipts', moneyDec(totals.collections - totals.creditCollections)),
              InfoRow('Total collections', moneyDec(totals.collections), emphasize: true),
            ],
          ]),
        ),
      );
}

/// Share of the largest period, as a thin bar.
class _Bar extends StatelessWidget {
  const _Bar({required this.value, required this.max, required this.color});

  final Dec value;
  final Dec max;
  final Color color;

  @override
  Widget build(BuildContext context) {
    // Only a proportion for drawing, never shown as money.
    final fraction = max > Dec.zero && value > Dec.zero ? double.parse(value.toFixed(2)) / double.parse(max.toFixed(2)) : 0.0;
    return ClipRRect(
      borderRadius: BorderRadius.circular(4),
      child: LinearProgressIndicator(value: fraction.clamp(0.0, 1.0), minHeight: 6, color: color, backgroundColor: color.withValues(alpha: 0.12)),
    );
  }
}
