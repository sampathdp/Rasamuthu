import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/sync/sync_coordinator.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/paged_list.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../data/invoice_models.dart';
import '../data/invoice_outbox.dart';
import '../data/invoice_repository.dart';

class InvoiceListScreen extends ConsumerStatefulWidget {
  const InvoiceListScreen({super.key});

  @override
  ConsumerState<InvoiceListScreen> createState() => _InvoiceListScreenState();
}

class _InvoiceListScreenState extends ConsumerState<InvoiceListScreen> {
  String _filter = 'all';
  int _reload = 0;

  InvoiceQuery get _query => switch (_filter) {
    'today' => InvoiceQuery(dateFrom: todayColombo(), dateTo: todayColombo()),
    'unpaid' => const InvoiceQuery(status: 'posted', paymentStatus: 'unpaid'),
    'partial' => const InvoiceQuery(status: 'posted', paymentStatus: 'partial'),
    _ => const InvoiceQuery(),
  };

  @override
  void initState() {
    super.initState();
    // Re-send invoices that were saved but not confirmed by the server.
    Future.microtask(() async {
      await ref.read(syncCoordinatorProvider.notifier).syncNow();
      if (mounted) setState(() => _reload++);
    });
  }

  @override
  Widget build(BuildContext context) {
    final repo = ref.watch(invoiceRepositoryProvider);
    final session = ref.watch(sessionProvider);
    return Scaffold(
      appBar: AppBar(title: const Text('Invoices'), actions: [
        if (session.can(Perm.returnsCreate))
          IconButton(
            tooltip: 'Return without invoice',
            onPressed: () => context.push('/returns/new'),
            icon: const Icon(Icons.assignment_return_rounded),
          ),
      ]),
      floatingActionButton: session.can(Perm.invoicesCreate)
          ? FloatingActionButton.extended(
              onPressed: () async {
                await context.push('/invoices/new');
                ref.invalidate(unconfirmedInvoicesProvider);
                setState(() => _reload++);
                // Counts the new invoice as waiting if it was saved without a connection.
                ref.read(syncCoordinatorProvider.notifier).syncNow().ignore();
              },
              icon: const Icon(Icons.add_rounded),
              label: const Text('New invoice'),
            )
          : null,
      body: PagedList<SalesInvoice>(
        reloadToken: '$_filter-$_reload',
        searchHint: 'Search invoice number',
        emptyTitle: 'No invoices',
        emptyMessage: 'Invoices you create appear here once the server confirms them.',
        emptyIcon: Icons.receipt_long_outlined,
        separator: 0,
        fetch: (page, search) => repo.list(page: page, search: search, query: _query),
        header: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            const _UnconfirmedSection(),
            SizedBox(
              height: 48,
              child: ListView(
                scrollDirection: Axis.horizontal,
                padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
                children: [
                  for (final (v, l) in const [('all', 'All'), ('today', 'Today'), ('unpaid', 'Unpaid'), ('partial', 'Part paid')])
                    Padding(
                      padding: const EdgeInsets.only(right: 8),
                      child: ChoiceChip(label: Text(l), selected: _filter == v, onSelected: (_) => setState(() => _filter = v)),
                    ),
                ],
              ),
            ),
          ],
        ),
        itemBuilder: (context, inv) => Card(
          margin: const EdgeInsets.only(bottom: 10),
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 6),
            child: InvoiceRow(invoice: inv, showCustomer: true),
          ),
        ),
      ),
    );
  }
}

/// Invoices saved on the device that the server has not confirmed.
class _UnconfirmedSection extends ConsumerWidget {
  const _UnconfirmedSection();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final list = ref.watch(unconfirmedInvoicesProvider);
    final items = list.valueOrNull ?? const [];
    if (items.isEmpty) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
      child: SectionCard(
        title: 'Not confirmed by the server',
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 8),
        child: Column(
          children: [
            for (final e in items)
              ListTile(
                contentPadding: EdgeInsets.zero,
                onTap: () => context.push('/invoices/outbox/${e.clientTransactionId}'),
                leading: Icon(
                  e.status == OutboxStatus.rejected ? Icons.error_outline_rounded : Icons.cloud_upload_outlined,
                  color: e.status == OutboxStatus.rejected ? AppColors.danger : AppColors.warning,
                ),
                title: Text(e.customerName),
                subtitle: Text(
                  e.status == OutboxStatus.rejected ? (e.errorMessage ?? 'Rejected') : 'Waiting to send · tap to retry',
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                ),
                trailing: StatusChip(e.status == OutboxStatus.rejected ? 'rejected' : 'pending'),
              ),
          ],
        ),
      ),
    );
  }
}

class InvoiceRow extends StatelessWidget {
  const InvoiceRow({super.key, required this.invoice, this.showBalance = false, this.showCustomer = false});

  final SalesInvoice invoice;
  final bool showBalance;
  final bool showCustomer;

  @override
  Widget build(BuildContext context) {
    final inv = invoice;
    return InkWell(
      borderRadius: BorderRadius.circular(12),
      onTap: () => context.push('/invoices/${inv.id}'),
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 10, horizontal: 8),
        child: Row(
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(inv.invoiceNumber, style: Theme.of(context).textTheme.titleSmall),
                  const SizedBox(height: 2),
                  Text(
                    [
                      if (showCustomer && inv.customer?.name != null) inv.customer!.name!,
                      businessDate(inv.invoiceDate),
                      titleCase(inv.saleType),
                    ].join('  ·  '),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(color: AppColors.fgMuted, fontSize: 13),
                  ),
                ],
              ),
            ),
            const SizedBox(width: 8),
            Column(
              crossAxisAlignment: CrossAxisAlignment.end,
              children: [
                Text(
                  money(showBalance ? inv.balanceDue : inv.grandTotal),
                  style: const TextStyle(fontWeight: FontWeight.w700, fontFeatures: [FontFeature.tabularFigures()]),
                ),
                const SizedBox(height: 4),
                Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    if (inv.status != 'posted') ...[StatusChip(inv.status), const SizedBox(width: 4)],
                    if (inv.status == 'posted') StatusChip(inv.paymentStatus),
                  ],
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
