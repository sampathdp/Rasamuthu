import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../features/authentication/application/session_controller.dart';
import '../../features/authentication/data/auth_models.dart';
import '../../features/customers/data/customer_repository.dart';
import '../../features/invoices/data/invoice_outbox.dart';
import '../errors/api_exception.dart';
import '../providers.dart';
import '../utils/format.dart';
import '../utils/json.dart';

class SnapshotState {
  const SnapshotState({this.downloading = false, this.downloadedAt, this.businessDate, this.error, this.loaded = false});

  final bool downloading;

  /// When the saved copy was made by the server.
  final DateTime? downloadedAt;
  final String? businessDate;
  final String? error;

  /// True once the saved copy has been looked up (so "no copy yet" can be told from "unknown").
  final bool loaded;

  bool get hasCopy => businessDate != null;

  /// The saved copy is from an earlier day: prices and stock should be refreshed.
  bool get isStale => businessDate != todayColombo();

  SnapshotState copyWith({bool? downloading, DateTime? downloadedAt, String? businessDate, String? error, bool clearError = false, bool? loaded}) =>
      SnapshotState(
        downloading: downloading ?? this.downloading,
        downloadedAt: downloadedAt ?? this.downloadedAt,
        businessDate: businessDate ?? this.businessDate,
        error: clearError ? null : (error ?? this.error),
        loaded: loaded ?? this.loaded,
      );
}

/// Downloads the offline copy (`GET mobile/snapshot`): after sign-in, once a day on the first
/// connection of the day, when the app returns to the foreground, and on request.
class SnapshotController extends Notifier<SnapshotState> {
  Future<bool>? _running;

  @override
  SnapshotState build() {
    Future.microtask(_loadStatus);
    return const SnapshotState();
  }

  Future<void> _loadStatus() async {
    final store = ref.read(snapshotStoreProvider);
    state = state.copyWith(downloadedAt: await store.generatedAt(), businessDate: await store.businessDate(), loaded: true);
  }

  /// Downloads when there is no copy of today yet. Does nothing when a current copy exists
  /// unless [force] is set (the Refresh button).
  Future<bool> refresh({bool force = false}) {
    final session = ref.read(sessionProvider);
    if (session.status != SessionStatus.authenticated || !session.deviceActive || !session.can(Perm.mobileSync)) return Future.value(false);
    return _running ??= _download(force).whenComplete(() => _running = null);
  }

  Future<bool> _download(bool force) async {
    final store = ref.read(snapshotStoreProvider);
    if (!force && await store.businessDate() == todayColombo()) {
      await _loadStatus();
      return true;
    }
    state = state.copyWith(downloading: true, clearError: true);
    try {
      final device = await ref.read(deviceIdentityProvider).facts();
      final data = asMap(await ref.read(apiClientProvider).getData('mobile/snapshot', headers: {'X-Device-Id': device.identifier})) ?? const {};
      await store.save(data);

      // Customers added on this phone that the server does not have yet. One it already lists
      // (its reply was lost) keeps the server's copy.
      final known = {for (final c in await store.list('customers')) c['id']};
      for (final entry in await ref.read(customerOutboxProvider).unconfirmed()) {
        final customer = asMap(entry.summary['customer']);
        if (customer == null || known.contains(entry.serverId)) continue;
        await store.putCustomer(customer, opening: openingAmountOf(entry));
      }

      // Shop positions still waiting on this phone.
      for (final entry in await ref.read(customerLocationOutboxProvider).list(status: OutboxStatus.pending)) {
        final payload = asMap(jsonDecode(entry.payloadJson));
        if (payload != null) await store.setCustomerLocation('${payload['customer_id']}', '${payload['latitude']}', '${payload['longitude']}');
      }

      // The server does not know about bills still waiting on this phone: take them out of
      // the fresh stock again so the next bill does not oversell.
      final outbox = ref.read(invoiceOutboxProvider);
      for (final entry in await outbox.list(status: OutboxStatus.pending)) {
        final payload = asMap(jsonDecode(entry.payloadJson));
        if (payload != null) await store.applyOfflineInvoice(payload, netTotal: asString(entry.summary['owed_preview'] ?? entry.summary['net_preview']));
      }

      state = state.copyWith(downloading: false, downloadedAt: await store.generatedAt(), businessDate: await store.businessDate(), loaded: true);
      return true;
    } on ApiException catch (e) {
      state = state.copyWith(downloading: false, error: e.userMessage);
      return false;
    } catch (e) {
      state = state.copyWith(downloading: false, error: '$e');
      return false;
    }
  }
}

final snapshotControllerProvider = NotifierProvider<SnapshotController, SnapshotState>(SnapshotController.new);
