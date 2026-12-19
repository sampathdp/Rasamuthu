import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:rasamuthu_erp_mobile/core/sync/sync_coordinator.dart';
import 'package:rasamuthu_erp_mobile/core/theme/app_theme.dart';
import 'package:rasamuthu_erp_mobile/features/customers/presentation/customer_form_screen.dart';

import '../support/fake_api.dart';

const _id = '01JCUST0000000000000000001';
const _branch = {'id': '01JBRANCH00000000000000000', 'code': 'B1', 'name': 'Rasamuthu'};

Future<void> _open(WidgetTester tester, FakeApi api, {String? customerId}) async {
  final router = GoRouter(initialLocation: '/form', routes: [
    GoRoute(path: '/', builder: (_, _) => const SizedBox(), routes: [
      GoRoute(path: 'form', builder: (_, _) => CustomerFormScreen(customerId: customerId)),
    ]),
    GoRoute(path: '/customers/:id', builder: (_, _) => const Text('detail')),
  ]);
  api.reply('GET', 'master-data/branches', 200, page([_branch]));
  await tester.pumpWidget(UncontrolledProviderScope(
      container: makeContainer(api), child: MaterialApp.router(theme: AppTheme.light(), routerConfig: router)));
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

  testWidgets('an edit sends only the changes and keeps the other addresses', (tester) async {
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
}
