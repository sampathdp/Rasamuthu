import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'core/routing/app_router.dart';
import 'core/theme/app_theme.dart';
import 'core/sync/sync_coordinator.dart';
import 'features/authentication/application/session_controller.dart';
import 'features/authentication/data/auth_models.dart';
import 'features/location/application/tracking_controller.dart';
import 'features/location/data/location_platform.dart';
import 'features/location/data/tracking_host.dart';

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
  Timer? _trackingTimer;
  bool _askedForSetup = false;

  bool get _trackingReady {
    final s = ref.read(sessionProvider);
    return s.status == SessionStatus.authenticated && s.deviceActive;
  }

  /// Keeps location tracking in step with working hours and days off.
  Future<void> _syncTracking() async {
    final session = ref.read(sessionProvider);
    if (session.status == SessionStatus.authenticated && session.device == DeviceApproval.error) {
      // The approval check failed earlier; without this it is only repeated when the app is opened.
      await ref.read(sessionProvider.notifier).refreshDevice();
      if (!mounted) return;
    }
    if (!_trackingReady) return;
    final tracking = ref.read(trackingProvider.notifier);
    try {
      // Every time, so a day off added or removed by the office takes effect within a minute.
      await tracking.refreshSchedule();
      final onScreen = WidgetsBinding.instance.lifecycleState == AppLifecycleState.resumed;
      await tracking.applySchedule(foreground: onScreen);
      _askForSetup(onScreen);
    } catch (_) {
      // Location platform unavailable: the Location screen shows why when Start is pressed.
    }
  }

  /// Once per app start, takes the representative to the screen that asks for the missing
  /// permission.
  void _askForSetup(bool onScreen) {
    final tracking = ref.read(trackingProvider);
    final access = tracking.access;
    final complete = access == LocationAccess.always && tracking.canStartByItself;
    if (!onScreen || _askedForSetup || access == LocationAccess.unknown || complete) return;
    _askedForSetup = true;
    ref.read(routerProvider).go('/location');
  }

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    Future.microtask(() => ref.read(sessionProvider.notifier).restore());
    // Starts watching the network; sends waiting documents on sign-in and reconnect.
    ref.read(syncCoordinatorProvider);
    ref.listenManual(
      sessionProvider.select((s) => s.status == SessionStatus.authenticated && s.deviceActive),
      (_, ready) {
        if (ready) _syncTracking();
      },
    );
    // Signed out, or the sign-in expired while the app was closed: remove the notification.
    ref.listenManual(sessionProvider.select((s) => s.status), (_, status) {
      if (status == SessionStatus.unauthenticated) ref.read(trackingHostProvider).stop();
    });
    _trackingTimer = Timer.periodic(const Duration(minutes: 1), (_) => _syncTracking());
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _trackingTimer?.cancel();
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.detached) {
      // The screen was closed while the tracking service keeps the app running.
      ref.read(trackingProvider.notifier).restartStream().ignore();
    }
    if (state == AppLifecycleState.resumed) {
      final session = ref.read(sessionProvider);
      if (session.status == SessionStatus.authenticated) {
        ref.read(sessionProvider.notifier).refreshDevice();
        // Re-send invoices and collections the server has not confirmed (same id, same payload).
        ref.read(syncCoordinatorProvider.notifier).syncNow().ignore();
        _syncTracking();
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
