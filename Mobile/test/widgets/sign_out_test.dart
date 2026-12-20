import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/sync/sync_coordinator.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/presentation/sign_out.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_outbox.dart';

import '../support/fake_api.dart';

void main() {
  setUpAll(() => SyncCoordinator.refreshInterval = Duration.zero);

  testWidgets('signing out warns about unsent invoices', (tester) async {
    final c = makeContainer(FakeApi());
    await tester.runAsync(() => c.read(invoiceOutboxProvider).enqueue(payload: {}, summary: {}));

    bool? answer;
    await tester.pumpWidget(UncontrolledProviderScope(
      container: c,
      child: MaterialApp(
        home: Consumer(
          builder: (context, ref, _) =>
              TextButton(onPressed: () async => answer = await confirmSignOut(context, ref, always: false), child: const Text('go')),
        ),
      ),
    ));
    await tester.tap(find.text('go'));
    // The outboxes are read from SQLite, which needs real time.
    for (var i = 0; i < 50 && find.text('Sign out anyway').evaluate().isEmpty; i++) {
      await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 20)));
      await tester.pump(const Duration(milliseconds: 100));
    }
    expect(find.textContaining('Not sent yet: 1 invoice.'), findsOneWidget);

    await tester.tap(find.text('Cancel'));
    await tester.pumpAndSettle();
    expect(answer, isFalse);
  });
}
