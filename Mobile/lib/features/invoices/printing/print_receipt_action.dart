import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/errors/api_exception.dart';
import '../../collections/data/collection_models.dart';
import '../../collections/data/collection_repository.dart';
import '../data/invoice_models.dart';
import 'payment_slip_layout.dart';
import 'receipt_layout.dart';
import 'receipt_preview_screen.dart';
import 'receipt_printer.dart';

/// Previews [invoice], then prints it on the saved Bluetooth printer, asking for one first when
/// none is saved (or always when [choosePrinter] is set).
Future<void> printInvoiceReceipt(BuildContext context, WidgetRef ref, SalesInvoice invoice, {bool choosePrinter = false}) => _printDocument(
  context,
  ref,
  noun: 'Receipt',
  choosePrinter: choosePrinter,
  layout: (issuer) async => ReceiptLayout().build(invoice, issuerFor(invoice, issuer)),
  retry: () => printInvoiceReceipt(context, ref, invoice, choosePrinter: true),
);

/// Prints the payment slip of [receipt]: the customer's proof that the money was received.
Future<void> printPaymentSlip(BuildContext context, WidgetRef ref, CustomerReceipt receipt, {bool choosePrinter = false}) => _printDocument(
  context,
  ref,
  noun: 'Payment slip',
  choosePrinter: choosePrinter,
  layout: (issuer) async => PaymentSlipLayout().build(receipt, issuer),
  retry: () => printPaymentSlip(context, ref, receipt, choosePrinter: true),
);

/// Prints the payment slip of the receipt that paid [invoice]. The server records that receipt
/// when it posts a cash sale, so the slip is available as soon as the invoice is confirmed.
Future<void> printInvoicePaymentSlip(BuildContext context, WidgetRef ref, SalesInvoice invoice, {bool choosePrinter = false}) => _printDocument(
  context,
  ref,
  noun: 'Payment slip',
  choosePrinter: choosePrinter,
  layout: (issuer) async {
    final receipt = await ref.read(collectionRepositoryProvider).paidReceiptFor(invoice.id);
    if (receipt == null) {
      throw PrinterException('No payment is recorded for ${invoice.invoiceNumber}, so there is no payment slip to print.');
    }
    return PaymentSlipLayout().build(receipt, issuer);
  },
  retry: () => printInvoicePaymentSlip(context, ref, invoice, choosePrinter: true),
);

/// Prints the payment slip of the receipt with [receiptId], loading it from the server first.
Future<void> printPaymentSlipById(BuildContext context, WidgetRef ref, String receiptId, {bool choosePrinter = false}) => _printDocument(
  context,
  ref,
  noun: 'Payment slip',
  choosePrinter: choosePrinter,
  layout: (issuer) async => PaymentSlipLayout().build(await ref.read(collectionRepositoryProvider).get(receiptId), issuer),
  retry: () => printPaymentSlipById(context, ref, receiptId, choosePrinter: true),
);

Future<void> _printDocument(
  BuildContext context,
  WidgetRef ref, {
  required String noun,
  required bool choosePrinter,
  required Future<List<ReceiptLine>> Function(ReceiptIssuer issuer) layout,
  required VoidCallback retry,
}) async {
  final printer = ref.read(receiptPrinterProvider);
  final messenger = ScaffoldMessenger.of(context);
  void say(String text, {SnackBarAction? action}) {
    messenger
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(content: Text(text), action: action));
  }

  try {
    final lines = await layout(await ref.read(receiptIssuerProvider.future));
    if (!context.mounted) return;
    if (!await showReceiptPreview(context, title: '$noun preview', lines: lines) || !context.mounted) return;
    var target = choosePrinter ? null : await printer.savedPrinter();
    if (target == null) {
      final paired = await printer.pairedPrinters();
      if (!context.mounted) return;
      target = await _pickPrinter(context, paired);
      if (target == null) return;
      await printer.savePrinter(target);
    }
    say('Printing on ${target.name}...');
    await printer.print(target, lines);
    say('$noun printed on ${target.name}.');
  } catch (e) {
    if (!context.mounted) return;
    say(
      e is PrinterException ? e.message : 'Printing failed: ${e is ApiException ? e.message : e}',
      action: SnackBarAction(label: 'Change printer', onPressed: retry),
    );
  }
}

Future<PairedPrinter?> _pickPrinter(BuildContext context, List<PairedPrinter> paired) {
  return showModalBottomSheet<PairedPrinter>(
    context: context,
    showDragHandle: true,
    builder: (context) => SafeArea(
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const Padding(
            padding: EdgeInsets.fromLTRB(20, 0, 20, 4),
            child: Text('Choose receipt printer', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w600)),
          ),
          const Padding(
            padding: EdgeInsets.fromLTRB(20, 0, 20, 8),
            child: Text('Pair the 80mm printer in the phone\'s Bluetooth settings first. It is remembered for next time.'),
          ),
          if (paired.isEmpty) const Padding(padding: EdgeInsets.all(20), child: Text('No paired Bluetooth devices found.')),
          Flexible(
            child: ListView(
              shrinkWrap: true,
              children: [
                for (final p in paired)
                  ListTile(
                    leading: const Icon(Icons.print_rounded),
                    title: Text(p.name),
                    subtitle: Text(p.address),
                    onTap: () => Navigator.of(context).pop(p),
                  ),
              ],
            ),
          ),
          const SizedBox(height: 8),
        ],
      ),
    ),
  );
}
