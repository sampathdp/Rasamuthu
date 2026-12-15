import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/sync/sync_coordinator.dart';
import 'package:rasamuthu_erp_mobile/core/theme/app_theme.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/collections/presentation/collections_screen.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_models.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/presentation/invoice_detail_screen.dart';

import '../support/fake_api.dart';

Widget _app(ProviderContainer c, Widget child) =>
    UncontrolledProviderScope(container: c, child: MaterialApp(theme: AppTheme.light(), home: child));

void main() {
  setUpAll(() => SyncCoordinator.refreshInterval = Duration.zero);

  testWidgets('invoice document shows the server totals and tax breakdown', (tester) async {
    final c = makeContainer(FakeApi());
    await tester.pumpWidget(_app(c, Scaffold(body: SingleChildScrollView(child: InvoiceDocument(invoice: SalesInvoice.fromJson(invoiceJson()))))));
    expect(find.text('INV-2026-000042'), findsOneWidget);
    expect(find.text('LKR 1,534.00'), findsWidgets);
    expect(find.text('LKR 234.00'), findsOneWidget);
    expect(find.textContaining('Tax: 18% 234.00'), findsOneWidget);
    expect(find.text('POSTED'), findsOneWidget);
    expect(find.text('UNPAID'), findsOneWidget);
  });

  testWidgets('invoice text for sharing contains number and total', (tester) async {
    final text = invoiceAsText(SalesInvoice.fromJson(invoiceJson()));
    expect(text, contains('INV-2026-000042'));
    expect(text, contains('TOTAL:     LKR 1,534.00'));
  });

  testWidgets("collections screen lists the server's receipts and today's total", (tester) async {
    final api = FakeApi();
    api.reply('GET', 'collections/receipts', 200, page([
      {
        'id': '01JRCP00000000000000000001',
        'receipt_number': 'RCP-2026-000007',
        'receipt_date': '2026-12-12',
        'status': 'posted',
        'customer': {'id': '01JCUST0000000000000000001', 'code': 'C001', 'name': 'Lanka Stores'},
        'total_amount': '2500.00',
      },
    ]));
    final c = makeContainer(api);
    c.read(sessionProvider.notifier).state = SessionState(status: SessionStatus.authenticated, permissions: repPermissions.toSet());
    await tester.pumpWidget(_app(c, const CollectionsScreen()));
    await tester.runAsync(() => waitFor(() => api.calls('GET', 'collections/receipts').length >= 2));
    await tester.pumpAndSettle();

    expect(find.text('RCP-2026-000007'), findsOneWidget);
    expect(find.textContaining('Lanka Stores'), findsOneWidget);
    expect(find.text('Record collection'), findsOneWidget);
    expect(find.text("Today's collections"), findsOneWidget);
  });

  testWidgets('session state exposes permission checks', (tester) async {
    const s = SessionState(status: SessionStatus.authenticated, permissions: {'sales.invoices.view'});
    expect(s.can('sales.invoices.view'), isTrue);
    expect(s.can('tax.view'), isFalse);
    expect(const SessionState(isSuperAdministrator: true).can('anything'), isTrue);
  });
}
