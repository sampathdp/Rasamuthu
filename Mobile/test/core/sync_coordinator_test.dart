import 'dart:async';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/sync/sync_coordinator.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/data/auth_models.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_outbox.dart';

import '../support/fake_api.dart';

Map<String, dynamic> _ack(String id) => {
  'data': {
    'batch_id': 'b',
    'status': 'completed',
    'results': [
      {'client_transaction_id': id, 'status': 'processed', 'server_reference': 'INV-2026-000042', 'server_id': '01JINV00000000000000000001'},
    ],
  },
};

void main() {
  test('an invoice saved offline is sent automatically when the network returns', () async {
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (r) => FakeReply(200, _ack(((r.json['items'] as List).single as Map)['client_transaction_id'] as String)));
    final network = StreamController<List<ConnectivityResult>>();
    final c = makeContainer(
      api,
      overrides: [
        connectivityStreamProvider.overrideWithValue(network.stream),
        connectivityCheckProvider.overrideWithValue(() async => const [ConnectivityResult.none]),
      ],
    );
    addTearDown(network.close);
    c.read(sessionProvider.notifier).state = SessionState(
      status: SessionStatus.authenticated,
      device: DeviceApproval.active,
      permissions: {Perm.mobileSync},
    );
    c.read(syncCoordinatorProvider);
    await waitFor(() => c.read(syncCoordinatorProvider).offline);

    final outbox = c.read(invoiceOutboxProvider);
    final entry = await outbox.enqueue(payload: {'sale_type': 'cash'}, summary: {});
    await c.read(syncCoordinatorProvider.notifier).syncNow();
    expect(api.calls('POST', 'mobile/sync'), isEmpty, reason: 'no network: nothing is attempted');

    network.add(const [ConnectivityResult.mobile]);
    await waitFor(() => api.calls('POST', 'mobile/sync').isNotEmpty);
    await waitFor(() => !c.read(syncCoordinatorProvider).running);

    expect((await outbox.find(entry.clientTransactionId))!.status, OutboxStatus.synced);
    expect(c.read(syncCoordinatorProvider).pending, 0);
    expect(c.read(syncCoordinatorProvider).network, NetworkStatus.online);
  });

  test('a lost connection during sync marks the app offline and keeps the invoice pending', () async {
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (_) => const FakeReply.network());
    final c = makeContainer(api);
    c.read(sessionProvider.notifier).state = SessionState(
      status: SessionStatus.authenticated,
      device: DeviceApproval.active,
      permissions: {Perm.mobileSync},
    );
    final outbox = c.read(invoiceOutboxProvider);
    await outbox.enqueue(payload: {'sale_type': 'cash'}, summary: {});
    await outbox.enqueue(payload: {'sale_type': 'credit'}, summary: {});

    await c.read(syncCoordinatorProvider.notifier).syncNow();

    final s = c.read(syncCoordinatorProvider);
    expect(s.offline, isTrue);
    expect(s.pending, 2);
    // The first request failed without an answer, so the second was not tried.
    expect(api.calls('POST', 'mobile/sync').length, lessThanOrEqualTo(2));
    c.dispose();
  });
}
