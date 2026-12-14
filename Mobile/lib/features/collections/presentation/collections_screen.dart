import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/sync/sync_coordinator.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/paged_list.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../invoices/data/invoice_outbox.dart';
import '../../invoices/printing/print_receipt_action.dart';
import '../data/collection_models.dart';
import '../data/collection_repository.dart';

/// The representative's collections: today's total, collections not yet confirmed by the
/// server, and the receipt history from the ERP.
class CollectionsScreen extends ConsumerStatefulWidget {
  const CollectionsScreen({super.key});

  @override
  ConsumerState<CollectionsScreen> createState() => _CollectionsScreenState();
}

class _CollectionsScreenState extends ConsumerState<CollectionsScreen> {
  String _filter = 'all';
  int _reload = 0;

  @override
  void initState() {
    super.initState();
    // Re-send collections that were saved but not confirmed by the server.
    Future.microtask(() async {
      await ref.read(syncCoordinatorProvider.notifier).syncNow();
      if (mounted) _refresh();
    });
  }

  void _refresh() {
    ref.invalidate(todayCollectionsProvider);
    ref.invalidate(unconfirmedReceiptsProvider);
    setState(() => _reload++);
  }

  /// Tapping a posted receipt offers its payment slip, to give the customer proof of payment.
  Future<void> _confirmPrint(ReceiptSummary r) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(r.receiptNumber),
        content: Text('Print the payment slip for ${r.customer?.name ?? 'this customer'} (${money(r.totalAmount)})?'),
        actions: [
          TextButton(onPressed: () => Navigator.of(context).pop(false), child: const Text('Cancel')),
          FilledButton.icon(
            onPressed: () => Navigator.of(context).pop(true),
            icon: const Icon(Icons.print_rounded),
            label: const Text('Print slip'),
          ),
        ],
      ),
    );
    if (confirmed == true && mounted) await printPaymentSlipById(context, ref, r.id);
  }

  @override
  Widget build(BuildContext context) {
    final repo = ref.watch(collectionRepositoryProvider);
    final session = ref.watch(sessionProvider);
    final today = todayColombo();
    return Scaffold(
      appBar: AppBar(title: const Text('Collections')),
      floatingActionButton: session.can(Perm.receiptsCreate)
          ? FloatingActionButton.extended(
              onPressed: () async {
                await context.push('/collections/new');
                _refresh();
                ref.read(syncCoordinatorProvider.notifier).syncNow().ignore();
              },
              icon: const Icon(Icons.add_rounded),
              label: const Text('Record collection'),
            )
          : null,
      body: !session.can(Perm.receiptsView)
          ? const Padding(
              padding: EdgeInsets.all(16),
              child: Notice(tone: NoticeTone.warning, title: 'Not available', message: 'Your role cannot view collections.'),
            )
          : PagedList<ReceiptSummary>(
              reloadToken: '$_filter-$_reload',
              searchHint: 'Receipt number or customer',
              emptyTitle: 'No collections',
              emptyMessage: 'Collections you record appear here once the server confirms them.',
              emptyIcon: Icons.payments_outlined,
              separator: 0,
              fetch: (page, search) => repo.receipts(
                page: page,
                search: search,
                dateFrom: _filter == 'today' ? today : null,
                dateTo: _filter == 'today' ? today : null,
                status: _filter == 'reversed' ? 'reversed' : null,
              ),
              header: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const _TodayCard(),
                  _UnconfirmedSection(onChanged: _refresh),
                  SizedBox(
                    height: 48,
                    child: ListView(
                      scrollDirection: Axis.horizontal,
                      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
                      children: [
                        for (final (v, l) in const [('all', 'All'), ('today', 'Today'), ('reversed', 'Reversed')])
                          Padding(
                            padding: const EdgeInsets.only(right: 8),
                            child: ChoiceChip(label: Text(l), selected: _filter == v, onSelected: (_) => setState(() => _filter = v)),
                          ),
                      ],
                    ),
                  ),
                ],
              ),
              itemBuilder: (context, r) => Card(
                margin: const EdgeInsets.only(bottom: 10),
                clipBehavior: Clip.antiAlias,
                child: InkWell(
                  onTap: r.status == 'posted' ? () => _confirmPrint(r) : null,
                  child: ReceiptRow(receipt: r),
                ),
              ),
            ),
    );
  }
}

class _TodayCard extends ConsumerWidget {
  const _TodayCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final today = ref.watch(todayCollectionsProvider);
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 4, 16, 8),
      child: SectionCard(
        title: "Today's collections",
        child: today.when(
          loading: () => const LinearProgressIndicator(),
          error: (_, _) => const Text('Unavailable', style: TextStyle(color: AppColors.fgSubtle)),
          data: (t) => Row(
            children: [
              Expanded(
                child: Text(
                  moneyDec(t.total),
                  style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w700, fontFeatures: [FontFeature.tabularFigures()]),
                ),
              ),
              Text('${t.count} receipt${t.count == 1 ? '' : 's'}', style: const TextStyle(color: AppColors.fgMuted)),
            ],
          ),
        ),
      ),
    );
  }
}

/// Collections saved on the phone that the server has not confirmed.
class _UnconfirmedSection extends ConsumerStatefulWidget {
  const _UnconfirmedSection({required this.onChanged});

  final VoidCallback onChanged;

  @override
  ConsumerState<_UnconfirmedSection> createState() => _UnconfirmedSectionState();
}

class _UnconfirmedSectionState extends ConsumerState<_UnconfirmedSection> {
  final _busy = <String>{};

  Future<void> _retry(OutboxEntry e) async {
    setState(() => _busy.add(e.clientTransactionId));
    try {
      await ref.read(receiptOutboxProvider).send(e.clientTransactionId);
    } finally {
      if (mounted) setState(() => _busy.remove(e.clientTransactionId));
      widget.onChanged();
    }
  }

  Future<void> _discard(OutboxEntry e) async {
    await ref.read(receiptOutboxProvider).discardRejected(e.clientTransactionId);
    widget.onChanged();
  }

  @override
  Widget build(BuildContext context) {
    final items = ref.watch(unconfirmedReceiptsProvider).valueOrNull ?? const [];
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
                leading: Icon(
                  e.status == OutboxStatus.rejected ? Icons.error_outline_rounded : Icons.cloud_upload_outlined,
                  color: e.status == OutboxStatus.rejected ? AppColors.danger : AppColors.warning,
                ),
                title: Text('${e.customerName} · ${money(e.summary['amount']?.toString())}'),
                subtitle: Text(
                  e.status == OutboxStatus.rejected
                      ? friendlyMessageFor(e.errorCode, e.errorMessage ?? 'Rejected')
                      : 'Saved ${timestamp(e.clientCreatedAt)}. Retrying never records it twice.',
                  maxLines: 3,
                  overflow: TextOverflow.ellipsis,
                ),
                trailing: e.status == OutboxStatus.rejected
                    ? IconButton(tooltip: 'Remove from this phone', icon: const Icon(Icons.delete_outline_rounded), onPressed: () => _discard(e))
                    : _busy.contains(e.clientTransactionId)
                    ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2))
                    : IconButton(tooltip: 'Retry now', icon: const Icon(Icons.refresh_rounded), onPressed: () => _retry(e)),
              ),
          ],
        ),
      ),
    );
  }
}

class ReceiptRow extends StatelessWidget {
  const ReceiptRow({super.key, required this.receipt});

  final ReceiptSummary receipt;

  @override
  Widget build(BuildContext context) {
    final r = receipt;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 10, horizontal: 14),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(r.receiptNumber, style: Theme.of(context).textTheme.titleSmall),
                const SizedBox(height: 2),
                Text(
                  [if (r.customer?.name != null) r.customer!.name!, businessDate(r.receiptDate)].join('  ·  '),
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
                money(r.totalAmount),
                style: TextStyle(
                  fontWeight: FontWeight.w700,
                  fontFeatures: const [FontFeature.tabularFigures()],
                  decoration: r.status == 'reversed' ? TextDecoration.lineThrough : null,
                ),
              ),
              const SizedBox(height: 4),
              StatusChip(r.status),
            ],
          ),
        ],
      ),
    );
  }
}
