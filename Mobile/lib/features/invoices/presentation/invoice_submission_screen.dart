import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/sync/sync_coordinator.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../data/invoice_models.dart';
import '../data/invoice_outbox.dart';
import '../data/invoice_repository.dart';
import '../printing/print_receipt_action.dart';
import '../printing/provisional_invoice.dart';
import 'invoice_detail_screen.dart';

final _outboxEntryProvider = FutureProvider.autoDispose.family<OutboxEntry?, String>((ref, id) => ref.watch(invoiceOutboxProvider).find(id));

/// Result of a submission, and the place to retry an unconfirmed invoice.
class InvoiceSubmissionScreen extends ConsumerStatefulWidget {
  const InvoiceSubmissionScreen({super.key, required this.clientTransactionId});

  final String clientTransactionId;

  @override
  ConsumerState<InvoiceSubmissionScreen> createState() => _InvoiceSubmissionScreenState();
}

class _InvoiceSubmissionScreenState extends ConsumerState<InvoiceSubmissionScreen> {
  bool _busy = false;

  Future<void> _retry() async {
    setState(() => _busy = true);
    try {
      await ref.read(invoiceOutboxProvider).send(widget.clientTransactionId);
    } finally {
      ref.invalidate(_outboxEntryProvider(widget.clientTransactionId));
      ref.invalidate(unconfirmedInvoicesProvider);
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _discard() async {
    await ref.read(invoiceOutboxProvider).discardRejected(widget.clientTransactionId);
    ref.invalidate(unconfirmedInvoicesProvider);
    if (mounted) context.pop();
  }

  @override
  Widget build(BuildContext context) {
    final entry = ref.watch(_outboxEntryProvider(widget.clientTransactionId));
    // An automatic sync (reconnect, timer) may confirm this invoice while it is on screen.
    ref.listen(syncCoordinatorProvider.select((s) => s.running), (prev, next) {
      if (prev == true && !next) ref.invalidate(_outboxEntryProvider(widget.clientTransactionId));
    });
    return Scaffold(
      appBar: AppBar(title: const Text('Invoice submission')),
      body: entry.when(
        loading: () => const LoadingView(),
        error: (e, _) => ErrorView(error: e),
        data: (e) {
          if (e == null) {
            return const EmptyView(title: 'Not found', message: 'This submission is no longer stored on the device.');
          }
          return ListView(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 32),
            children: switch (e.status) {
              OutboxStatus.synced => [
                Notice(
                  tone: NoticeTone.success,
                  title: 'Invoice ${e.serverReference ?? ''} posted',
                  message: 'The server confirmed and posted this invoice. Figures below are the server\'s.',
                ),
                const SizedBox(height: 12),
                if (e.serverId != null)
                  _ServerInvoice(id: e.serverId!)
                else if (e.serverReference != null)
                  _ServerInvoiceByNumber(number: e.serverReference!)
                else
                  const Notice(message: 'The server did not return the invoice id.'),
              ],
              OutboxStatus.pending => [
                Notice(
                  tone: NoticeTone.warning,
                  title: 'Not confirmed yet',
                  message:
                      'The invoice is saved on this phone but the server has not confirmed it'
                      '${e.errorMessage != null ? ':\n${e.errorMessage}' : '.'}\n\n'
                      'Retrying is safe: it re-sends the same invoice, and the server will never create it twice. '
                      'It is also sent automatically when the connection returns.'
                      '${provisionalInvoice(e) == null ? '\n\nThe receipt can be printed once the server confirms the invoice, because the invoice number and totals come from the server.' : ''}',
                ),
                const SizedBox(height: 12),
                if (provisionalInvoice(e) case final invoice?) ...[
                  Notice(
                    title: 'Invoice ${invoice.invoiceNumber}',
                    message: 'This number is reserved for you, so the receipt can be printed now. Amounts are from this morning\'s saved prices; the server confirms them when the invoice is sent.',
                  ),
                  const SizedBox(height: 8),
                  FilledButton.icon(
                    onPressed: () => printInvoiceReceipt(context, ref, invoice),
                    icon: const Icon(Icons.print_rounded),
                    label: const Text('Print receipt'),
                  ),
                  Align(
                    alignment: Alignment.centerRight,
                    child: TextButton.icon(
                      onPressed: () => printInvoiceReceipt(context, ref, invoice, choosePrinter: true),
                      icon: const Icon(Icons.settings_bluetooth_rounded, size: 18),
                      label: const Text('Print on another printer'),
                    ),
                  ),
                  const SizedBox(height: 8),
                ],
                _Summary(entry: e),
                const SizedBox(height: 16),
                FilledButton.icon(
                  onPressed: _busy ? null : _retry,
                  icon: _busy
                      ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                      : const Icon(Icons.cloud_upload_outlined),
                  label: Text(_busy ? 'Sending…' : 'Retry now'),
                ),
              ],
              OutboxStatus.rejected => [
                Notice(
                  tone: NoticeTone.danger,
                  title: 'Rejected by the server',
                  message: friendlyMessageFor(e.errorCode, e.errorMessage ?? 'The invoice was not accepted.'),
                ),
                const SizedBox(height: 12),
                _Summary(entry: e),
                const SizedBox(height: 16),
                const Text('Nothing was posted. Correct the problem and create a new invoice.', style: TextStyle(color: AppColors.fgMuted)),
                const SizedBox(height: 12),
                OutlinedButton.icon(onPressed: _discard, icon: const Icon(Icons.delete_outline_rounded), label: const Text('Remove from this phone')),
              ],
            },
          );
        },
      ),
    );
  }
}

class _Summary extends StatelessWidget {
  const _Summary({required this.entry});

  final OutboxEntry entry;

  @override
  Widget build(BuildContext context) => SectionCard(
    title: 'Saved invoice',
    child: Column(
      children: [
        InfoRow('Customer', entry.customerName),
        InfoRow('Warehouse', entry.summary['warehouse']?.toString()),
        InfoRow('Payment type', titleCase(entry.summary['sale_type']?.toString())),
        InfoRow('Lines', entry.summary['line_count']?.toString()),
        InfoRow('Net (preview)', money(entry.summary['net_preview']?.toString())),
        InfoRow('Saved', timestamp(entry.clientCreatedAt)),
        InfoRow('Attempts', '${entry.attempts}'),
        InfoRow('Reference', entry.clientTransactionId),
      ],
    ),
  );
}

class _ServerInvoice extends ConsumerWidget {
  const _ServerInvoice({required this.id});

  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final inv = ref.watch(invoiceProvider(id));
    return inv.when(
      loading: () => const LoadingView(label: 'Loading invoice from server…'),
      error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(invoiceProvider(id))),
      data: (i) => _PrintableInvoice(invoice: i),
    );
  }
}

/// Loads the posted invoice by its number when the acknowledgement had no server id.
class _ServerInvoiceByNumber extends ConsumerWidget {
  const _ServerInvoiceByNumber({required this.number});

  final String number;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final inv = ref.watch(invoiceByNumberProvider(number));
    return inv.when(
      loading: () => const LoadingView(label: 'Loading invoice from server…'),
      error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(invoiceByNumberProvider(number))),
      data: (i) => i == null ? Notice(message: 'Invoice $number is posted. Open it from the invoice list.') : _PrintableInvoice(invoice: i),
    );
  }
}

/// The posted invoice with its print actions. Printing uses the server's figures only, so
/// it is offered once the server has confirmed the invoice.
class _PrintableInvoice extends ConsumerWidget {
  const _PrintableInvoice({required this.invoice});

  final SalesInvoice invoice;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      FilledButton.icon(
        onPressed: () => printInvoiceReceipt(context, ref, invoice),
        icon: const Icon(Icons.print_rounded),
        label: const Text('Print receipt'),
      ),
      if (invoice.saleType == 'cash' && invoice.status == 'posted') ...[
        const SizedBox(height: 8),
        OutlinedButton.icon(
          onPressed: () => printInvoicePaymentSlip(context, ref, invoice),
          icon: const Icon(Icons.receipt_long_rounded),
          label: const Text('Print payment slip'),
        ),
      ],
      Align(
        alignment: Alignment.centerRight,
        child: TextButton.icon(
          onPressed: () => printInvoiceReceipt(context, ref, invoice, choosePrinter: true),
          icon: const Icon(Icons.settings_bluetooth_rounded, size: 18),
          label: const Text('Print on another printer'),
        ),
      ),
      InvoiceDocument(invoice: invoice),
    ],
  );
}
