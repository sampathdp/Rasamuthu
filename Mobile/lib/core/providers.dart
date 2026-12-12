import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../features/authentication/data/auth_repository.dart';
import '../features/authentication/application/session_controller.dart';
import 'api/api_client.dart';
import 'auth/secure_store.dart';
import 'config/app_config.dart';
import 'device/device_identity.dart';
import 'storage/local_db.dart';

/// Root dependencies. Tests override these with fakes.
final secureStoreProvider = Provider<SecureStore>((ref) => FlutterSecureStore());

final tokenStoreProvider = Provider<TokenStore>((ref) => TokenStore(ref.watch(secureStoreProvider)));

final deviceIdentityProvider =
    Provider<DeviceIdentity>((ref) => PlatformDeviceIdentity(ref.watch(secureStoreProvider)));

final baseUrlProvider = Provider<String>((ref) => AppConfig.apiBaseUrl);

final apiClientProvider = Provider<ApiClient>((ref) {
  final tokens = ref.watch(tokenStoreProvider);
  return ApiClient(
    baseUrl: ref.watch(baseUrlProvider),
    tokenProvider: tokens.read,
    onUnauthenticated: () => ref.read(sessionProvider.notifier).handleUnauthenticated(),
  );
});

final localDbProvider = Provider<LocalDb>((ref) => LocalDb.instance);

final authRepositoryProvider =
    Provider<AuthRepository>((ref) => AuthRepository(ref.watch(apiClientProvider), ref.watch(deviceIdentityProvider)));
