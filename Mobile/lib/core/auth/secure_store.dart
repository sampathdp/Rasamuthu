import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Key-value store for secrets. Backed by Android Keystore through flutter_secure_storage.
/// Passwords are never stored; only the API token, its expiry and the device identifier.
abstract class SecureStore {
  Future<String?> read(String key);
  Future<void> write(String key, String value);
  Future<void> delete(String key);
}

class FlutterSecureStore implements SecureStore {
  FlutterSecureStore([FlutterSecureStorage? storage]) : _storage = storage ?? const FlutterSecureStorage();

  final FlutterSecureStorage _storage;

  @override
  Future<String?> read(String key) => _storage.read(key: key);

  @override
  Future<void> write(String key, String value) => _storage.write(key: key, value: value);

  @override
  Future<void> delete(String key) => _storage.delete(key: key);
}

/// In-memory store used by tests.
class MemorySecureStore implements SecureStore {
  final Map<String, String> values = {};

  @override
  Future<String?> read(String key) async => values[key];

  @override
  Future<void> write(String key, String value) async => values[key] = value;

  @override
  Future<void> delete(String key) async => values.remove(key);
}

class SecureKeys {
  static const accessToken = 'auth.access_token';
  static const tokenExpiresAt = 'auth.expires_at';
  static const deviceIdentifier = 'device.identifier';
}

/// Holds the bearer token, cached in memory after the first read.
class TokenStore {
  TokenStore(this._store);

  final SecureStore _store;
  String? _cached;
  bool _loaded = false;

  Future<String?> read() async {
    if (!_loaded) {
      _cached = await _store.read(SecureKeys.accessToken);
      _loaded = true;
      final expires = DateTime.tryParse(await _store.read(SecureKeys.tokenExpiresAt) ?? '');
      if (_cached != null && expires != null && expires.isBefore(DateTime.now().toUtc())) {
        await clear();
      }
    }
    return _cached;
  }

  Future<void> save(String token, String? expiresAt) async {
    _cached = token;
    _loaded = true;
    await _store.write(SecureKeys.accessToken, token);
    if (expiresAt != null) {
      await _store.write(SecureKeys.tokenExpiresAt, expiresAt);
    } else {
      await _store.delete(SecureKeys.tokenExpiresAt);
    }
  }

  Future<void> clear() async {
    _cached = null;
    _loaded = true;
    await _store.delete(SecureKeys.accessToken);
    await _store.delete(SecureKeys.tokenExpiresAt);
  }
}
