import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'core/routing/app_router.dart';
import 'core/theme/app_theme.dart';
import 'features/authentication/application/session_controller.dart';
import 'features/collections/data/collection_repository.dart';
import 'features/invoices/data/invoice_outbox.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(const ProviderScope(child: RasamuthuApp()));
}

class RasamuthuApp extends ConsumerStatefulWidget {
  const RasamuthuApp({super.key});

  @override
  ConsumerState<RasamuthuApp> createState() => _RasamuthuAppState();
}

class _RasamuthuAppState extends ConsumerState<RasamuthuApp> with WidgetsBindingObserver {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    Future.microtask(() => ref.read(sessionProvider.notifier).restore());
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      final session = ref.read(sessionProvider);
      if (session.status == SessionStatus.authenticated) {
        ref.read(sessionProvider.notifier).refreshDevice();
        // Re-send invoices the server has not confirmed (same id, same payload).
        ref.read(invoiceOutboxProvider).retryPending().then((_) => ref.invalidate(unconfirmedInvoicesProvider)).ignore();
        ref.read(receiptOutboxProvider).retryPending().then((_) => ref.invalidate(unconfirmedReceiptsProvider)).ignore();
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final router = ref.watch(routerProvider);
    return MaterialApp.router(
      title: 'Rasamuthu ERP',
      debugShowCheckedModeBanner: false,
      theme: AppTheme.light(),
      routerConfig: router,
    );
  }
}
