import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../data/invoice_models.dart';
import 'receipt_layout.dart';
import 'receipt_printer.dart';

/// Prints [invoice] on the saved Bluetooth printer, asking for one first when none is saved
/// (or always when [choosePrinter] is set).
Future<void> printInvoiceReceipt(BuildContext context, WidgetRef ref, SalesInvoice invoice, {bool choosePrinter = false}) async {
  final printer = ref.read(receiptPrinterProvider);
  final messenger = ScaffoldMessenger.of(context);
  void say(String text, {SnackBarAction? action}) {
    messenger
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(content: Text(text), action: action));
  }

  try {
    var target = choosePrinter ? null : await printer.savedPrinter();
    if (target == null) {
      final paired = await printer.pairedPrinters();
      if (!context.mounted) return;
      target = await _pickPrinter(context, paired);
      if (target == null) return;
      await printer.savePrinter(target);
    }
    say('Printing on ${target.name}...');
    final issuer = await ref.read(receiptIssuerProvider.future);
    await printer.print(target, ReceiptLayout().build(invoice, issuer));
    say('Receipt printed on ${target.name}.');
  } catch (e) {
    if (!context.mounted) return;
    say(
      e is PrinterException ? e.message : 'Printing failed: $e',
      action: SnackBarAction(label: 'Change printer', onPressed: () => printInvoiceReceipt(context, ref, invoice, choosePrinter: true)),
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
