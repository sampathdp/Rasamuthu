import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/paged_list.dart';
import '../../products/data/product_models.dart';
import '../data/stock_models.dart';
import '../data/stock_repository.dart';

/// The representative's own vehicle stock, its movement history and loading sheets.
/// Nothing else is shown: the server only returns the assigned vehicle.
class MyStockScreen extends ConsumerWidget {
  const MyStockScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final repo = ref.watch(stockRepositoryProvider);
    return DefaultTabController(
      length: 3,
      child: Scaffold(
        appBar: AppBar(
          title: const Text('My stock'),
          bottom: const TabBar(
            tabs: [
              Tab(text: 'Stock'),
              Tab(text: 'Movements'),
              Tab(text: 'Loading sheets'),
            ],
          ),
        ),
        body: TabBarView(
          children: [
            PagedList<StockBalance>(
              fetch: (page, _) => repo.balances(page: page),
              emptyTitle: 'No stock on your vehicle',
              emptyMessage:
                  'Stock appears here after the warehouse loads your vehicle.',
              emptyIcon: Icons.local_shipping_outlined,
              itemBuilder: (_, b) => _BalanceTile(b),
            ),
            PagedList<StockMovementRow>(
              fetch: (page, _) => repo.movements(page: page),
              emptyTitle: 'No stock movements yet',
              emptyIcon: Icons.swap_vert_rounded,
              itemBuilder: (_, m) => _MovementTile(m),
            ),
            PagedList<LoadingSheet>(
              fetch: (page, _) => repo.sheets(page: page),
              emptyTitle: 'No loading sheets yet',
              emptyIcon: Icons.assignment_outlined,
              itemBuilder: (context, s) => _SheetTile(s),
            ),
          ],
        ),
      ),
    );
  }
}

class _BalanceTile extends StatelessWidget {
  const _BalanceTile(this.balance);

  final StockBalance balance;

  @override
  Widget build(BuildContext context) => SectionCard(
    padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
    child: Row(
      children: [
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                balance.productName ?? '',
                style: const TextStyle(fontWeight: FontWeight.w600),
              ),
              Text(
                balance.productCode ?? '',
                style: const TextStyle(color: AppColors.fgMuted, fontSize: 12),
              ),
            ],
          ),
        ),
        Text(
          '${quantity(balance.quantity)} ${balance.unit ?? ''}',
          style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16),
        ),
      ],
    ),
  );
}

class _MovementTile extends StatelessWidget {
  const _MovementTile(this.movement);

  final StockMovementRow movement;

  static String _label(String type) => switch (type) {
    'transfer_in' => 'Loaded',
    'transfer_out' => 'Unloaded',
    'sales_issue' => 'Sold',
    'sales_return' => 'Customer return',
    'damage_write_off' => 'Damaged',
    _ => titleCase(type.replaceAll('_', ' ')),
  };

  @override
  Widget build(BuildContext context) {
    final inbound = movement.isInbound;
    return SectionCard(
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
      child: Row(
        children: [
          Icon(
            inbound ? Icons.south_west_rounded : Icons.north_east_rounded,
            color: inbound ? AppColors.success : AppColors.danger,
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  movement.productName,
                  style: const TextStyle(fontWeight: FontWeight.w600),
                ),
                Text(
                  '${_label(movement.type)} · ${businessDate(movement.date)}${movement.reference != null ? ' · ${movement.reference}' : ''}',
                  style: const TextStyle(
                    color: AppColors.fgMuted,
                    fontSize: 12,
                  ),
                ),
              ],
            ),
          ),
          Text(
            '${inbound ? '+' : ''}${quantity(movement.quantity)}',
            style: TextStyle(
              fontWeight: FontWeight.w700,
              color: inbound ? AppColors.success : AppColors.danger,
            ),
          ),
        ],
      ),
    );
  }
}

class _SheetTile extends StatelessWidget {
  const _SheetTile(this.sheet);

  final LoadingSheet sheet;

  @override
  Widget build(BuildContext context) => InkWell(
    borderRadius: BorderRadius.circular(16),
    onTap: () => context.push('/stock/sheets/${sheet.id}'),
    child: SectionCard(
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  sheet.number,
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
                Text(
                  '${sheet.typeLabel} · ${businessDate(sheet.date)}',
                  style: const TextStyle(
                    color: AppColors.fgMuted,
                    fontSize: 12,
                  ),
                ),
              ],
            ),
          ),
          if (sheet.needsConfirmation)
            const StatusChip('Confirm receipt', tone: AppColors.warning)
          else
            StatusChip(sheet.confirmation ?? sheet.status),
        ],
      ),
    ),
  );
}
