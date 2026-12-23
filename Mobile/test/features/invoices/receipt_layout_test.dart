import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_models.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/printing/receipt_layout.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/printing/receipt_printer.dart';

SalesInvoice _invoice({String status = 'posted'}) => SalesInvoice.fromJson({
  'id': '01J',
  'invoice_number': 'INV/0610-26/27',
  'sale_type': 'credit',
  'status': status,
  'payment_status': 'unpaid',
  'invoice_date': '2026-12-12',
  'due_date': '2026-12-26',
  'customer': {'id': 'c1', 'name': 'Shan St Madowa'},
  'sales_representative': {'id': 'r1', 'name': 'Asanka Lakmal'},
  'gross_total': '16380.00',
  'discount_total': '384.00',
  'tax_total': '0.00',
  'grand_total': '15996.00',
  'amount_paid': '0.00',
  'balance_due': '15996.00',
  'items': [
    {
      'line_number': 1,
      'product_name': 'Murukku Bottle 5/=',
      'quantity': '10.0000',
      'unit_price': '640.00',
      'discount_amount': '384.00',
      'line_total': '6016.00',
    },
    {
      'line_number': 2,
      'product_name': 'Baby Mixture Kg with a very long product name here',
      'quantity': '2.0000',
      'unit_price': '700.00',
      'discount_amount': '0.00',
      'line_total': '1400.00',
    },
  ],
});

void main() {
  test('a part-paid credit invoice prints each payment and the balance', () {
    final invoice = SalesInvoice.fromJson({
      'id': '01J',
      'invoice_number': 'INV/1',
      'sale_type': 'credit',
      'status': 'posted',
      'payment_status': 'partial',
      'grand_total': '1000.00',
      'amount_paid': '700.00',
      'balance_due': '300.00',
      'payments': [
        {'method': 'Cash', 'amount': '200.00'},
        {'method': 'Cheque', 'amount': '500.00', 'reference': '445566', 'cheque_date': '2026-12-20'},
      ],
      'items': <Map<String, dynamic>>[],
    });
    final text = ReceiptLayout().build(invoice, const ReceiptIssuer(name: 'Rasamuthu Food')).join('\n');
    expect(text, contains('Payments'));
    expect(text, contains('200.00'));
    expect(text, contains('Cheque No 445566 dated 20/12/2026'));
    expect(text, contains('300.00'));
  });

  test('returned goods are listed even when the invoice itself was not credited', () {
    final invoice = SalesInvoice.fromJson({
      'invoice_number': 'INV/2',
      'sale_type': 'cash',
      'status': 'posted',
      'grand_total': '1000.00',
      'amount_credited': '0.00',
      'returns': [
        {'product_name': 'Murukku', 'quantity': '2.0000', 'unit_price': '100.00', 'line_total': '200.00'},
      ],
      'items': <Map<String, dynamic>>[],
    });
    final text = ReceiptLayout().build(invoice, const ReceiptIssuer(name: 'Rasamuthu Food')).join('\n');
    expect(text, contains('RETURNED ITEMS'));
    expect(text, contains('1. Murukku'));
    expect(text, contains('2 x 100.00'));
    expect(text, contains('-200.00'));
    expect(text, contains('800.00'));
  });

  const issuer = ReceiptIssuer(name: 'Rasamuthu Food', address: 'Kotaweharagala, Wellawaya', phone: '0771234567');

  test('every line fits its print width', () {
    final layout = ReceiptLayout();
    final lines = layout.build(_invoice(), issuer, printedAt: DateTime(2026, 12, 13, 9, 5));
    for (final l in lines) {
      final wide = l.style == ReceiptStyle.title || l.style == ReceiptStyle.big;
      expect(l.text.length, lessThanOrEqualTo(wide ? 23 : 46), reason: l.text);
    }
    final text = lines.join('\n');
    expect(text, contains('CREDIT INVOICE'));
    expect(text, contains('Shan St Madowa'));
    expect(text, contains('6,016.00'));
    expect(text, contains('-384.00'));
    expect(text, contains('15,996.00'));
    expect(text, contains('Items: 2'));
    expect(text, contains('Qty: 12'));
    expect(text, isNot(contains('DRAFT')));
  });

  test('only the final amount owed is printed large', () {
    final invoice = SalesInvoice.fromJson({
      'invoice_number': 'INV-REP-001-2026-000044',
      'sale_type': 'credit',
      'status': 'posted',
      'invoice_date': '2026-12-22',
      'due_date': '2027-01-21',
      'customer': {'name': 'Methsiri St Kongasella'},
      'gross_total': '10920.00',
      'discount_total': '520.00',
      'grand_total': '10400.00',
      'amount_paid': '0.00',
      'balance_due': '9916.00',
      'items': [
        {'line_number': 1, 'product_name': 'Mal Murukku L', 'quantity': '5.0000', 'unit_price': '1280.00', 'discount_amount': '400.00', 'line_total': '6000.00'},
        {'line_number': 2, 'product_name': 'Masala Peanuts 1 Kg', 'quantity': '2.0000', 'unit_price': '1300.00', 'discount_amount': '0.00', 'line_total': '2600.00'},
      ],
      'returns': [
        {'product_name': 'Masala Peanuts 1 Kg', 'quantity': '0.2200', 'unit_price': '1300.00', 'line_total': '286.00'},
        {'product_name': 'Savory Bite (KG)', 'quantity': '0.2000', 'unit_price': '990.00', 'line_total': '198.00'},
      ],
    });
    final lines = ReceiptLayout().build(invoice, issuer, printedAt: DateTime(2026, 12, 22, 12, 2));
    final big = lines.where((l) => l.style == ReceiptStyle.big).toList();
    expect(big, hasLength(1));
    expect(big.single.text, startsWith('BALANCE'));
    expect(big.single.text, endsWith('9,916.00'));
    for (final l in lines) {
      final wide = l.style == ReceiptStyle.title || l.style == ReceiptStyle.big;
      expect(l.text.length, lessThanOrEqualTo(wide ? 23 : 46), reason: l.text);
    }
    final text = lines.join('\n');
    expect(text, contains(RegExp(r'Returns \.+ -484\.00')));
    expect(text, contains(RegExp(r'NET \.+ 9,916\.00')));
    expect(text, contains(RegExp(r'TOTAL \.+ 10,400\.00')));
  });

  test('a cash invoice without returns prints its total large', () {
    final invoice = SalesInvoice.fromJson({
      'invoice_number': 'INV/3',
      'sale_type': 'cash',
      'status': 'posted',
      'grand_total': '1000.00',
      'items': <Map<String, dynamic>>[],
    });
    final big = ReceiptLayout().build(invoice, issuer).where((l) => l.style == ReceiptStyle.big).toList();
    expect(big.single.text, startsWith('TOTAL'));
  });

  test('draft receipts are marked', () {
    final text = ReceiptLayout().build(_invoice(status: 'draft'), issuer).join('\n');
    expect(text, contains('DRAFT - NOT POSTED'));
    expect(text, isNot(contains('Balance Due')));
  });

  test('wrap splits on words and long words', () {
    expect(ReceiptLayout.wrap('aaa bbb ccc', 7), ['aaa bbb', 'ccc']);
    expect(ReceiptLayout.wrap('abcdefghij', 4), ['abcd', 'efgh', 'ij']);
  });

  test('encodes to ESC/POS bytes', () async {
    TestWidgetsFlutterBinding.ensureInitialized();
    final bytes = await ReceiptPrinter.encode(ReceiptLayout().build(_invoice(), issuer));
    expect(bytes, isNotEmpty);
    expect(bytes.take(2), [0x1B, 0x40]);
  });
}
