import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/offline/offline_resolver.dart';
import 'package:rasamuthu_erp_mobile/core/offline/snapshot_controller.dart';
import 'package:rasamuthu_erp_mobile/core/providers.dart';
import 'package:rasamuthu_erp_mobile/core/sync/sync_coordinator.dart';
import 'package:rasamuthu_erp_mobile/core/utils/format.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/data/auth_models.dart';
import 'package:rasamuthu_erp_mobile/features/customers/data/customer_repository.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_outbox.dart';

import '../support/fake_api.dart';

const _new = '01JNEWCUST0000000000000001';
const _branch = {'id': '01JBRANCH00000000000000000', 'code': 'B1', 'name': 'Rasamuthu'};

Map<String, dynamic> _copy({String name = 'New Shop'}) => {
      'id': _new,
      'code': 'NEW',
      'name': name,
      'status': 'active',
      'unsent': true,
      'branch': _branch,
      'credit': {'is_credit_allowed': true, 'credit_limit': '5000.00', 'credit_days': 30},
    };

Future<OutboxEntry> _addCustomer(ProviderContainer c) => c.read(customerOutboxProvider).enqueue(
      payload: {
        'id': _new,
        'name': 'New Shop',
        'branch_id': _branch['id'],
        'opening_balance': {'amount': '670.00', 'date': '2026-12-01'},
      },
      summary: {'customer_name': 'New Shop', 'customer': _copy()},
      serverId: _new,
    );

/// Answers every item with [status] by type and records the order in which types arrive.
void _server(FakeApi api, List<String> order, String Function(String type) status) => api.on('POST', 'mobile/sync', (r) {
      final item = (r.json['items'] as List).single as Map;
      final type = item['type'] as String;
      order.add(type);
      final s = status(type);
      if (s == 'network') return const FakeReply.network();
      return FakeReply(200, {
        'data': {
          'results': [
            {
              'client_transaction_id': item['client_transaction_id'],
              'status': s,
              if (s == 'processed') 'server_reference': type == 'customer' ? 'CUS-00009' : 'INV-1',
              if (s == 'processed') 'server_id': type == 'customer' ? _new : '01JINV00000000000000000001',
              if (s == 'rejected') 'error_code': 'FORBIDDEN',
              if (s == 'rejected') 'error_message': 'Not allowed.',
            },
          ],
        },
      });
    });

Map<String, dynamic> _snapshot(List<Map<String, dynamic>> customers) =>
    {'business_date': todayColombo(), 'generated_at': '2026-12-15T02:00:00Z', 'customers': customers, 'customer_balances': <String, dynamic>{}};

void main() {
  setUpAll(() => SyncCoordinator.refreshInterval = Duration.zero);

  late FakeApi api;
  late ProviderContainer c;
  late List<String> order;

  setUp(() {
    api = FakeApi();
    c = makeContainer(api);
    order = [];
  });
  tearDown(() => c.dispose());

  void signIn() => c.read(sessionProvider.notifier).state =
      const SessionState(status: SessionStatus.authenticated, device: DeviceApproval.active, permissions: {Perm.mobileSync});

  test('an invoice for a customer added offline sends the customer first', () async {
    _server(api, order, (_) => 'processed');
    await _addCustomer(c);
    final invoice = await c.read(invoiceOutboxProvider).enqueue(payload: {'customer_id': _new}, summary: {});

    final outcome = await c.read(invoiceOutboxProvider).send(invoice.clientTransactionId);

    expect(outcome.confirmed, isTrue);
    expect(order, ['customer', 'sales_invoice']);
  });

  test('a document waits, and is not refused, while its customer is not on the server', () async {
    var customer = 'rejected';
    _server(api, order, (type) => type == 'customer' ? customer : 'processed');
    final entry = await _addCustomer(c);
    final outbox = c.read(invoiceOutboxProvider);
    final invoice = await outbox.enqueue(payload: {'customer_id': _new}, summary: {});

    final held = await outbox.send(invoice.clientTransactionId);
    expect(held.unconfirmed, isTrue);
    expect(held.entry.errorCode, 'CUSTOMER_NOT_SENT');
    expect(order, ['customer']);
    expect(await c.read(customerOutboxProvider).documentsWaitingFor(_new), 1);

    // Corrected with the same customer id: the waiting invoice follows.
    customer = 'processed';
    await _addCustomer(c);
    await c.read(customerOutboxProvider).discardRejected(entry.clientTransactionId);
    expect((await outbox.send(invoice.clientTransactionId)).confirmed, isTrue);
    expect(order, ['customer', 'customer', 'sales_invoice']);
  });

  test('a customer added offline is found and can be billed from the saved copy', () async {
    final store = c.read(snapshotStoreProvider);
    await store.save(_snapshot([customerJson()..['branch'] = _branch]));
    await store.putCustomer(_copy(), opening: '670.00');
    final resolver = OfflineResolver(store);

    final found = await resolver.get('master-data/customers', {'search': 'new shop'});
    expect((found!['data'] as List).single['id'], _new);
    final credit = await resolver.get('commercial/customers/$_new/credit-check', {'amount': '4000'});
    expect(credit!['data']['decision'], 'allowed');
    expect(credit['data']['outstanding_balance'], '670.00');
    // A download made before branches were part of it still offers the known ones.
    expect((await resolver.get('master-data/branches', null))!['data'], [_branch]);

    await store.putCustomer(_copy(name: 'Renamed'), opening: '500.00', previousOpening: '670.00');
    expect(await store.list('customers'), hasLength(2));
    expect((await store.map('customer_balances'))[_new], '500.00');
    await store.removeCustomer(_new);
    expect(await store.list('customers'), hasLength(1));
  });

  test('a fresh download keeps the customer until it is sent, then replaces it', () async {
    var answer = 'network';
    _server(api, order, (_) => answer);
    signIn();
    final store = c.read(snapshotStoreProvider);
    await store.save(_snapshot([]));
    await _addCustomer(c);
    api.reply('GET', 'mobile/snapshot', 200, {'data': _snapshot([customerJson()])});
    await c.read(snapshotControllerProvider.notifier).refresh(force: true);
    expect((await store.list('customers')).map((e) => e['id']), contains(_new));
    expect((await store.map('customer_balances'))[_new], '670.00');

    // The server does not know it yet, so the screens show what the phone saved.
    c.listen(customerProvider(_new), (_, _) {});
    expect((await c.read(customerProvider(_new).future)).name, 'New Shop');
    c.listen(customerSummaryProvider(_new), (_, _) {});
    expect((await c.read(customerSummaryProvider(_new).future)).openingBalance, '670.00');

    await c.read(syncCoordinatorProvider.notifier).syncNow();
    expect(c.read(syncCoordinatorProvider).pending, 1);

    answer = 'processed';
    api.reply('GET', 'mobile/snapshot', 200, {
      'data': _snapshot([customerJson(id: _new, name: 'New Shop')..['code'] = 'CUS-00009']),
    });
    await c.read(syncCoordinatorProvider.notifier).syncNow();

    expect(c.read(syncCoordinatorProvider).pending, 0);
    expect((await store.list('customers')).single['code'], 'CUS-00009');
  });
}
