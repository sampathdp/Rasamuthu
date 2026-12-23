import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/utils/decimal.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/collections/data/collection_models.dart';
import 'package:rasamuthu_erp_mobile/features/collections/data/collection_repository.dart';
import 'package:rasamuthu_erp_mobile/features/dashboard/application/dashboard_providers.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_models.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_outbox.dart';

import '../support/fake_api.dart';

SalesInvoice _invoice(String id, String number, String date, String balance) =>
    SalesInvoice.fromJson({...invoiceJson(id: id, number: number), 'invoice_date': date, 'balance_due': balance});

const _cash = PaymentMethod(code: 'CASH', name: 'Cash', methodType: 'cash');
const _cheque = PaymentMethod(code: 'CHEQUE', name: 'Cheque', methodType: 'cheque', requiresReference: true);
const _transfer = PaymentMethod(code: 'BANK_TRANSFER', name: 'Bank transfer', methodType: 'bank_transfer', requiresReference: true);

const _accounts = [
  CollectionAccount(id: 'BRANCH', code: 'CB1010', name: 'Branch cash', kind: 'cash'),
  CollectionAccount(id: 'OWN', code: 'FLOAT-R1', name: 'My float', kind: 'cash', isOwnFloat: true),
  CollectionAccount(id: 'OTHER', code: 'FLOAT-R2', name: 'Other float', kind: 'cash'),
  CollectionAccount(id: 'BANK', code: 'BOC', name: 'BOC current', kind: 'bank'),
];

ProviderContainer _rep(FakeApi api) {
  final c = makeContainer(api);
  c.read(sessionProvider.notifier).state = SessionState(status: SessionStatus.authenticated, permissions: repPermissions.toSet());
  return c;
}

void main() {
  test('a collection settles the oldest invoices first and leaves the rest as credit', () {
    final invoices = [
      _invoice('B', 'INV-2', '2026-12-05', '300.00'),
      _invoice('A', 'INV-1', '2026-12-01', '500.00'),
      _invoice('C', 'INV-3', '2026-12-05', '0.00'),
      _invoice('D', 'INV-4', '2026-12-09', '1000.00'),
    ];

    final partial = allocateOldestFirst(Dec.parse('650'), invoices);
    expect(partial.map((a) => a.invoice.id), ['A', 'B']);
    expect(partial.map((a) => a.amount.toFixed(2)), ['500.00', '150.00']);

    final over = allocateOldestFirst(Dec.parse('2000'), invoices);
    expect(over.map((a) => a.invoice.id), ['A', 'B', 'D']);
    expect(over.map((a) => a.amount.toFixed(2)), ['500.00', '300.00', '1000.00']);
  });

  test('cash and cheques go only into the own float, transfers only into a bank (BD-12)', () {
    expect(accountsFor(_cash, _accounts).map((a) => a.id), ['OWN']);
    expect(accountsFor(_cheque, _accounts).map((a) => a.id), ['OWN']);
    expect(accountsFor(_transfer, _accounts).map((a) => a.id), ['BANK']);
    expect(accountsFor(_cash, _accounts.where((a) => !a.isOwnFloat).toList()), isEmpty);
  });

  test('the sync payload carries the method code, account id, two-decimal amounts and allocations', () {
    final invoice = _invoice('01JINV00000000000000000001', 'INV-1', '2026-12-01', '500.00');
    final payload = buildReceiptPayload(
      customerId: '01JCUST0000000000000000001',
      receiptDate: '2026-12-13',
      method: _cheque,
      account: _accounts[1],
      amount: Dec.parse('500'),
      reference: ' 004512 ',
      notes: '  ',
      allocations: allocateOldestFirst(Dec.parse('500'), [invoice]),
    );

    expect(payload, {
      'customer_id': '01JCUST0000000000000000001',
      'receipt_date': '2026-12-13',
      'payments': [
        {'payment_method_code': 'CHEQUE', 'cash_bank_account_id': 'OWN', 'amount': '500.00', 'reference': '004512'},
      ],
      'allocations': [
        {'invoice': '01JINV00000000000000000001', 'amount': '500.00'},
      ],
    });
  });

  test('collections are sent as customer_receipt and kept apart from unconfirmed invoices', () async {
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (r) {
      final item = (r.json['items'] as List).single as Map;
      return FakeReply(200, {
        'data': {
          'batch_id': 'b',
          'status': 'completed',
          'results': [
            {'client_transaction_id': item['client_transaction_id'], 'status': 'failed', 'error_code': 'SERVER_ERROR'},
          ],
        },
      });
    });
    final c = _rep(api);
    final receipts = c.read(receiptOutboxProvider);

    final entry = await receipts.enqueue(payload: {'customer_id': 'x'}, summary: {'customer_name': 'Lanka Stores', 'amount': '500.00'});
    final outcome = await receipts.send(entry.clientTransactionId);

    final item = (api.calls('POST', 'mobile/sync').single.json['items'] as List).single as Map;
    expect(item['type'], 'customer_receipt');
    expect(outcome.unconfirmed, isTrue);
    expect(outcome.entry.errorMessage, isNotNull);
    expect(await receipts.unconfirmed(), hasLength(1));
    expect(await c.read(invoiceOutboxProvider).unconfirmed(), isEmpty);
  });

  test('the dashboard outstanding is the ledger figure and loads again after a confirmed collection', () async {
    final api = FakeApi();
    var owed = '1500.00';
    api.on('GET', 'master-data/customers/outstanding-summary', (_) => FakeReply(200, {
          'data': {'outstanding_balance': owed, 'customer_count': 2},
        }));
    api.on('POST', 'mobile/sync', (r) {
      final item = (r.json['items'] as List).single as Map;
      owed = '1000.00';
      return FakeReply(200, {
        'data': {
          'batch_id': 'b',
          'status': 'completed',
          'results': [
            {'client_transaction_id': item['client_transaction_id'], 'status': 'processed', 'server_reference': 'RCP-1'},
          ],
        },
      });
    });
    final c = _rep(api);
    c.listen(outstandingProvider, (_, _) {});
    final before = await c.read(outstandingProvider.future);
    expect(before.total.toFixed(2), '1500.00');
    expect(before.customerCount, 2);

    final receipts = c.read(receiptOutboxProvider);
    final entry = await receipts.enqueue(payload: {'customer_id': 'x'}, summary: {'amount': '500.00'});
    expect((await receipts.send(entry.clientTransactionId)).confirmed, isTrue);

    expect((await c.read(outstandingProvider.future)).total.toFixed(2), '1000.00');
  });

  test("today's collections add up the posted receipts the server returns", () async {
    final api = FakeApi();
    api.on('GET', 'collections/receipts', (r) {
      expect(r.query['status'], 'posted');
      expect(r.query['date_from'], r.query['date_to']);
      return FakeReply(200, page([
        {'id': '1', 'receipt_number': 'RCP-1', 'status': 'posted', 'total_amount': '1500.00'},
        {'id': '2', 'receipt_number': 'RCP-2', 'status': 'posted', 'total_amount': '250.50'},
      ]));
    });
    final c = _rep(api);
    c.listen(todayCollectionsProvider, (_, _) {});

    final today = await c.read(todayCollectionsProvider.future);
    expect(today.total.toFixed(2), '1750.50');
    expect(today.count, 2);
  });
}
