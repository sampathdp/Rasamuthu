import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:wellawaya_erp_mobile/core/theme/app_theme.dart';
import 'package:wellawaya_erp_mobile/features/authentication/presentation/splash_screen.dart';

void main() {
  testWidgets('splash shows the brand and marks itself complete after the intro', (tester) async {
    final c = ProviderContainer();
    addTearDown(c.dispose);
    await tester.pumpWidget(UncontrolledProviderScope(
      container: c,
      child: MaterialApp(theme: AppTheme.light(), home: const SplashScreen()),
    ));

    expect(find.text('Wellawaya ERP'), findsOneWidget);
    expect(c.read(splashCompleteProvider), isFalse);

    await tester.pump(SplashScreen.duration + const Duration(milliseconds: 50));
    expect(c.read(splashCompleteProvider), isTrue);
  });
}
