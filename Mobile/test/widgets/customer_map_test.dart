import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/sync/sync_coordinator.dart';
import 'package:rasamuthu_erp_mobile/core/theme/app_theme.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/customers/data/customer_models.dart';
import 'package:rasamuthu_erp_mobile/features/customers/presentation/customer_map_screen.dart';

import '../support/fake_api.dart';

Map<String, dynamic> _customer(String id, String name, String? latitude, String? longitude) =>
    {...customerJson(id: id, name: name), 'latitude': latitude, 'longitude': longitude};

void main() {
  setUpAll(() => SyncCoordinator.refreshInterval = Duration.zero);

  Future<FakeApi> open(WidgetTester tester, {String? initialCustomerId}) async {
    final api = FakeApi();
    // Two pages: the map must not stop at the first.
    api.on('GET', 'master-data/customers', (r) => FakeReply(
        200,
        r.query['page'] == 1
            ? page([_customer('A', 'Lanka Stores', '6.7370000', '81.1030000'), _customer('B', 'No Pin Stores', null, null)], last: 2, total: 4)
            : page([_customer('C', 'Hill Shop', '6.8000000', '81.2000000'), _customer('D', 'Zero Shop', '0.0000000', '0.0000000')], page: 2, last: 2, total: 4)));
    final c = makeContainer(api);
    c.read(sessionProvider.notifier).state = SessionState(status: SessionStatus.authenticated, permissions: repPermissions.toSet());
    await tester.pumpWidget(UncontrolledProviderScope(
      container: c,
      child: MaterialApp(theme: AppTheme.light(), home: CustomerMapScreen(initialCustomerId: initialCustomerId)),
    ));
    for (var i = 0; i < 50 && find.textContaining('marked').evaluate().isEmpty; i++) {
      await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 20)));
      await tester.pump(const Duration(milliseconds: 100));
    }
    await tester.pump();
    return api;
  }

  testWidgets('pins every customer that has a location, from all pages', (tester) async {
    await open(tester);
    expect(find.text('2 of 4 marked'), findsOneWidget);
    expect(find.bySemanticsLabel('Lanka Stores'), findsOneWidget);
    expect(find.bySemanticsLabel('Hill Shop'), findsOneWidget);
    expect(find.bySemanticsLabel('No Pin Stores'), findsNothing);
    expect(find.bySemanticsLabel('Zero Shop'), findsNothing);
    expect(find.text('Open'), findsNothing);

    await tester.tap(find.byIcon(Icons.location_on).first);
    await tester.pump(const Duration(milliseconds: 400));
    expect(find.text('Open'), findsOneWidget);
    expect(find.text('Lanka Stores'), findsOneWidget);
  });

  testWidgets('search limits the pins', (tester) async {
    await open(tester);
    await tester.enterText(find.byType(TextField), 'hill');
    await tester.pump();
    expect(find.text('1 of 1 marked'), findsOneWidget);
    expect(find.byIcon(Icons.location_on), findsOneWidget);

    await tester.enterText(find.byType(TextField), 'no pin');
    await tester.pump();
    expect(find.text('No customer here has a saved location.'), findsOneWidget);
  });

  testWidgets('opens at the given customer', (tester) async {
    await open(tester, initialCustomerId: 'C');
    expect(find.text('Hill Shop'), findsOneWidget);
    expect(find.text('Open'), findsOneWidget);
  });

  test('unusable coordinates give no position', () {
    Object? at(String? a, String? b) => customerPosition(Customer.fromJson(_customer('X', 'X', a, b)));
    expect(at('6.7', '81.1'), isNotNull);
    expect(at('6.7', null), isNull);
    expect(at('0', '0'), isNull);
    expect(at('95', '81'), isNull);
  });
}
