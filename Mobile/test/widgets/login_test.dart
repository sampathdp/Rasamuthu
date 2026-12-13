import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/theme/app_theme.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/presentation/login_screen.dart';

import '../support/fake_api.dart';

void main() {
  testWidgets('login screen warns when no server URL is configured and sends nothing', (tester) async {
    final api = FakeApi();
    final c = makeContainer(api);
    c.read(sessionProvider.notifier).state = const SessionState(status: SessionStatus.unauthenticated);
    await tester.pumpWidget(UncontrolledProviderScope(
      container: c,
      child: MaterialApp(theme: AppTheme.light(), home: const LoginScreen()),
    ));

    expect(find.text('Sign in'), findsWidgets);
    // Without API_BASE_URL the build cannot sign in and says so.
    expect(find.text('Server not configured'), findsOneWidget);
    expect(api.requests, isEmpty);
  });
}
