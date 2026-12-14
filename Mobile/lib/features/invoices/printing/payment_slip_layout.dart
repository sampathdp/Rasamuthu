import 'package:intl/intl.dart';

import '../../../core/utils/format.dart';
import '../../collections/data/collection_models.dart';
import 'receipt_layout.dart';

/// Lays out an 80mm payment slip (the customer's proof of payment) for a posted receipt, such
/// as the one the server records when a cash sale is posted. Every figure is the server's.
class PaymentSlipLayout {
  PaymentSlipLayout({this.width = 48});

  final int width;

  int get wideWidth => width ~/ 2;

  List<ReceiptLine> build(CustomerReceipt receipt, ReceiptIssuer issuer, {DateTime? printedAt}) {
    final out = <ReceiptLine>[];
    final r = receipt.summary;

    for (final l in ReceiptLayout.wrap(issuer.name.toUpperCase(), wideWidth)) {
      out.add(ReceiptLine(ReceiptLayout.center(l, wideWidth), ReceiptStyle.title));
    }
    for (final detail in [issuer.address, if (issuer.phone != null) 'Tel: ${issuer.phone}', issuer.email]) {
      if (detail == null || detail.trim().isEmpty) continue;
      for (final l in ReceiptLayout.wrap(detail.trim(), width)) {
        out.add(ReceiptLine(ReceiptLayout.center(l, width)));
      }
    }
    out.add(const ReceiptLine(''));
    out.add(ReceiptLine(ReceiptLayout.center('PAYMENT RECEIPT', width), ReceiptStyle.banner));
    out.add(const ReceiptLine(''));

    out.add(ReceiptLine(ReceiptLayout.pair('Receipt No', receipt.receiptNumber, width), ReceiptStyle.bold));
    out.add(ReceiptLine(ReceiptLayout.pair('Date', _issued(receipt), width)));
    out.addAll(_pairWrapped('Customer', r.customer?.name ?? r.customer?.code ?? '-'));
    if (receipt.salesRepresentative != null) {
      out.addAll(_pairWrapped('Received by', receipt.salesRepresentative!.name ?? receipt.salesRepresentative!.code ?? '-'));
    }

    out.add(ReceiptLine('=' * width));
    for (final p in receipt.payments) {
      out.add(ReceiptLine(ReceiptLayout.pair(p.methodName ?? 'Payment', _amt(p.amount), width)));
      if (p.reference != null && p.reference!.trim().isNotEmpty) {
        out.addAll(_pairWrapped('  Ref', p.reference!.trim()));
      }
    }
    out.add(ReceiptLine('=' * width));
    out.add(ReceiptLine(ReceiptLayout.pair('PAID', _amt(r.totalAmount), wideWidth), ReceiptStyle.big));
    out.add(ReceiptLine('=' * width));

    if (receipt.allocations.isNotEmpty) {
      out.add(ReceiptLine('Settles', ReceiptStyle.bold));
      for (final a in receipt.allocations) {
        out.add(ReceiptLine(ReceiptLayout.pair(a.invoiceNumber, _amt(a.amount), width)));
      }
    }
    if (_nonZero(r.unallocatedAmount)) {
      out.add(ReceiptLine(ReceiptLayout.pair('On account', _amt(r.unallocatedAmount), width)));
    }
    if (receipt.status != 'posted') {
      out.add(const ReceiptLine(''));
      out.add(ReceiptLine(ReceiptLayout.center(receipt.status.toUpperCase(), width), ReceiptStyle.banner));
    }

    out
      ..add(const ReceiptLine(''))
      ..add(const ReceiptLine(''))
      ..add(const ReceiptLine(''))
      ..add(ReceiptLine(ReceiptLayout.center('.' * 32, width)))
      ..add(ReceiptLine(ReceiptLayout.center('Received by (signature)', width)))
      ..add(const ReceiptLine(''))
      ..add(ReceiptLine(ReceiptLayout.center('Thank you for your payment', width), ReceiptStyle.bold))
      ..add(ReceiptLine(ReceiptLayout.center('Printed ${DateFormat('dd/MM/yyyy HH:mm').format(printedAt ?? DateTime.now())}', width)));
    return out;
  }

  List<ReceiptLine> _pairWrapped(String label, String value) {
    final room = width - label.length - 1;
    final parts = ReceiptLayout.wrap(value, room);
    return [ReceiptLine(ReceiptLayout.pair(label, parts.first, width)), for (final p in parts.skip(1)) ReceiptLine(p.padLeft(width))];
  }

  static String _amt(String? v) => money(v, withCurrency: false);

  static bool _nonZero(String? v) => v != null && RegExp(r'[1-9]').hasMatch(v);

  static String _issued(CustomerReceipt receipt) {
    final posted = receipt.postedAt == null ? null : DateTime.tryParse(receipt.postedAt!);
    if (posted != null) return DateFormat('dd/MM/yyyy HH:mm').format(posted.toLocal());
    final d = receipt.summary.receiptDate == null ? null : DateTime.tryParse(receipt.summary.receiptDate!);
    return d == null ? '-' : DateFormat('dd/MM/yyyy').format(d);
  }
}
