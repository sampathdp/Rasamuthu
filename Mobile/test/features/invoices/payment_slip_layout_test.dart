import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/features/collections/data/collection_models.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/printing/payment_slip_layout.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/printing/receipt_layout.dart';

CustomerReceipt _receipt({String status = 'posted', String unallocated = '0.00'}) => CustomerReceipt.fromJson({
  'id': '01R',
  'receipt_number': 'RCT/0042-26/27',
  'receipt_date': '2026-12-14',
  'status': status,
  'customer': {'id': 'c1', 'code': 'C001', 'name': 'Shan St Madowa'},
  'sales_representative': {'id': 'r1', 'code': 'R01', 'name': 'Asanka Lakmal'},
  'total_amount': '15996.00',
  'allocated_amount': '15996.00',
  'unallocated_amount': unallocated,
  'posted_at': '2026-12-14T04:05:00Z',
  'payments': [
    {
      'amount': '15996.00',
      'reference': null,
      'payment_method': {'id': 'CASH', 'name': 'Cash'},
      'cash_bank_account': {'id': 'a1', 'code': 'FLT-R01', 'name': 'Asanka float'},
    },
  ],
  'allocations': [
    {'sales_invoice_id': '01J', 'invoice_number': 'INV/0610-26/27', 'invoice_date': '2026-12-14', 'amount': '15996.00'},
  ],
});

void main() {
  const issuer = ReceiptIssuer(name: 'Rasamuthu Food', address: 'Kotaweharagala, Wellawaya', phone: '0771234567');

  test('the payment slip shows the receipt, payment and settled invoice within the print width', () {
    final lines = PaymentSlipLayout().build(_receipt(), issuer, printedAt: DateTime(2026, 12, 14, 9, 5));
    for (final l in lines) {
      final wide = l.style == ReceiptStyle.title || l.style == ReceiptStyle.big;
      expect(l.text.length, lessThanOrEqualTo(wide ? 24 : 48), reason: l.text);
    }
    final text = lines.join('\n');
    expect(text, contains('PAYMENT RECEIPT'));
    expect(text, contains('RCT/0042-26/27'));
    expect(text, contains('Shan St Madowa'));
    expect(text, contains('Asanka Lakmal'));
    expect(text, contains('Cash'));
    expect(text, contains('INV/0610-26/27'));
    expect(text, contains('15,996.00'));
    expect(text, isNot(contains('On account')));
    expect(text, isNot(contains('REVERSED')));
  });

  test('a reversed receipt and money left on account are marked', () {
    final text = PaymentSlipLayout().build(_receipt(status: 'reversed', unallocated: '500.00'), issuer).join('\n');
    expect(text, contains('REVERSED'));
    expect(text, contains('On account'));
    expect(text, contains('500.00'));
  });
}
