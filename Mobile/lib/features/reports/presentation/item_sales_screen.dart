import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../data/item_sales.dart';

class ItemSalesScreen extends ConsumerStatefulWidget {
  const ItemSalesScreen({super.key});

  @override
  ConsumerState<ItemSalesScreen> createState() => _ItemSalesScreenState();
}

class _ItemSalesScreenState extends ConsumerState<ItemSalesScreen> {
  // Month to date until the user picks a period.
  late String _to = todayColombo();
  late String _from = '${_to.substring(0, 8)}01';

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
    final query = (from: _from, to: _to);
    final report = ref.watch(itemSalesProvider(query));

    return Scaffold(
      appBar: AppBar(title: const Text('Item-wise sales')),
      body: RefreshIndicator(
        onRefresh: () => ref.refresh(itemSalesProvider(query).future),
        child: ListView(physics: const AlwaysScrollableScrollPhysics(), padding: const EdgeInsets.fromLTRB(16, 4, 16, 32), children: [
          OutlinedButton.icon(
            onPressed: _pickPeriod,
            icon: const Icon(Icons.date_range_rounded),
            label: Text('${businessDate(_from)} – ${businessDate(_to)}'),
          ),
          const SizedBox(height: 12),
          ...report.when(
            loading: () => [const LoadingView()],
            error: (e, _) => [ErrorView(error: e, onRetry: () => ref.invalidate(itemSalesProvider(query)))],
            data: (lines) => lines.isEmpty
                ? [const EmptyView(title: 'Nothing to report', message: 'No posted sales or returns in this period.')]
                : [_total(lines), for (final l in lines) _item(l)],
          ),
        ]),
      ),
    );
  }

  Widget _total(List<ItemSalesLine> lines) => _card('Total', '${lines.length} item${lines.length == 1 ? '' : 's'}', [
        InfoRow('Net sales', moneyDec(lines.fold(Dec.zero, (a, l) => a + l.net))),
        InfoRow('Returns', moneyDec(lines.fold(Dec.zero, (a, l) => a + l.returns))),
        InfoRow('Total incl. tax', moneyDec(lines.fold(Dec.zero, (a, l) => a + l.total)), emphasize: true),
      ]);

  Widget _item(ItemSalesLine l) => _card(l.name, l.code, [
        InfoRow('Sold', '${quantity(l.sold.toString())} ${l.unit}'),
        if (!l.free.isZero) InfoRow('Of which free', '${quantity(l.free.toString())} ${l.unit}'),
        if (!l.returned.isZero) InfoRow('Returned', '${quantity(l.returned.toString())} ${l.unit}'),
        InfoRow('Net sales', moneyDec(l.net)),
        InfoRow('Total incl. tax', moneyDec(l.total), emphasize: true),
      ]);

  Widget _card(String title, String note, List<Widget> rows) => Padding(
        padding: const EdgeInsets.only(bottom: 8),
        child: SectionCard(
          title: title,
          trailing: Text(note, style: const TextStyle(color: AppColors.fgMuted)),
          child: Column(children: rows),
        ),
      );
}
