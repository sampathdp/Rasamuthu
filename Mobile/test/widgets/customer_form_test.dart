import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:rasamuthu_erp_mobile/core/providers.dart';
import 'package:rasamuthu_erp_mobile/core/sync/sync_coordinator.dart';
import 'package:rasamuthu_erp_mobile/core/theme/app_theme.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/data/auth_models.dart';
import 'package:rasamuthu_erp_mobile/features/customers/presentation/customer_form_screen.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_outbox.dart';

import '../support/fake_api.dart';

const _id = '01JCUST0000000000000000001';
const _branch = {'id': '01JBRANCH00000000000000000', 'code': 'B1', 'name': 'Rasamuthu'};

class _Representative extends SessionController {
  @override
  SessionState build() => const SessionState(status: SessionStatus.authenticated, permissions: {
        'master_data.customers.manage_credit',
        'master_data.customers.manage_opening_balance',
      });
}

class _Administrator extends SessionController {
  @override
  SessionState build() => const SessionState(status: SessionStatus.authenticated, isSuperAdministrator: true);
}

class _ApprovedPhone extends SessionController {
  @override
  SessionState build() => const SessionState(status: SessionStatus.authenticated, device: DeviceApproval.active, permissions: {
        Perm.mobileSync,
        'master_data.customers.manage_credit',
        'master_data.customers.manage_opening_balance',
      });
}

/// Lets SQLite (real time) and the widgets (fake time) take turns until [finder] matches.
Future<void> _until(WidgetTester tester, Finder finder) async {
  for (var i = 0; i < 100 && finder.evaluate().isEmpty; i++) {
    await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 20)));
    await tester.pump(const Duration(milliseconds: 100));
  }
  expect(finder, findsWidgets);
}

Future<void> _open(WidgetTester tester, FakeApi api, {String? customerId, List<Override> overrides = const []}) async {
  final router = GoRouter(initialLocation: '/form', routes: [
    GoRoute(path: '/', builder: (_, _) => const SizedBox(), routes: [
      GoRoute(path: 'form', builder: (_, _) => CustomerFormScreen(customerId: customerId)),
    ]),
    GoRoute(path: '/customers/:id', builder: (_, _) => const Text('detail')),
  ]);
  api.reply('GET', 'master-data/branches', 200, page([_branch]));
  api.reply('GET', 'master-data/sales-routes', 200, page([customerJson()['sales_route'] as Map<String, dynamic>]));
  await tester.pumpWidget(UncontrolledProviderScope(
      container: makeContainer(api, overrides: overrides),child: MaterialApp.router(theme: AppTheme.light(), routerConfig: router)));
  await tester.runAsync(() => waitFor(() => api.calls('GET', 'master-data/branches').isNotEmpty));
  await tester.pumpAndSettle();
}

Future<void> _save(WidgetTester tester, FakeApi api, String method, String path) async {
  await tester.ensureVisible(find.byKey(const Key('customer-save-button')));
  await tester.tap(find.byKey(const Key('customer-save-button')));
  await tester.runAsync(() => waitFor(() => api.calls(method, path).isNotEmpty));
  await tester.pumpAndSettle();
}

void main() {
  setUpAll(() => SyncCoordinator.refreshInterval = Duration.zero);

  testWidgets('a new customer is sent with its branch and an idempotency key', (tester) async {
    final api = FakeApi();
    api.reply('POST', 'master-data/customers', 201, {'data': customerJson(name: 'New Shop')});
    await _open(tester, api);

    await tester.enterText(find.byKey(const Key('customer-name-field')), 'New Shop');
    await _save(tester, api, 'POST', 'master-data/customers');

    final sent = api.calls('POST', 'master-data/customers').single;
    expect(sent.json, {'name': 'New Shop', 'branch_id': _branch['id']});
    expect(sent.headers['Idempotency-Key'], isNotEmpty);
    expect(find.text('detail'), findsOneWidget);
  });

  testWidgets('without a connection a new customer is saved on the phone', (tester) async {
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (_) => const FakeReply.network());
    await _open(tester, api, overrides: [sessionProvider.overrideWith(_ApprovedPhone.new)]);
    final c = ProviderScope.containerOf(tester.element(find.byType(CustomerFormScreen)));
    await tester.runAsync(() => c.read(snapshotStoreProvider).save({'business_date': '2026-12-15'}));

    await tester.enterText(find.byKey(const Key('customer-name-field')), 'New Shop');
    await tester.ensureVisible(find.byKey(const Key('customer-type-field')));
    await tester.tap(find.text('Credit customer'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('customer-credit-limit-field')), '5000');
    await tester.enterText(find.byKey(const Key('customer-credit-days-field')), '30');
    await tester.enterText(find.byKey(const Key('customer-opening-field')), '670');
    await tester.ensureVisible(find.byKey(const Key('customer-save-button')));
    await tester.tap(find.byKey(const Key('customer-save-button')));
    await _until(tester, find.text('detail'));

    expect(api.calls('POST', 'master-data/customers'), isEmpty);
    final item = (api.calls('POST', 'mobile/sync').first.json['items'] as List).single as Map;
    expect(item['type'], 'customer');
    final payload = item['payload'] as Map;
    expect(payload, containsPair('branch_id', _branch['id']));
    expect(payload['credit'], {'credit_limit': '5000.00', 'credit_days': 30});
    expect((payload['opening_balance'] as Map)['amount'], '670.00');

    await tester.runAsync(() async {
      final entry = (await c.read(customerOutboxProvider).list()).single;
      expect(entry.status, OutboxStatus.pending);
      expect(entry.serverId, payload['id']);
      final saved = (await c.read(snapshotStoreProvider).list('customers')).single;
      expect(saved, containsPair('id', payload['id']));
      expect(saved['branch'], containsPair('name', 'Rasamuthu'));
      expect((await c.read(snapshotStoreProvider).map('customer_balances'))[payload['id']], '670.00');
    });
    // Stops the automatic retry, which would otherwise outlive the test.
    await tester.pumpWidget(const SizedBox());
    c.dispose();
  });

  testWidgets('a new customer the server refuses stays on the form with the reason', (tester) async {
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (r) => FakeReply(200, {
          'data': {
            'results': [
              {
                'client_transaction_id': ((r.json['items'] as List).single as Map)['client_transaction_id'],
                'status': 'rejected',
                'error_code': 'VALIDATION_FAILED',
                'error_message': 'The payload is invalid.',
                'error_details': {'phone': ['The phone is too long.']},
              },
            ],
          },
        }));
    await _open(tester, api, overrides: [sessionProvider.overrideWith(_ApprovedPhone.new)]);
    final c = ProviderScope.containerOf(tester.element(find.byType(CustomerFormScreen)));

    await tester.enterText(find.byKey(const Key('customer-name-field')), 'New Shop');
    await tester.ensureVisible(find.byKey(const Key('customer-save-button')));
    await tester.tap(find.byKey(const Key('customer-save-button')));
    await _until(tester, find.textContaining('The phone is too long.'));

    await tester.runAsync(() async => expect(await c.read(customerOutboxProvider).list(), isEmpty));
  });

  testWidgets('an administrator sets the route, credit and opening balance of a new customer', (tester) async {
    final api = FakeApi();
    api.reply('POST', 'master-data/customers', 201, {'data': customerJson(name: 'New Shop')});
    api.reply('PUT', 'master-data/customers/$_id/credit', 200, {'data': customerJson()});
    api.reply('POST', 'master-data/customers/$_id/opening-balance', 201, {'data': {}});
    await _open(tester, api, overrides: [sessionProvider.overrideWith(_Administrator.new)]);

    await tester.enterText(find.byKey(const Key('customer-name-field')), 'New Shop');
    await tester.tap(find.byKey(const Key('customer-route-field')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Wellawaya town').last);
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.byKey(const Key('customer-type-field')));
    await tester.tap(find.text('Credit customer'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('customer-credit-limit-field')), '5000');
    await tester.enterText(find.byKey(const Key('customer-credit-days-field')), '30');
    await tester.enterText(find.byKey(const Key('customer-opening-field')), '670');
    await tester.ensureVisible(find.byKey(const Key('customer-opening-credit-switch')));
    await tester.tap(find.byKey(const Key('customer-opening-credit-switch')));
    await _save(tester, api, 'POST', 'master-data/customers/$_id/opening-balance');

    expect(api.calls('POST', 'master-data/customers').single.json['sales_route_id'], '01JROUTE000000000000000000');
    expect(api.calls('PUT', 'master-data/customers/$_id/credit').single.json,
        {'is_credit_allowed': true, 'credit_limit': '5000', 'credit_days': 30});
    expect(api.calls('POST', 'master-data/customers/$_id/opening-balance').single.json, {'amount': '-670.00'});
  });

  testWidgets('a sales representative can choose cash or credit and enter an opening balance', (tester) async {
    final api = FakeApi();
    await _open(tester, api, overrides: [sessionProvider.overrideWith(_Representative.new)]);

    expect(find.text('Cash customer'), findsOneWidget);
    expect(find.text('Credit customer'), findsOneWidget);
    expect(find.byKey(const Key('customer-opening-field')), findsOneWidget);
  });

  testWidgets('an edit sends only the changes and keeps the other addresses',(tester) async {
    final api = FakeApi();
    final customer = customerJson()
      ..['branch'] = _branch
      ..['addresses'] = [
        {'address_type': 'billing', 'line1': '12 Main St', 'city': 'Wellawaya', 'district': 'Monaragala', 'is_default': true},
        {'address_type': 'delivery', 'line1': 'Store 2', 'city': 'Buttala', 'is_default': false},
      ];
    api.reply('GET', 'master-data/customers/$_id', 200, {'data': customer});
    api.reply('PATCH', 'master-data/customers/$_id', 200, {'data': customer});
    await _open(tester, api, customerId: _id);
    await tester.runAsync(() => waitFor(() => api.calls('GET', 'master-data/customers/$_id').isNotEmpty));
    await tester.pumpAndSettle();

    await tester.enterText(find.byKey(const Key('customer-city-field')), 'Badulla');
    await _save(tester, api, 'PATCH', 'master-data/customers/$_id');

    final body = api.calls('PATCH', 'master-data/customers/$_id').single.json;
    expect(body.keys, ['addresses']);
    final addresses = body['addresses'] as List;
    expect(addresses, hasLength(2));
    expect(addresses.first, containsPair('city', 'Badulla'));
    expect(addresses.first, containsPair('district', 'Monaragala'));
    expect(addresses.last, containsPair('line1', 'Store 2'));
  });

  testWidgets('an existing opening balance is filled in and can be corrected', (tester) async {
    final api = FakeApi();
    api.reply('GET', 'master-data/customers/$_id', 200, {'data': customerJson()..['branch'] = _branch});
    api.reply('GET', 'master-data/customers/$_id/transactions', 200, {
      'data': {
        'opening_balance': {'amount': '-670.00', 'editable': true},
      },
    });
    api.reply('POST', 'master-data/customers/$_id/opening-balance', 201, {'data': {}});
    await _open(tester, api, customerId: _id, overrides: [sessionProvider.overrideWith(_Administrator.new)]);
    await tester.runAsync(() => waitFor(() => api.calls('GET', 'master-data/customers/$_id/transactions').isNotEmpty));
    await tester.pumpAndSettle();

    expect(find.text('670.00'), findsOneWidget);
    await tester.enterText(find.byKey(const Key('customer-opening-field')), '500');
    await _save(tester, api, 'POST', 'master-data/customers/$_id/opening-balance');

    expect(api.calls('POST', 'master-data/customers/$_id/opening-balance').single.json, {'amount': '-500.00'});
  });

  testWidgets('an opening balance can be moved to an earlier date without changing the amount', (tester) async {
    final api = FakeApi();
    api.reply('GET', 'master-data/customers/$_id', 200, {'data': customerJson()..['branch'] = _branch});
    api.reply('GET', 'master-data/customers/$_id/transactions', 200, {
      'data': {
        'opening_balance': {'amount': '670.00', 'date': '2026-08-20', 'editable': true},
      },
    });
    api.reply('POST', 'master-data/customers/$_id/opening-balance', 201, {'data': {}});
    await _open(tester, api, customerId: _id, overrides: [sessionProvider.overrideWith(_Administrator.new)]);
    await tester.runAsync(() => waitFor(() => api.calls('GET', 'master-data/customers/$_id/transactions').isNotEmpty));
    await tester.pumpAndSettle();

    expect(find.text('20 Aug 2026'), findsOneWidget);
    await tester.ensureVisible(find.byKey(const Key('customer-opening-date-field')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('customer-opening-date-field')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('5'));
    await tester.tap(find.text('OK'));
    await tester.pumpAndSettle();
    expect(find.text('5 Aug 2026'), findsOneWidget);
    await _save(tester, api, 'POST', 'master-data/customers/$_id/opening-balance');

    expect(api.calls('POST', 'master-data/customers/$_id/opening-balance').single.json, {'amount': '670.00', 'date': '2026-08-05'});
  });
}
