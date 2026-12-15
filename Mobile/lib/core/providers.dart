import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../features/authentication/data/auth_repository.dart';
import '../features/authentication/application/session_controller.dart';
import 'api/api_client.dart';
import 'auth/secure_store.dart';
import 'config/app_config.dart';
import 'device/device_identity.dart';
import 'offline/history_cache.dart';
import 'offline/offline_resolver.dart';
import 'offline/snapshot_store.dart';
import 'storage/local_db.dart';
import 'sync/sync_coordinator.dart';

/// Root dependencies. Tests override these with fakes.
final secureStoreProvider = Provider<SecureStore>((ref) => FlutterSecureStore());

final tokenStoreProvider = Provider<TokenStore>((ref) => TokenStore(ref.watch(secureStoreProvider)));

final deviceIdentityProvider =
    Provider<DeviceIdentity>((ref) => PlatformDeviceIdentity(ref.watch(secureStoreProvider)));

final baseUrlProvider = Provider<String>((ref) => AppConfig.apiBaseUrl);

final localDbProvider = Provider<LocalDb>((ref) => LocalDb.instance);

/// The daily download kept on the phone for billing without a connection.
final snapshotStoreProvider = Provider<SnapshotStore>((ref) => SnapshotStore(ref.watch(localDbProvider)));

final apiClientProvider = Provider<ApiClient>((ref) {
  final tokens = ref.watch(tokenStoreProvider);
  final resolver = OfflineResolver(ref.watch(snapshotStoreProvider));
  return ApiClient(
    baseUrl: ref.watch(baseUrlProvider),
    tokenProvider: tokens.read,
    onUnauthenticated: () => ref.read(sessionProvider.notifier).handleUnauthenticated(),
  )
    ..offlineGet = resolver.get
    ..offlinePost = resolver.post
    ..knownOffline = () => ref.read(syncCoordinatorProvider).offline;
});

/// Recent invoices and receipts kept for offline use.
final historyCacheProvider = Provider<HistoryCache>((ref) => HistoryCache(ref.watch(apiClientProvider), ref.watch(snapshotStoreProvider)));

final authRepositoryProvider =
    Provider<AuthRepository>((ref) => AuthRepository(ref.watch(apiClientProvider), ref.watch(deviceIdentityProvider)));
