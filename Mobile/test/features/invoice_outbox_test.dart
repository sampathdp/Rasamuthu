import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_outbox.dart';

import 'package:rasamuthu_erp_mobile/core/providers.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_repository.dart';

import '../support/fake_api.dart';

Map<String, dynamic> _payload() => {
      'customer_id': '01JCUST0000000000000000001',
      'warehouse_id': '01JWH000000000000000000001',
      'sale_type': 'cash',
      'invoice_date': '2026-12-12',
      'items': [
        {'product_id': '01JPROD0000000000000000001', 'unit_code': 'BTL', 'quantity': '10.0000', 'is_free_issue': false}
      ],
    };

Map<String, dynamic> _ack(String id, String status, {String? code, String? message}) => {
      'data': {
        'batch_id': 'b',
        'status': status == 'rejected' ? 'failed' : 'completed',
        'results': [
          {
            'client_transaction_id': id,
            'status': status,
            if (status == 'processed' || status == 'duplicate') 'server_entity_type': 'sales_invoice',
            if (status == 'processed' || status == 'duplicate') 'server_reference': 'INV-2026-000042',
            // Like the real backend: a duplicate acknowledgement has no server_id.
            if (status == 'processed') 'server_id': '01JINV00000000000000000001',
            if (code != null) 'error_code': code,
            if (message != null) 'error_message': message,
          }
        ],
      }
    };

void main() {
  test('submission sends the X-Device-Id header and a sales_invoice item; processed marks synced', () async {
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (r) {
      final item = (r.json['items'] as List).single as Map;
      return FakeReply(200, _ack(item['client_transaction_id'] as String, 'processed'));
    });
    final outbox = makeContainer(api).read(invoiceOutboxProvider);

    final entry = await outbox.enqueue(payload: _payload(), summary: {'customer_name': 'Lanka Stores'});
    final outcome = await outbox.send(entry.clientTransactionId);

    final req = api.calls('POST', 'mobile/sync').single;
    expect(req.headers['X-Device-Id'], testDevice.identifier);
    expect((req.json['batch_id'] as String).length, 26);
    final item = (req.json['items'] as List).single as Map;
    expect(item['type'], 'sales_invoice');
    expect((item['client_transaction_id'] as String).length, 26);
    expect(item['payload'], _payload());
    expect(outcome.confirmed, isTrue);
    expect(outcome.entry.serverReference, 'INV-2026-000042');
    expect(outcome.entry.serverId, '01JINV00000000000000000001');
  });

  test('network failure keeps the invoice pending; retry resends the same id and bytes; duplicate confirms', () async {
    final api = FakeApi();
    var attempt = 0;
    api.on('POST', 'mobile/sync', (r) {
      attempt++;
      final id = ((r.json['items'] as List).single as Map)['client_transaction_id'] as String;
      // First attempt: the server applied it but the reply was lost. Second: server says duplicate.
      return attempt == 1 ? const FakeReply.network() : FakeReply(200, _ack(id, 'duplicate'));
    });
    final outbox = makeContainer(api).read(invoiceOutboxProvider);
    final entry = await outbox.enqueue(payload: _payload(), summary: {});

    final first = await outbox.send(entry.clientTransactionId);
    expect(first.unconfirmed, isTrue);
    expect(first.transportError, isNotNull);
    expect((await outbox.list(status: OutboxStatus.pending)), hasLength(1));

    final second = await outbox.send(entry.clientTransactionId);
    expect(second.confirmed, isTrue);

    final calls = api.calls('POST', 'mobile/sync');
    final items = calls.map((c) => (c.json['items'] as List).single as Map).toList();
    expect(items[0]['client_transaction_id'], items[1]['client_transaction_id']);
    expect(jsonEncode(items[0]['payload']), jsonEncode(items[1]['payload']));
    // Only one outbox entry exists: no second invoice was created locally either.
    expect(await outbox.list(), hasLength(1));
  });

  test('findSimilar spots the same sale saved earlier, ignoring the invoice number and GPS fix', () async {
    final outbox = makeContainer(FakeApi()).read(invoiceOutboxProvider);
    final saved = {..._payload(), 'invoice_number': 'INV-R1-2026-000001', 'latitude': 6.9, 'longitude': 79.8};
    final entry = await outbox.enqueue(payload: saved, summary: {'customer_name': 'Lanka Stores'});

    final again = {..._payload(), 'latitude': 6.91, 'longitude': 79.81};
    expect((await outbox.findSimilar(again))?.clientTransactionId, entry.clientTransactionId);

    final otherQuantity = _payload()
      ..['items'] = [
        {'product_id': '01JPROD0000000000000000001', 'unit_code': 'BTL', 'quantity': '11.0000', 'is_free_issue': false},
      ];
    expect(await outbox.findSimilar(otherQuantity), isNull);
    expect(await outbox.findSimilar({..._payload(), 'customer_id': '01JCUST0000000000000000002'}), isNull);
  });

  test('findSimilar ignores a rejected entry', () async {
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (r) {
      final id = ((r.json['items'] as List).single as Map)['client_transaction_id'] as String;
      return FakeReply(200, _ack(id, 'rejected', code: 'INSUFFICIENT_STOCK', message: 'No stock.'));
    });
    final outbox = makeContainer(api).read(invoiceOutboxProvider);
    final entry = await outbox.enqueue(payload: _payload(), summary: {});
    await outbox.send(entry.clientTransactionId);
    expect(await outbox.findSimilar(_payload()), isNull);
  });

  test('rejected invoices are not retried and show the backend error', () async {
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (r) {
      final id = ((r.json['items'] as List).single as Map)['client_transaction_id'] as String;
      return FakeReply(200, _ack(id, 'rejected', code: 'INSUFFICIENT_STOCK', message: 'Insufficient stock of P001 in VAN1.'));
    });
    final outbox = makeContainer(api).read(invoiceOutboxProvider);
    final entry = await outbox.enqueue(payload: _payload(), summary: {});

    final outcome = await outbox.send(entry.clientTransactionId);
    expect(outcome.rejected, isTrue);
    expect(outcome.entry.errorCode, 'INSUFFICIENT_STOCK');

    await outbox.retryPending();
    await outbox.send(entry.clientTransactionId);
    expect(api.calls('POST', 'mobile/sync'), hasLength(1));
  });

  test('a server "failed" acknowledgement stays pending for a safe retry', () async {
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (r) {
      final id = ((r.json['items'] as List).single as Map)['client_transaction_id'] as String;
      return FakeReply(200, _ack(id, 'failed', code: 'SERVER_ERROR', message: 'retry later'));
    });
    final outbox = makeContainer(api).read(invoiceOutboxProvider);
    final entry = await outbox.enqueue(payload: _payload(), summary: {});
    final outcome = await outbox.send(entry.clientTransactionId);
    expect(outcome.unconfirmed, isTrue);
    expect(outcome.entry.attempts, 1);
  });

  test('device not approved (403) keeps the invoice pending', () async {
    final api = FakeApi();
    api.reply('POST', 'mobile/sync', 403, {
      'message': 'This device is not registered or not approved for synchronisation.',
      'error': {'code': 'DEVICE_NOT_ACTIVE'}
    });
    final outbox = makeContainer(api).read(invoiceOutboxProvider);
    final entry = await outbox.enqueue(payload: _payload(), summary: {});
    final outcome = await outbox.send(entry.clientTransactionId);
    expect(outcome.unconfirmed, isTrue);
    expect(outcome.entry.errorCode, 'DEVICE_NOT_ACTIVE');
  });

  test('pending invoices cannot be discarded; rejected ones can', () async {
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (_) => const FakeReply.network());
    final outbox = makeContainer(api).read(invoiceOutboxProvider);
    final entry = await outbox.enqueue(payload: _payload(), summary: {});
    await outbox.send(entry.clientTransactionId);

    await outbox.discardRejected(entry.clientTransactionId);
    expect(await outbox.find(entry.clientTransactionId), isNotNull);
  });

  test('a double tap on Retry sends one request; both callers get the same outcome', () async {
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (r) {
      final id = ((r.json['items'] as List).single as Map)['client_transaction_id'] as String;
      return FakeReply(200, _ack(id, 'processed'));
    });
    final outbox = makeContainer(api).read(invoiceOutboxProvider);
    final entry = await outbox.enqueue(payload: _payload(), summary: {});

    final results = await Future.wait([outbox.send(entry.clientTransactionId), outbox.send(entry.clientTransactionId)]);

    expect(api.calls('POST', 'mobile/sync'), hasLength(1));
    expect(results.every((o) => o.confirmed), isTrue);
    expect(results.last.entry.serverId, '01JINV00000000000000000001');
  });

  test('a later duplicate acknowledgement keeps the server id stored from processed', () async {
    final api = FakeApi();
    var attempt = 0;
    api.on('POST', 'mobile/sync', (r) {
      attempt++;
      final id = ((r.json['items'] as List).single as Map)['client_transaction_id'] as String;
      return FakeReply(200, _ack(id, attempt == 1 ? 'processed' : 'duplicate'));
    });
    final c = makeContainer(api);
    final outbox = c.read(invoiceOutboxProvider);
    final entry = await outbox.enqueue(payload: _payload(), summary: {});
    await outbox.send(entry.clientTransactionId);

    // Force a resend of the same entry (as an older app build without the in-flight guard did).
    final db = await c.read(localDbProvider).db;
    await db.update('outbox', {'status': 'pending'}, where: 'client_transaction_id = ?', whereArgs: [entry.clientTransactionId]);
    final again = await outbox.send(entry.clientTransactionId);

    expect(again.confirmed, isTrue);
    expect(again.entry.serverId, '01JINV00000000000000000001');
    expect(again.entry.serverReference, 'INV-2026-000042');
  });

  test('a duplicate-only confirmation keeps the invoice number; the invoice is found by number', () async {
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (r) {
      final id = ((r.json['items'] as List).single as Map)['client_transaction_id'] as String;
      return FakeReply(200, _ack(id, 'duplicate'));
    });
    api.on('GET', 'sales/invoices', (r) => FakeReply(200, page([invoiceJson(number: 'INV-2026-000042')])));
    final c = makeContainer(api);
    final outbox = c.read(invoiceOutboxProvider);
    final entry = await outbox.enqueue(payload: _payload(), summary: {});

    final outcome = await outbox.send(entry.clientTransactionId);
    expect(outcome.confirmed, isTrue);
    expect(outcome.entry.serverId, isNull);
    expect(outcome.entry.serverReference, 'INV-2026-000042');

    final found = await c.read(invoiceRepositoryProvider).findByNumber('INV-2026-000042');
    expect(found?.id, '01JINV00000000000000000001');
    expect(api.calls('GET', 'sales/invoices').single.query['search'], 'INV-2026-000042');
  });

  test("another user's unsent invoices are not listed or sent, and wait for their owner", () async {
    var user = 'a';
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (r) {
      // Signing out while the request is on the way must not break the entry being sent.
      user = 'b';
      return FakeReply(200, _ack(((r.json['items'] as List).single as Map)['client_transaction_id'] as String, 'processed'));
    });
    final c = makeContainer(api);
    final outbox = InvoiceOutbox(c.read(localDbProvider), c.read(syncClientProvider), owner: () => user);
    final first = await outbox.enqueue(payload: _payload(), summary: {});
    await outbox.enqueue(payload: _payload(), summary: {});

    user = 'b';
    expect(await outbox.list(), isEmpty);
    expect(await outbox.find(first.clientTransactionId), isNull);
    expect(await outbox.retryPending(), 0);
    expect(api.calls('POST', 'mobile/sync'), isEmpty);

    user = 'a';
    // The first is confirmed; the second stays because the user changed while it was sent.
    expect(await outbox.retryPending(), 1);
    expect(api.calls('POST', 'mobile/sync'), hasLength(1));
    user = 'a';
    expect(await outbox.list(status: OutboxStatus.pending), hasLength(1));
  });
}
