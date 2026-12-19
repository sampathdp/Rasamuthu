import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../data/invoice_models.dart';
import '../data/invoice_repository.dart';
import '../printing/print_receipt_action.dart';

/// Server invoice shown as a clean document preview. Every figure is the server's.
class InvoiceDetailScreen extends ConsumerWidget {
  const InvoiceDetailScreen({super.key, required this.invoiceId});

  final String invoiceId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final invoice = ref.watch(invoiceProvider(invoiceId));
    return Scaffold(
      appBar: AppBar(
        title: const Text('Invoice'),
        actions: [
          if (invoice.valueOrNull != null) ...[
            IconButton(
              tooltip: 'Print receipt',
              icon: const Icon(Icons.print_rounded),
              onPressed: () => printInvoiceReceipt(context, ref, invoice.value!),
            ),
            IconButton(
              tooltip: 'Copy as text',
              icon: const Icon(Icons.copy_all_rounded),
              onPressed: () async {
                await Clipboard.setData(ClipboardData(text: invoiceAsText(invoice.value!)));
                if (context.mounted) {
                  ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Invoice copied. Paste it into any app to share.')));
                }
              },
            ),
            PopupMenuButton<String>(
              onSelected: (choice) => choice == 'slip'
                  ? printInvoicePaymentSlip(context, ref, invoice.value!)
                  : printInvoiceReceipt(context, ref, invoice.value!, choosePrinter: true),
              itemBuilder: (_) => [
                if (invoice.value!.status == 'posted' && Dec0.nonZero(invoice.value!.amountPaid))
                  const PopupMenuItem(value: 'slip', child: Text('Print payment slip')),
                const PopupMenuItem(value: 'printer', child: Text('Print on another printer')),
              ],
            ),
          ],
        ],
      ),
      body: invoice.when(
        loading: () => const LoadingView(),
        error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(invoiceProvider(invoiceId))),
        data: (inv) => RefreshIndicator(
          onRefresh: () async => ref.invalidate(invoiceProvider(invoiceId)),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 32),
            children: [
              InvoiceDocument(invoice: inv),
              if (inv.status == 'posted' && Dec0.nonZero(inv.balanceDue) && ref.watch(sessionProvider.select((s) => s.can(Perm.receiptsCreate))))
                Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: FilledButton.icon(
                    onPressed: () => context.push('/collections/new', extra: inv),
                    icon: const Icon(Icons.payments_outlined),
                    label: const Text('Record payment'),
                  ),
                ),
              if (inv.status == 'posted' && ref.watch(sessionProvider.select((s) => s.can(Perm.returnsCreate))))
                Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: OutlinedButton.icon(
                    onPressed: () => context.push('/invoices/${inv.id}/return'),
                    icon: const Icon(Icons.assignment_return_rounded),
                    label: const Text('Return goods'),
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}

class InvoiceDocument extends StatelessWidget {
  const InvoiceDocument({super.key, required this.invoice});

  final SalesInvoice invoice;

  @override
  Widget build(BuildContext context) {
    final inv = invoice;
    final t = Theme.of(context).textTheme;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(18),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('SALES INVOICE', style: t.labelSmall?.copyWith(color: AppColors.fgMuted, letterSpacing: 1.2)),
                      const SizedBox(height: 4),
                      Text(inv.invoiceNumber, style: t.titleLarge),
                    ],
                  ),
                ),
                Column(
                  crossAxisAlignment: CrossAxisAlignment.end,
                  children: [StatusChip(inv.status), const SizedBox(height: 6), if (inv.status == 'posted') StatusChip(inv.paymentStatus)],
                ),
              ],
            ),
            const SizedBox(height: 14),
            const Divider(),
            const SizedBox(height: 8),
            InfoRow('Customer', inv.customer?.label),
            InfoRow('Invoice date', businessDate(inv.invoiceDate)),
            InfoRow('Due date', businessDate(inv.dueDate)),
            InfoRow('Payment type', titleCase(inv.saleType)),
            InfoRow('Warehouse', inv.warehouse?.label),
            if (inv.salesRepresentative != null) InfoRow('Representative', inv.salesRepresentative!.label),
            if (inv.postedAt != null) InfoRow('Posted', timestamp(inv.postedAt)),
            const SizedBox(height: 10),
            const Divider(),
            const SizedBox(height: 8),
            for (final l in inv.items) _LineView(line: l),
            const Divider(),
            const SizedBox(height: 8),
            InfoRow('Gross', money(inv.grossTotal)),
            InfoRow('Discounts', money(inv.discountTotal)),
            InfoRow('Net', money(inv.netTotal)),
            InfoRow('Tax', money(inv.taxTotal)),
            InfoRow('Total', money(inv.grandTotal), emphasize: true),
            if (inv.pricesIncludeTax)
              const Padding(
                padding: EdgeInsets.only(top: 2),
                child: Text('Prices include tax.', style: TextStyle(color: AppColors.fgSubtle, fontSize: 12)),
              ),
            if (inv.returns.isNotEmpty) ...[
              const Divider(),
              Text('RETURNED ITEMS', style: t.labelSmall?.copyWith(color: AppColors.fgMuted, letterSpacing: 1.2)),
              const SizedBox(height: 8),
              for (final r in inv.returns) _LineView(line: r),
            ],
            const SizedBox(height: 8),
            for (final p in inv.payments)
              InfoRow([p.method, if (p.reference != null && p.reference!.isNotEmpty) p.reference!].join(' · '), money(p.amount)),
            InfoRow('Paid', money(inv.amountPaid)),
            if (Dec0.nonZero(inv.amountCredited)) InfoRow('Credited', money(inv.amountCredited)),
            InfoRow('Balance due', money(inv.balanceDue), valueColor: Dec0.nonZero(inv.balanceDue) ? AppColors.danger : AppColors.success),
            if (inv.notes != null && inv.notes!.isNotEmpty) ...[
              const SizedBox(height: 8),
              Text('Notes: ${inv.notes}', style: const TextStyle(color: AppColors.fgMuted)),
            ],
          ],
        ),
      ),
    );
  }
}

class _LineView extends StatelessWidget {
  const _LineView({required this.line});

  final InvoiceLine line;

  @override
  Widget build(BuildContext context) {
    final l = line;
    final taxText = l.taxes.map((t) => '${quantity(t.rate)}% ${money(t.taxAmount, withCurrency: false)}').join(', ');
    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(l.productName ?? l.productCode ?? 'Item', style: const TextStyle(fontWeight: FontWeight.w600)),
              ),
              Text(money(l.lineTotal, withCurrency: false), style: const TextStyle(fontWeight: FontWeight.w600)),
            ],
          ),
          const SizedBox(height: 2),
          Text(
            '${l.productCode ?? ''} · ${quantity(l.quantity)} × ${money(l.unitPrice, withCurrency: false)}'
            '${Dec0.nonZero(l.discountAmount) ? ' · disc ${money(l.discountAmount, withCurrency: false)}' : ''}'
            '${l.isFreeIssue ? ' · free issue' : ''}',
            style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5),
          ),
          if (taxText.isNotEmpty) Text('Tax: $taxText', style: const TextStyle(color: AppColors.fgSubtle, fontSize: 12)),
        ],
      ),
    );
  }
}

/// Helpers for zero checks on server money strings.
class Dec0 {
  static bool nonZero(String? v) => v != null && RegExp(r'[1-9]').hasMatch(v);
}

/// Plain-text rendering for sharing through the clipboard.
String invoiceAsText(SalesInvoice inv) {
  final b = StringBuffer()
    ..writeln('SALES INVOICE ${inv.invoiceNumber}')
    ..writeln('Customer: ${inv.customer?.label ?? ''}')
    ..writeln('Date: ${businessDate(inv.invoiceDate)}   Due: ${businessDate(inv.dueDate)}')
    ..writeln('Payment: ${titleCase(inv.saleType)}   Status: ${titleCase(inv.status)} / ${titleCase(inv.paymentStatus)}')
    ..writeln('----------------------------------------');
  for (final l in inv.items) {
    b.writeln('${l.productName ?? l.productCode}');
    b.writeln('  ${quantity(l.quantity)} x ${money(l.unitPrice, withCurrency: false)} = ${money(l.lineTotal, withCurrency: false)}');
  }
  if (inv.returns.isNotEmpty) {
    b.writeln('Returned:');
    for (final r in inv.returns) {
      b.writeln('  ${r.productName ?? r.productCode}: ${quantity(r.quantity)} x ${money(r.unitPrice, withCurrency: false)} = -${money(r.lineTotal, withCurrency: false)}');
    }
  }
  b
    ..writeln('----------------------------------------')
    ..writeln('Gross:     ${money(inv.grossTotal)}')
    ..writeln('Discounts: ${money(inv.discountTotal)}')
    ..writeln('Tax:       ${money(inv.taxTotal)}')
    ..writeln('TOTAL:     ${money(inv.grandTotal)}')
    ..writeln('Balance:   ${money(inv.balanceDue)}');
  return b.toString();
}
