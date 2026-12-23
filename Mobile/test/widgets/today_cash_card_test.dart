import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/sync/sync_coordinator.dart';
import 'package:rasamuthu_erp_mobile/core/theme/app_theme.dart';
import 'package:rasamuthu_erp_mobile/core/utils/format.dart';
import 'package:rasamuthu_erp_mobile/features/dashboard/presentation/dashboard_screen.dart';
import 'package:rasamuthu_erp_mobile/features/reports/presentation/daily_summary_screen.dart';

import '../support/fake_api.dart';

Map<String, dynamic> _summary({Map<String, dynamic>? cash}) => {
  'data': {'total_sales': '2000.00', 'total_collections': '2000.00', 'collections_by_method': <Object>[], 'cash_collections': ?cash,
    if (cash != null)
      'cash_by_customer': [
        {'customer': {'id': '01JCUST0000000000000000001', 'code': 'C001', 'name': 'Lanka Stores'}, 'total': '400.00', 'today_sales': '0.00', 'old_bills': '350.00', 'advance': '50.00'},
      ],
  },
};

const _cash = {'total': '1600.00', 'today_sales': '1200.00', 'old_bills': '350.00', 'advance': '50.00'};

Future<FakeApi> _pump(WidgetTester tester, Widget child, Map<String, dynamic> body) async {
  final api = FakeApi()..reply('GET', 'reports/daily-summary', 200, body);
  final c = makeContainer(api);
  addTearDown(c.dispose);
  await tester.pumpWidget(UncontrolledProviderScope(container: c, child: MaterialApp(theme: AppTheme.light(), home: child)));
  await tester.runAsync(() => waitFor(() => api.calls('GET', 'reports/daily-summary').isNotEmpty));
  await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 50)));
  await tester.pumpAndSettle();
  return api;
}

void main() {
  setUpAll(() => SyncCoordinator.refreshInterval = Duration.zero);

  testWidgets("the dashboard card splits today's cash into today's sales and old bills", (tester) async {
    final api = await _pump(tester, const Scaffold(body: TodayCashCard()), _summary(cash: _cash));

    expect(api.calls('GET', 'reports/daily-summary').single.query['date'], todayColombo());
    expect(find.text('LKR 1,600.00'), findsOneWidget);
    expect(find.text("From today's sales"), findsOneWidget);
    expect(find.text('LKR 1,200.00'), findsOneWidget);
    expect(find.text('From old bills'), findsOneWidget);
    expect(find.text('LKR 350.00'), findsOneWidget);
    expect(find.text('LKR 50.00'), findsOneWidget);
  });

  testWidgets('a server without the cash split shows unavailable, not zero', (tester) async {
    await _pump(tester, const Scaffold(body: TodayCashCard()), _summary());

    expect(find.text('Unavailable'), findsOneWidget);
    expect(find.textContaining('LKR'), findsNothing);
  });

  testWidgets('the daily summary report shows the cash split', (tester) async {
    await _pump(tester, const DailySummaryScreen(), _summary(cash: _cash));

    await tester.scrollUntilVisible(find.text('Total cash'), 200);
    expect(find.text('From old bills'), findsOneWidget);
    expect(find.text('LKR 350.00'), findsOneWidget);
    expect(find.text('LKR 1,600.00'), findsOneWidget);

    await tester.scrollUntilVisible(find.text('Lanka Stores'), 200);
    expect(find.text('LKR 400.00'), findsOneWidget);
    expect(find.text('Old bills LKR 350.00\nAdvance LKR 50.00'), findsOneWidget);
  });
}
