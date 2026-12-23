import 'package:intl/intl.dart';

import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../data/invoice_models.dart';

/// Issuer details printed at the top of the receipt.
class ReceiptIssuer {
  const ReceiptIssuer({required this.name, this.address, this.phone, this.email, this.vatNumber});

  static const fallback = ReceiptIssuer(name: 'Rasamuthu Food');

  final String name;
  final String? address;
  final String? phone;
  final String? email;
  final String? vatNumber;
}

enum ReceiptStyle { normal, bold, title, banner, big }

/// One printed line. [text] is already padded to the line width for its style.
class ReceiptLine {
  const ReceiptLine(this.text, [this.style = ReceiptStyle.normal]);

  final String text;
  final ReceiptStyle style;

  @override
  String toString() => text;
}

/// Lays out an 80mm sales invoice receipt as fixed-width text lines.
///
/// 80mm printers print 48 characters a line in font A. Two are kept as a left margin (added by
/// the printer), leaving 46; double-width styles ([ReceiptStyle.title], [ReceiptStyle.big]) hold half. Every figure is the server's.
class ReceiptLayout {
  ReceiptLayout({this.width = 46});

  final int width;

  int get wideWidth => width ~/ 2;

  List<ReceiptLine> build(SalesInvoice inv, ReceiptIssuer issuer, {DateTime? printedAt}) {
    final out = <ReceiptLine>[];
    final credit = inv.saleType == 'credit';

    for (final l in wrap(issuer.name.toUpperCase(), wideWidth)) {
      out.add(ReceiptLine(center(l, wideWidth), ReceiptStyle.title));
    }
    for (final detail in [issuer.address, if (issuer.phone != null) 'Tel: ${issuer.phone}', if (issuer.vatNumber != null) 'VAT No: ${issuer.vatNumber}', issuer.email]) {
      if (detail == null || detail.trim().isEmpty) continue;
      for (final l in wrap(detail.trim(), width)) {
        out.add(ReceiptLine(center(l, width)));
      }
    }
    out.add(const ReceiptLine(''));
    out.add(ReceiptLine(center(credit ? 'CREDIT INVOICE' : 'CASH INVOICE', width), ReceiptStyle.banner));
    out.add(const ReceiptLine(''));

    out.add(ReceiptLine(pair('Invoice No', inv.invoiceNumber, width), ReceiptStyle.bold));
    out.add(ReceiptLine(pair('Date', _issued(inv), width)));
    out.addAll(_pairWrapped('Customer', inv.customer?.name ?? inv.customer?.code ?? '-'));
    if (inv.salesRepresentative != null) {
      out.addAll(_pairWrapped('Sales Rep', inv.salesRepresentative!.name ?? inv.salesRepresentative!.code ?? '-'));
    }
    if (credit) out.add(ReceiptLine(pair('Due Date', _date(inv.dueDate), width)));

    out.add(ReceiptLine('=' * width));
    out.add(ReceiptLine(_itemColumns('QTY', 'PRICE', 'DISC', 'AMOUNT'), ReceiptStyle.bold));
    out.add(ReceiptLine('=' * width));
    for (var i = 0; i < inv.items.length; i++) {
      final l = inv.items[i];
      final name = '${l.lineNumber == 0 ? i + 1 : l.lineNumber}. ${l.productName ?? l.productCode ?? 'Item'}${l.isFreeIssue ? ' (FREE)' : ''}';
      for (final w in wrap(name, width)) {
        out.add(ReceiptLine(w, ReceiptStyle.bold));
      }
      final disc = _nonZero(l.discountAmount) ? _amt(l.discountAmount) : '-';
      out.add(ReceiptLine(_itemColumns(quantity(l.quantity), _amt(l.unitPrice), disc, _amt(l.lineTotal))));
    }
    out.add(ReceiptLine('=' * width));

    var totalQty = Dec.zero;
    for (final l in inv.items) {
      totalQty = totalQty + (Dec.tryParse(l.quantity) ?? Dec.zero);
    }
    out.add(ReceiptLine(pair('Items: ${inv.items.length}', 'Qty: ${quantity(totalQty.toFixed(4))}', width)));
    out.add(ReceiptLine('-' * width));
    out.add(ReceiptLine(leader('Sub Total', _amt(inv.grossTotal), width)));
    if (_nonZero(inv.discountTotal)) out.add(ReceiptLine(leader('Discount', '-${_amt(inv.discountTotal)}', width)));
    if (_nonZero(inv.taxTotal)) {
      out.add(ReceiptLine(leader(inv.pricesIncludeTax ? 'Tax (incl.)' : 'Tax', _amt(inv.taxTotal), width)));
    }

    // A return taken after the invoice was paid credits the customer, not this invoice, so the
    // returned lines are totalled rather than relying on the amount credited.
    var returned = Dec.tryParse(inv.amountCredited) ?? Dec.zero;
    if (inv.returns.isNotEmpty) {
      returned = Dec.zero;
      for (final r in inv.returns) {
        returned = returned + (Dec.tryParse(r.lineTotal) ?? Dec.zero);
      }
    }
    final balanceDue = credit && inv.status == 'posted';
    final hasReturns = returned > Dec.zero;

    // Only the amount the customer finally owes is printed large; earlier totals stay normal size.
    void finalAmount(String label, String value) {
      out.add(ReceiptLine('=' * width));
      out.add(ReceiptLine(pair(label, value, wideWidth), ReceiptStyle.big));
      out.add(ReceiptLine('=' * width));
    }

    out.add(ReceiptLine('-' * width));
    if (!hasReturns && !balanceDue) {
      finalAmount('TOTAL', _amt(inv.grandTotal));
    } else {
      out.add(ReceiptLine(leader('TOTAL', _amt(inv.grandTotal), width), ReceiptStyle.bold));
      out.add(ReceiptLine('-' * width));
    }
    if (inv.returns.isNotEmpty) {
      out.add(const ReceiptLine('RETURNED ITEMS', ReceiptStyle.bold));
      for (var i = 0; i < inv.returns.length; i++) {
        final r = inv.returns[i];
        for (final w in wrap('${i + 1}. ${r.productName ?? r.productCode ?? 'Item'}', width)) {
          out.add(ReceiptLine(w));
        }
        out.add(ReceiptLine(leader('   ${quantity(r.quantity)} x ${_amt(r.unitPrice)}', _amt(r.lineTotal), width)));
      }
      out.add(ReceiptLine('-' * width));
    }
    if (hasReturns) {
      final net = (Dec.tryParse(inv.grandTotal) ?? Dec.zero) - returned;
      final netText = _amt((net > Dec.zero ? net : Dec.zero).toFixed(2));
      out.add(ReceiptLine(leader('Returns', '-${_amt(returned.toFixed(2))}', width)));
      if (balanceDue) {
        out.add(ReceiptLine(leader('NET', netText, width), ReceiptStyle.bold));
      } else {
        finalAmount('NET', netText);
      }
    }
    if (credit && inv.payments.isNotEmpty) {
      out.add(const ReceiptLine('Payments', ReceiptStyle.bold));
      for (final p in inv.payments) {
        out.add(ReceiptLine(leader(p.method, _amt(p.amount), width)));
        final details = [
          if (p.reference != null && p.reference!.isNotEmpty) p.chequeDate != null ? 'Cheque No ${p.reference}' : 'Ref ${p.reference}',
          if (p.chequeDate != null) 'dated ${_date(p.chequeDate)}',
        ].join(' ');
        if (details.isEmpty) continue;
        for (final l in wrap(details, width - 2)) {
          out.add(ReceiptLine('  $l'));
        }
      }
      out.add(ReceiptLine('-' * width));
    }
    if (credit && _nonZero(inv.amountPaid)) out.add(ReceiptLine(leader('Paid', _amt(inv.amountPaid), width)));
    if (balanceDue) finalAmount('BALANCE', _amt(inv.balanceDue));
    if (inv.status != 'posted') {
      out.add(const ReceiptLine(''));
      final mark = inv.status == 'draft' ? 'DRAFT - NOT POSTED' : inv.status.toUpperCase();
      out.add(ReceiptLine(center(mark, width), ReceiptStyle.banner));
    }
    if (inv.notes != null && inv.notes!.trim().isNotEmpty) {
      out.add(const ReceiptLine(''));
      for (final l in wrap('Note: ${inv.notes!.trim()}', width)) {
        out.add(ReceiptLine(l));
      }
    }

    out
      ..add(const ReceiptLine(''))
      ..add(const ReceiptLine(''))
      ..add(const ReceiptLine(''))
      ..add(ReceiptLine(center('.' * 32, width)))
      ..add(ReceiptLine(center('Customer Signature', width)))
      ..add(const ReceiptLine(''))
      ..add(ReceiptLine(center('Thank You! Come Again', width), ReceiptStyle.bold))
      ..add(ReceiptLine(center('Printed ${DateFormat('dd/MM/yyyy HH:mm').format(printedAt ?? DateTime.now())}', width)));
    return out;
  }

  List<ReceiptLine> _pairWrapped(String label, String value) {
    final room = width - label.length - 1;
    final parts = wrap(value, room);
    return [ReceiptLine(pair(label, parts.first, width)), for (final p in parts.skip(1)) ReceiptLine(p.padLeft(width))];
  }

  /// QTY (left, 8) | PRICE (right, 13) | DISC (right, 12) | AMOUNT (right, rest).
  String _itemColumns(String q, String price, String disc, String total) {
    final rest = width - 8 - 13 - 12;
    return _fit(q, 8).padRight(8) + _fit(price, 13).padLeft(13) + _fit(disc, 12).padLeft(12) + _fit(total, rest).padLeft(rest);
  }

  static String _fit(String s, int n) => s.length > n ? s.substring(0, n) : s;

  static String _amt(String? v) => money(v, withCurrency: false);

  static bool _nonZero(String? v) => v != null && RegExp(r'[1-9]').hasMatch(v);

  static String _date(String? ymd) {
    final d = ymd == null ? null : DateTime.tryParse(ymd);
    return d == null ? '-' : DateFormat('dd/MM/yyyy').format(d);
  }

  static String _issued(SalesInvoice inv) {
    final posted = inv.postedAt == null ? null : DateTime.tryParse(inv.postedAt!);
    return posted != null ? DateFormat('dd/MM/yyyy HH:mm').format(posted.toLocal()) : _date(inv.invoiceDate);
  }

  /// "label ........ value" justified to [w]; the value wins if both do not fit.
  static String pair(String label, String value, int w) {
    final gap = w - label.length - value.length;
    if (gap >= 1) return label + ' ' * gap + value;
    final keep = w - value.length - 1;
    return keep > 0 ? '${label.substring(0, keep)} $value' : value.substring(0, w);
  }

  /// Like [pair], with dots between label and value so the eye can follow each amount to its
  /// label even when the paper is held at an angle.
  static String leader(String label, String value, int w) {
    final gap = w - label.length - value.length;
    if (gap < 3) return pair(label, value, w);
    return '$label ${'.' * (gap - 2)} $value';
  }

  static String center(String s, int w) {
    if (s.length >= w) return s.substring(0, w);
    final left = (w - s.length) ~/ 2;
    return (' ' * left + s).padRight(w);
  }

  /// Word wrap to [w] columns, hard-splitting words longer than a line.
  static List<String> wrap(String text, int w) {
    final lines = <String>[];
    var current = '';
    for (var word in text.split(RegExp(r'\s+')).where((x) => x.isNotEmpty)) {
      while (word.length > w) {
        if (current.isNotEmpty) {
          lines.add(current);
          current = '';
        }
        lines.add(word.substring(0, w));
        word = word.substring(w);
      }
      if (current.isEmpty) {
        current = word;
      } else if (current.length + 1 + word.length <= w) {
        current = '$current $word';
      } else {
        lines.add(current);
        current = word;
      }
    }
    if (current.isNotEmpty || lines.isEmpty) lines.add(current);
    return lines;
  }
}
