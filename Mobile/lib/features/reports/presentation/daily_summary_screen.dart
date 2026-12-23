import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../data/daily_summary.dart';

class DailySummaryScreen extends ConsumerStatefulWidget {
  const DailySummaryScreen({super.key});

  @override
  ConsumerState<DailySummaryScreen> createState() => _DailySummaryScreenState();
}

class _DailySummaryScreenState extends ConsumerState<DailySummaryScreen> {
  String _date = todayColombo();

  Future<void> _pickDate() async {
    final picked = await showDatePicker(
      context: context,
      firstDate: DateTime(2020),
      lastDate: DateTime.parse(todayColombo()),
      initialDate: DateTime.parse(_date),
    );
    if (picked == null) return;
    setState(() => _date = DateFormat('yyyy-MM-dd').format(picked));
  }

  @override
  Widget build(BuildContext context) {
    final report = ref.watch(dailySummaryProvider(_date));

    return Scaffold(
      appBar: AppBar(title: const Text('Daily summary')),
      body: RefreshIndicator(
        onRefresh: () => ref.refresh(dailySummaryProvider(_date).future),
        child: ListView(physics: const AlwaysScrollableScrollPhysics(), padding: const EdgeInsets.fromLTRB(16, 4, 16, 32), children: [
          OutlinedButton.icon(
            onPressed: _pickDate,
            icon: const Icon(Icons.calendar_today_rounded),
            label: Text(businessDate(_date)),
          ),
          const SizedBox(height: 12),
          ...report.when(
            loading: () => [const LoadingView()],
            error: (e, _) => [ErrorView(error: e, onRetry: () => ref.invalidate(dailySummaryProvider(_date)))],
            data: _cards,
          ),
        ]),
      ),
    );
  }

  List<Widget> _cards(DailySummary s) => [
        _card('Sales', '${s.invoices} inv.', [
          InfoRow('Cash sales', money(s.cashSales)),
          InfoRow('Credit sales', money(s.creditSales)),
          InfoRow('Total sales', money(s.totalSales), emphasize: true),
        ]),
        _card('Collections', '${s.receipts} rec.', [
          for (final m in s.byMethod) InfoRow(m.name, money(m.total)),
          InfoRow('Of which against credit', money(s.creditCollections)),
          InfoRow('Total collections', money(s.totalCollections), emphasize: true),
        ]),
        if (s.cash case final cash?)
          _card('Cash collected', '', [
            InfoRow("From the day's sales", moneyDec(cash.todaySales)),
            InfoRow('From old bills', moneyDec(cash.oldBills)),
            if (!cash.advance.isZero) InfoRow('Advance (no bill)', moneyDec(cash.advance)),
            InfoRow('Total cash', moneyDec(cash.total), emphasize: true),
          ]),
        if (s.cashByCustomer.isNotEmpty)
          _card('Cash by customer', '${s.cashByCustomer.length} cust.', [for (final c in s.cashByCustomer) _customerRow(c.id, c.name, c.cash)]),
        _card('Returns', '${s.returns} ret.', [
          InfoRow('Total returns', money(s.returnsTotal), emphasize: true),
        ]),
      ];

  /// A customer's cash of the day and what it paid. Opens the customer.
  Widget _customerRow(String id, String name, CashCollections cash) => InkWell(
        onTap: () => context.push('/customers/$id'),
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 8),
          child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(name, style: const TextStyle(fontWeight: FontWeight.w600)),
                const SizedBox(height: 2),
                Text(
                  [
                    if (!cash.todaySales.isZero) "Day's sales ${moneyDec(cash.todaySales)}",
                    if (!cash.oldBills.isZero) 'Old bills ${moneyDec(cash.oldBills)}',
                    if (!cash.advance.isZero) 'Advance ${moneyDec(cash.advance)}',
                  ].join('\n'),
                  style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5),
                ),
              ]),
            ),
            const SizedBox(width: 12),
            Text(moneyDec(cash.total), style: const TextStyle(fontWeight: FontWeight.w700, fontFeatures: [FontFeature.tabularFigures()])),
          ]),
        ),
      );

  Widget _card(String title, String count, List<Widget> rows) => Padding(
        padding: const EdgeInsets.only(bottom: 8),
        child: SectionCard(
          title: title,
          trailing: Text(count, style: const TextStyle(color: AppColors.fgMuted)),
          child: Column(children: rows),
        ),
      );
}
