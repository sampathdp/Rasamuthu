import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:wellawaya_erp_mobile/core/theme/app_theme.dart';
import 'package:wellawaya_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:wellawaya_erp_mobile/features/collections/presentation/collections_screen.dart';
import 'package:wellawaya_erp_mobile/features/invoices/data/invoice_models.dart';
import 'package:wellawaya_erp_mobile/features/invoices/presentation/invoice_detail_screen.dart';

import '../support/fake_api.dart';

Widget _app(ProviderContainer c, Widget child) =>
    UncontrolledProviderScope(container: c, child: MaterialApp(theme: AppTheme.light(), home: child));

void main() {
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

  testWidgets('collections screen states it is unavailable and records nothing', (tester) async {
    final c = makeContainer(FakeApi());
    await tester.pumpWidget(_app(c, const CollectionsScreen()));
    expect(find.text('Not available yet'), findsOneWidget);
    expect(find.textContaining('No collection is recorded or simulated'), findsOneWidget);
  });

  testWidgets('session state exposes permission checks', (tester) async {
    const s = SessionState(status: SessionStatus.authenticated, permissions: {'sales.invoices.view'});
    expect(s.can('sales.invoices.view'), isTrue);
    expect(s.can('tax.view'), isFalse);
    expect(const SessionState(isSuperAdministrator: true).can('anything'), isTrue);
  });
}
