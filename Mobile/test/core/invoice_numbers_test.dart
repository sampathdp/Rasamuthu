import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/offline/invoice_numbers.dart';
import 'package:rasamuthu_erp_mobile/core/utils/format.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_outbox.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/printing/provisional_invoice.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/printing/receipt_layout.dart';

import '../support/fake_api.dart';

Map<String, dynamic> _block(int start, int end, {String id = 'B1'}) {
  final year = int.parse(todayColombo().substring(0, 4));
  return {'block_id': id, 'prefix': 'INV-REP01', 'year': year, 'padding': 6, 'start_number': start, 'end_number': end};
}

void main() {
  test('numbers come from the server block, one at a time, never repeated', () async {
    final api = FakeApi();
    api.on('POST', 'mobile/invoice-number-blocks', (r) => FakeReply(201, {'data': _block(1, 3)}));
    final c = makeContainer(api);
    final numbers = c.read(invoiceNumbersProvider);

    expect(await numbers.take(), isNull, reason: 'nothing reserved yet');
    expect(await numbers.topUp(), isTrue);
    expect(api.calls('POST', 'mobile/invoice-number-blocks').single.headers['X-Device-Id'], testDevice.identifier);
    expect(api.calls('POST', 'mobile/invoice-number-blocks').single.json['remaining'], 0);

    final year = todayColombo().substring(0, 4);
    expect(await numbers.take(), 'INV-REP01-$year-000001');
    expect(await numbers.take(), 'INV-REP01-$year-000002');
    expect(await numbers.remaining(), 1);
    expect(await numbers.take(), 'INV-REP01-$year-000003');
    expect(await numbers.take(), isNull, reason: 'block exhausted');
  });

  test('a block is not requested while plenty of numbers remain, and the same block is never added twice', () async {
    final api = FakeApi();
    api.on('POST', 'mobile/invoice-number-blocks', (r) => FakeReply(201, {'data': _block(1, 100)}));
    final numbers = makeContainer(api).read(invoiceNumbersProvider);

    expect(await numbers.topUp(), isTrue);
    expect(await numbers.topUp(), isFalse, reason: '100 left is above the low-water mark');
    expect(api.calls('POST', 'mobile/invoice-number-blocks'), hasLength(1));
  });

  test('no connection or a refusal leaves the phone as it was', () async {
    final api = FakeApi()..on('POST', 'mobile/invoice-number-blocks', (_) => const FakeReply.network());
    final numbers = makeContainer(api).read(invoiceNumbersProvider);
    expect(await numbers.topUp(), isFalse);
    expect(await numbers.remaining(), 0);
  });

  test('an unconfirmed invoice can be printed from the data saved with it', () {
    final entry = OutboxEntry(
      clientTransactionId: '01JCLIENT00000000000000001',
      type: 'sales_invoice',
      payloadJson: '{}',
      summary: {
        'receipt': {
          'invoice_number': 'INV-REP01-2026-000007',
          'invoice_date': '2026-12-15',
          'sale_type': 'cash',
          'customer_name': 'Lanka Stores',
          'customer_code': 'C001',
          'representative_name': 'Nimal Perera',
          'gross_total': '1200.00',
          'discount_total': '100.00',
          'grand_total': '1100.00',
          'lines': [
            {'code': 'P001', 'name': 'Coconut Oil 1L', 'quantity': '10.0000', 'unit_price': '120.00', 'discount_amount': '100.00', 'line_total': '1100.00'},
          ],
        },
      },
      clientCreatedAt: '2026-12-15T04:00:00Z',
      status: OutboxStatus.pending,
    );

    final invoice = provisionalInvoice(entry)!;
    expect(invoice.invoiceNumber, 'INV-REP01-2026-000007');
    expect(invoice.items.single.productName, 'Coconut Oil 1L');

    final text = ReceiptLayout().build(invoice, ReceiptIssuer.fallback).map((l) => l.text).join('\n');
    expect(text, contains('INV-REP01-2026-000007'));
    expect(text, contains('Lanka Stores'));
    expect(text, contains('Coconut Oil 1L'));
    expect(text, contains('1,100.00'));
    expect(text, isNot(contains('DRAFT')));
  });

  test('an old entry without a number cannot be printed early', () {
    final entry = OutboxEntry(
      clientTransactionId: 'x',
      type: 'sales_invoice',
      payloadJson: '{}',
      summary: const {'customer_name': 'Old'},
      clientCreatedAt: '2026-12-15T04:00:00Z',
      status: OutboxStatus.pending,
    );
    expect(provisionalInvoice(entry), isNull);
  });
}
