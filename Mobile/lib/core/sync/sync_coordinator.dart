import 'dart:async';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../features/authentication/application/session_controller.dart';
import '../../features/authentication/data/auth_models.dart';
import '../../features/collections/data/collection_repository.dart';
import '../../features/customers/data/customer_repository.dart';
import '../../features/invoices/data/invoice_outbox.dart';
import '../../features/location/application/tracking_controller.dart';
import '../../features/location/data/gps_store.dart';
import '../offline/invoice_numbers.dart';
import '../providers.dart';
import '../offline/snapshot_controller.dart';

/// Whether the phone has a network the app can use.
///
/// `online` means Wi-Fi, mobile data, Ethernet or VPN is up. It does not prove the server is
/// reachable: a sync attempt that fails with a network error marks the state [offline] until
/// the platform reports a network change or a later attempt succeeds.
enum NetworkStatus { unknown, online, offline }

/// Platform network changes. Tests override this with a fake stream.
final connectivityStreamProvider = Provider<Stream<List<ConnectivityResult>>>((ref) => Connectivity().onConnectivityChanged);

final connectivityCheckProvider = Provider<Future<List<ConnectivityResult>> Function()>((ref) => Connectivity().checkConnectivity);

bool _hasNetwork(List<ConnectivityResult> results) => results.any((r) => r != ConnectivityResult.none);

class SyncState {
  const SyncState({this.network = NetworkStatus.unknown, this.running = false, this.pending = 0, this.lastSyncAt, this.lastError});

  final NetworkStatus network;
  final bool running;

  /// Customers, invoices, collections and returns saved on the phone that the server has not confirmed.
  final int pending;
  final DateTime? lastSyncAt;
  final String? lastError;

  bool get offline => network == NetworkStatus.offline;

  SyncState copyWith({NetworkStatus? network, bool? running, int? pending, DateTime? lastSyncAt, String? lastError, bool clearError = false}) => SyncState(
    network: network ?? this.network,
    running: running ?? this.running,
    pending: pending ?? this.pending,
    lastSyncAt: lastSyncAt ?? this.lastSyncAt,
    lastError: clearError ? null : (lastError ?? this.lastError),
  );
}

/// Sends unconfirmed invoices, collections and GPS points to the server automatically:
/// when the network comes back, when the user signs in, when the app returns to the
/// foreground, and every [interval] while something is still waiting.
///
/// Every send goes through the outboxes, which reuse the same client transaction id and
/// payload, so automatic retries can never create a document twice.
class SyncCoordinator extends Notifier<SyncState> {
  static Duration interval = const Duration(minutes: 2);

  /// How often an open, online app re-checks the saved copy (history is itself limited to every 10 minutes). Zero turns it off, as tests do.
  static Duration refreshInterval = const Duration(minutes: 10);

  StreamSubscription<List<ConnectivityResult>>? _sub;
  Timer? _timer;
  Timer? _refreshTimer;
  Future<void>? _running;

  /// Last platform report: false only when the phone has no network interface at all.
  bool? _platformOnline;

  @override
  SyncState build() {
    ref.onDispose(() {
      _sub?.cancel();
      _timer?.cancel();
      _refreshTimer?.cancel();
    });
    // Keeps the offline copy fresh while the app stays open and online.
    if (refreshInterval > Duration.zero) {
      _refreshTimer = Timer.periodic(refreshInterval, (_) {
        if (_platformOnline != false) syncNow().ignore();
      });
    }
    _sub = ref.read(connectivityStreamProvider).listen(_onConnectivity, onError: (_) {});
    Future.microtask(() async {
      try {
        _onConnectivity(await ref.read(connectivityCheckProvider)());
      } catch (_) {
        // Platform channel unavailable (tests); stay unknown.
      }
    });
    // Sync right after sign-in, or when a restored session becomes usable.
    ref.listen(sessionProvider.select((s) => s.status == SessionStatus.authenticated && s.deviceActive), (prev, next) {
      if (next && prev != true) syncNow();
    });
    return const SyncState();
  }

  /// Tries again after [interval] while documents wait or the last attempt failed with the
  /// phone still on a network (server down, captive Wi-Fi). With no network at all, the
  /// reconnect event triggers the next attempt instead.
  void _scheduleRetry() {
    _timer?.cancel();
    _timer = null;
    if (state.pending == 0 && !state.offline) return;
    _timer = Timer(interval, () {
      _timer = null;
      if (_platformOnline != false) syncNow();
    });
  }

  void _onConnectivity(List<ConnectivityResult> results) {
    final online = _hasNetwork(results);
    final was = state.network;
    _platformOnline = online;
    state = state.copyWith(network: online ? NetworkStatus.online : NetworkStatus.offline);
    if (online && was != NetworkStatus.online) syncNow();
  }

  bool get _allowed {
    final s = ref.read(sessionProvider);
    return s.status == SessionStatus.authenticated && s.deviceActive && s.can(Perm.mobileSync);
  }

  /// Sends everything waiting. Concurrent calls join the running sync.
  Future<void> syncNow() => _running ??= _sync().whenComplete(() => _running = null);

  Future<void> _sync() async {
    if (!_allowed || _platformOnline == false) return;
    state = state.copyWith(running: true);
    final customers = ref.read(customerOutboxProvider);
    final invoices = ref.read(invoiceOutboxProvider);
    final receipts = ref.read(receiptOutboxProvider);
    final returns = ref.read(returnOutboxProvider);
    final locations = ref.read(customerLocationOutboxProvider);
    String? error;
    var networkFailed = false;
    try {
      // Customers first: the documents made for them wait until the server knows them.
      for (final outbox in [customers, locations, invoices, receipts, returns]) {
        final result = await outbox.retryPendingDetailed();
        if (result.transportError != null) {
          error = result.transportError!.userMessage;
          networkFailed = networkFailed || result.networkFailure;
        }
      }
      // Nothing lists these: a refused one is dropped, and the next bill asks again.
      for (final entry in await locations.list(status: OutboxStatus.rejected)) {
        await locations.discardRejected(entry.clientTransactionId);
      }
      // Asked from the store: the tracking state may still count a previous user's points.
      if (!networkFailed && await ref.read(gpsStoreProvider).pendingCount() > 0) {
        await ref.read(trackingProvider.notifier).uploadNow();
      }
      // First connection of the day: download customers, prices and stock for offline billing.
      // After the outboxes, so bills made offline are on the server before stock is read.
      // Also when a customer added here was confirmed, to replace the phone's own copy of it.
      if (!networkFailed) await ref.read(snapshotControllerProvider.notifier).refresh(force: await _hasConfirmedCustomer(customers));
      // Saved invoices and receipts for the dashboard and lists while offline. Best effort.
      if (!networkFailed) await ref.read(historyCacheProvider).refresh().catchError((_) {});
      // Keep a stock of invoice numbers on the phone for the next time the signal drops.
      if (!networkFailed) await ref.read(invoiceNumbersProvider).topUp();
    } catch (e) {
      error = '$e';
    } finally {
      ref.invalidate(unsentCustomersProvider);
      ref.invalidate(unsentCustomerProvider);
      ref.invalidate(unconfirmedInvoicesProvider);
      ref.invalidate(unconfirmedReceiptsProvider);
      ref.invalidate(unconfirmedReturnsProvider);
      final pending = (await customers.list(status: OutboxStatus.pending)).length + (await invoices.list(status: OutboxStatus.pending)).length + (await receipts.list(status: OutboxStatus.pending)).length + (await returns.list(status: OutboxStatus.pending)).length + (await locations.list(status: OutboxStatus.pending)).length;
      state = state.copyWith(
        running: false,
        pending: pending,
        lastSyncAt: error == null ? DateTime.now() : null,
        lastError: error,
        clearError: error == null,
        network: networkFailed ? NetworkStatus.offline : (error == null ? NetworkStatus.online : null),
      );
      _scheduleRetry();
    }
  }

  /// The saved copy still holds a customer as added on this phone that the server now has.
  Future<bool> _hasConfirmedCustomer(InvoiceOutbox customers) async {
    final own = (await ref.read(snapshotStoreProvider).list('customers')).where((c) => c['unsent'] == true);
    if (own.isEmpty) return false;
    final waiting = {for (final e in await customers.unconfirmed()) e.serverId};
    return own.any((c) => !waiting.contains(c['id']));
  }
}

final syncCoordinatorProvider = NotifierProvider<SyncCoordinator, SyncState>(SyncCoordinator.new);
