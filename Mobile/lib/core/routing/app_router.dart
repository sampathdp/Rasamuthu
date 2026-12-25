import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../features/authentication/application/session_controller.dart';
import '../../features/authentication/presentation/change_password_screen.dart';
import '../../features/authentication/presentation/device_gate_screen.dart';
import '../../features/authentication/presentation/login_screen.dart';
import '../../features/collections/presentation/collections_screen.dart';
import '../../features/collections/presentation/receipt_create_screen.dart';
import '../../features/invoices/data/invoice_models.dart';
import '../../features/customers/data/customer_models.dart';
import '../../features/customers/presentation/customer_detail_screen.dart';
import '../../features/customers/presentation/customer_form_screen.dart';
import '../../features/customers/presentation/customer_list_screen.dart';
import '../../features/customers/presentation/customer_map_screen.dart';
import '../../features/dashboard/presentation/dashboard_screen.dart';
import '../../features/invoices/presentation/invoice_create_screen.dart';
import '../../features/invoices/presentation/invoice_detail_screen.dart';
import '../../features/invoices/presentation/invoice_list_screen.dart';
import '../../features/invoices/presentation/return_create_screen.dart';
import '../../features/invoices/presentation/unlinked_return_screen.dart';
import '../../features/invoices/presentation/invoice_submission_screen.dart';
import '../../features/location/presentation/location_screen.dart';
import '../../features/products/presentation/product_detail_screen.dart';
import '../../features/products/presentation/product_list_screen.dart';
import '../../features/stock/presentation/loading_sheet_screen.dart';
import '../../features/stock/presentation/my_stock_screen.dart';
import '../../features/reports/presentation/daily_summary_screen.dart';
import '../../features/reports/presentation/period_report_screen.dart';
import '../../features/reports/presentation/item_sales_screen.dart';
import '../../features/reports/presentation/reports_screen.dart';
import '../../features/reports/presentation/sales_summary_screen.dart';
import '../../features/profile/presentation/more_screen.dart';
import '../../features/routes/today_route.dart';
import '../../features/authentication/presentation/splash_screen.dart';
import '../sync/sync_coordinator.dart';
import '../theme/app_theme.dart';

/// Bridges Riverpod session and splash changes to GoRouter's refresh.
class _SessionListenable extends ChangeNotifier {
  _SessionListenable(Ref ref) {
    ref.listen(sessionProvider, (_, _) => notifyListeners());
    ref.listen(splashCompleteProvider, (_, _) => notifyListeners());
  }
}

/// Cross-fade used when leaving the splash screen.
CustomTransitionPage<void> _fade(GoRouterState state, Widget child) => CustomTransitionPage(
      key: state.pageKey,
      transitionDuration: const Duration(milliseconds: 450),
      child: child,
      transitionsBuilder: (_, animation, _, child) => FadeTransition(opacity: animation, child: child),
    );

final routerProvider = Provider<GoRouter>((ref) {
  final refresh = _SessionListenable(ref);
  ref.onDispose(refresh.dispose);

  return GoRouter(
    initialLocation: '/home',
    refreshListenable: refresh,
    redirect: (context, state) {
      final s = ref.read(sessionProvider);
      final loc = state.matchedLocation;
      if (s.status == SessionStatus.unknown || !ref.read(splashCompleteProvider)) {
        return loc == '/splash' ? null : '/splash';
      }
      if (s.status == SessionStatus.unauthenticated) return loc == '/login' ? null : '/login';
      if (s.needsPasswordChange) return loc == '/password' ? null : '/password';
      if (s.needsDeviceGate) return loc == '/device' ? null : '/device';
      if (loc == '/login' || loc == '/splash' || loc == '/device' || loc == '/password') return '/home';
      return null;
    },
    routes: [
      GoRoute(path: '/splash', builder: (_, _) => const SplashScreen()),
      GoRoute(path: '/login', pageBuilder: (_, s) => _fade(s, const LoginScreen())),
      GoRoute(path: '/password', builder: (_, _) => const ChangePasswordScreen()),
      GoRoute(path: '/device', builder: (_, _) => const DeviceGateScreen()),
      StatefulShellRoute.indexedStack(
        builder: (context, state, shell) => _HomeShell(shell: shell),
        branches: [
          StatefulShellBranch(routes: [GoRoute(path: '/home', builder: (_, _) => const DashboardScreen())]),
          StatefulShellBranch(routes: [GoRoute(path: '/customers', builder: (_, _) => const CustomerListScreen())]),
          StatefulShellBranch(routes: [GoRoute(path: '/invoices', builder: (_, _) => const InvoiceListScreen())]),
          StatefulShellBranch(routes: [GoRoute(path: '/location', builder: (_, _) => const LocationScreen())]),
          StatefulShellBranch(routes: [GoRoute(path: '/more', builder: (_, _) => const MoreScreen())]),
        ],
      ),
      GoRoute(path: '/customers/new', builder: (_, _) => const CustomerFormScreen()),
      GoRoute(path: '/customers/map', builder: (_, s) => CustomerMapScreen(initialCustomerId: s.uri.queryParameters['id'])),
      GoRoute(path: '/customers/:id/edit', builder: (_, s) => CustomerFormScreen(customerId: s.pathParameters['id']!)),
      GoRoute(path: '/customers/:id', builder: (_, s) => CustomerDetailScreen(customerId: s.pathParameters['id']!)),
      GoRoute(path: '/reports', builder: (_, _) => const ReportsScreen()),
      GoRoute(path: '/reports/daily', builder: (_, _) => const PeriodReportScreen(monthly: false)),
      GoRoute(path: '/reports/monthly', builder: (_, _) => const PeriodReportScreen(monthly: true)),
      GoRoute(path: '/reports/item-sales', builder: (_, _) => const ItemSalesScreen()),
      GoRoute(path: '/reports/daily-summary', builder: (_, _) => const DailySummaryScreen()),
      GoRoute(path: '/reports/sales-summary', builder: (_, _) => const SalesSummaryScreen()),
      GoRoute(path: '/stock', builder: (_, _) => const MyStockScreen()),
      GoRoute(path: '/stock/sheets/:id', builder: (_, s) => LoadingSheetScreen(sheetId: s.pathParameters['id']!)),
      GoRoute(path: '/products', builder: (_, _) => const ProductListScreen()),
      GoRoute(path: '/products/:id', builder: (_, s) => ProductDetailScreen(productId: s.pathParameters['id']!)),
      GoRoute(path: '/invoices/new', builder: (_, s) => InvoiceCreateScreen(initialCustomer: s.extra is Customer ? s.extra as Customer : null)),
      GoRoute(
        path: '/invoices/outbox/:id',
        builder: (_, s) => InvoiceSubmissionScreen(clientTransactionId: s.pathParameters['id']!),
      ),
      GoRoute(path: '/returns/new', builder: (_, s) => UnlinkedReturnScreen(initialCustomer: s.extra is Customer ? s.extra as Customer : null)),
      GoRoute(path: '/invoices/:id/return', builder: (_, s) => ReturnCreateScreen(invoiceId: s.pathParameters['id']!)),
      GoRoute(path: '/invoices/:id', builder: (_, s) => InvoiceDetailScreen(invoiceId: s.pathParameters['id']!)),
      GoRoute(path: '/collections', builder: (_, _) => const CollectionsScreen()),
      GoRoute(path: '/collections/new', builder: (_, s) => ReceiptCreateScreen(
                initialCustomer: s.extra is Customer ? s.extra as Customer : null,
                invoice: s.extra is SalesInvoice ? s.extra as SalesInvoice : null,
              )),
      GoRoute(
        path: '/pick/customer',
        builder: (_, s) => CustomerListScreen(pickMode: true, todayRouteOnly: s.uri.queryParameters['route'] == 'today'),
      ),
      GoRoute(path: '/pick/product', builder: (_, _) => const ProductListScreen(pickMode: true)),
    ],
  );
});

class _HomeShell extends ConsumerStatefulWidget {
  const _HomeShell({required this.shell});

  final StatefulNavigationShell shell;

  @override
  ConsumerState<_HomeShell> createState() => _HomeShellState();
}

/// Asks for today's route when the app starts, and again on return to it on a later day.
class _HomeShellState extends ConsumerState<_HomeShell> with WidgetsBindingObserver {
  StatefulNavigationShell get shell => widget.shell;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    WidgetsBinding.instance.addPostFrameCallback((_) => _askRoute());
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) _askRoute();
  }

  void _askRoute() {
    if (mounted) askTodayRoute(context, ref);
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        body: shell,
        bottomNavigationBar: Column(mainAxisSize: MainAxisSize.min, children: [
          const _ConnectionBanner(),
          NavigationBar(
          selectedIndex: shell.currentIndex,
          onDestinationSelected: (i) => shell.goBranch(i, initialLocation: i == shell.currentIndex),
          destinations: const [
            NavigationDestination(icon: Icon(Icons.space_dashboard_outlined), selectedIcon: Icon(Icons.space_dashboard_rounded), label: 'Home'),
            NavigationDestination(icon: Icon(Icons.storefront_outlined), selectedIcon: Icon(Icons.storefront_rounded), label: 'Customers'),
            NavigationDestination(icon: Icon(Icons.receipt_long_outlined), selectedIcon: Icon(Icons.receipt_long_rounded), label: 'Invoices'),
            NavigationDestination(icon: Icon(Icons.location_on_outlined), selectedIcon: Icon(Icons.location_on_rounded), label: 'Location'),
            NavigationDestination(icon: Icon(Icons.more_horiz_rounded), label: 'More'),
          ],
        ),
        ]),
      );
}

/// Shows when the phone is offline or documents are waiting to reach the server.
class _ConnectionBanner extends ConsumerWidget {
  const _ConnectionBanner();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final sync = ref.watch(syncCoordinatorProvider);
    if (!sync.offline && sync.pending == 0) return const SizedBox.shrink();
    final waiting = sync.pending == 0
        ? ''
        : ' ${sync.pending} document${sync.pending == 1 ? '' : 's'} waiting to sync.';
    final text = sync.offline
        ? 'No connection. You can keep billing from the data saved this morning; bills are sent automatically when you are back online.$waiting'
        : 'Online.$waiting';
    final color = sync.offline ? AppColors.danger : AppColors.warning;
    return Material(
      color: color.withValues(alpha: 0.12),
      child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 2, 4, 2),
          child: Row(children: [
            Icon(sync.offline ? Icons.wifi_off_rounded : Icons.cloud_upload_outlined, size: 18, color: color),
            const SizedBox(width: 10),
            Expanded(child: Text(text, style: TextStyle(fontSize: 12.5, color: color))),
            sync.running
                ? const Padding(
                    padding: EdgeInsets.all(12),
                    child: SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2)),
                  )
                : TextButton(
                    onPressed: () => ref.read(syncCoordinatorProvider.notifier).syncNow(),
                    child: Text(sync.offline ? 'Retry' : 'Sync now'),
                  ),
          ]),
        ),
    );
  }
}
