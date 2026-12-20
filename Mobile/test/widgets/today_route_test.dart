import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/sync/sync_coordinator.dart';
import 'package:rasamuthu_erp_mobile/core/theme/app_theme.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/customers/presentation/customer_list_screen.dart';

import '../support/fake_api.dart';

void main() {
  setUpAll(() => SyncCoordinator.refreshInterval = Duration.zero);

  testWidgets('billing asks for the route and lists only its customers', (tester) async {
    final api = FakeApi();
    final route = customerJson()['sales_route'] as Map<String, dynamic>;
    api.reply('GET', 'master-data/sales-routes', 200, page([route]));
    api.reply('GET', 'master-data/customers', 200, page([customerJson()]));
    final c = makeContainer(api);
    c.read(sessionProvider.notifier).state = SessionState(status: SessionStatus.authenticated, permissions: repPermissions.toSet());

    await tester.pumpWidget(UncontrolledProviderScope(
      container: c,
      child: MaterialApp(theme: AppTheme.light(), home: const CustomerListScreen(pickMode: true, todayRouteOnly: true)),
    ));
    // The saved choice is read from SQLite, which needs real time.
    for (var i = 0; i < 50 && find.text('Which route today?').evaluate().isEmpty; i++) {
      await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 20)));
      await tester.pump(const Duration(milliseconds: 100));
    }
    await tester.tap(find.widgetWithText(SimpleDialogOption, 'Wellawaya town'));

    bool filtered() => api.calls('GET', 'master-data/customers').any((r) => r.query['sales_route_id'] == route['id']);
    for (var i = 0; i < 50 && !filtered(); i++) {
      await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 20)));
      await tester.pump(const Duration(milliseconds: 100));
    }
    expect(filtered(), isTrue);
  });
}
