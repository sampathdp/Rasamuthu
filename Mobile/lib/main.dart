import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'core/routing/app_router.dart';
import 'core/theme/app_theme.dart';
import 'core/sync/sync_coordinator.dart';
import 'features/authentication/application/session_controller.dart';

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
    // Starts watching the network; sends waiting documents on sign-in and reconnect.
    ref.read(syncCoordinatorProvider);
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
        // Re-send invoices and collections the server has not confirmed (same id, same payload).
        ref.read(syncCoordinatorProvider.notifier).syncNow().ignore();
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
