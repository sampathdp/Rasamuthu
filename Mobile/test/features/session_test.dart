import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/auth/secure_store.dart';
import 'package:rasamuthu_erp_mobile/core/errors/api_exception.dart';
import 'package:rasamuthu_erp_mobile/core/providers.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/data/auth_models.dart';

import '../support/fake_api.dart';

void main() {
  test('with no connection at start-up, an approved device with a saved download stays signed in', () async {
    final online = FakeApi();
    stubSignIn(online);
    final store = MemorySecureStore();
    final first = makeContainer(online, store: store);
    await first.read(sessionProvider.notifier).login('nimal', 'p@ss');
    // The morning download (any content) marks this phone as ready to work offline.
    await first.read(snapshotStoreProvider).save({'business_date': '2026-12-15'});
    final dbSnapshot = first.read(snapshotStoreProvider);

    final offline = FakeApi()
      ..on('GET', 'auth/me', (_) => const FakeReply.network())
      ..on('POST', 'mobile/devices', (_) => const FakeReply.network());
    final second = makeContainer(offline, store: store, overrides: [snapshotStoreProvider.overrideWithValue(dbSnapshot)]);
    await second.read(sessionProvider.notifier).restore();

    final s = second.read(sessionProvider);
    expect(s.status, SessionStatus.authenticated);
    expect(s.user!.name, 'Nimal Perera');
    expect(s.deviceActive, isTrue);
    expect(s.can('sales.invoices.create'), isTrue);
    expect(s.needsDeviceGate, isFalse);
  });

  test('a weak signal during device registration does not cancel the saved approval', () async {
    for (final reply in [const FakeReply.network(), const FakeReply(502, 'Bad gateway')]) {
      final online = FakeApi();
      stubSignIn(online);
      final store = MemorySecureStore();
      final first = makeContainer(online, store: store);
      await first.read(sessionProvider.notifier).login('nimal', 'p@ss');
      final saved = first.read(snapshotStoreProvider);

      // The profile loads, then the signal drops before the device answer arrives.
      final weak = FakeApi();
      stubSignIn(weak);
      weak.on('POST', 'mobile/devices', (_) => reply);
      final second = makeContainer(weak, store: store, overrides: [snapshotStoreProvider.overrideWithValue(saved)]);
      await second.read(sessionProvider.notifier).restore();
      expect(second.read(sessionProvider).deviceActive, isTrue, reason: 'tracking and billing keep working');

      // The next start, fully offline, still finds an approved phone.
      final offline = FakeApi()..on('GET', 'auth/me', (_) => reply);
      final third = makeContainer(offline, store: store, overrides: [snapshotStoreProvider.overrideWithValue(saved)]);
      await third.read(sessionProvider.notifier).restore();
      expect(third.read(sessionProvider).status, SessionStatus.authenticated);
      expect(third.read(sessionProvider).deviceActive, isTrue);
    }
  });

  test('a device the server reports as blocked is not kept active by the saved approval', () async {
    final online = FakeApi();
    stubSignIn(online);
    final store = MemorySecureStore();
    final first = makeContainer(online, store: store);
    await first.read(sessionProvider.notifier).login('nimal', 'p@ss');
    final saved = first.read(snapshotStoreProvider);

    final blocked = FakeApi();
    stubSignIn(blocked, deviceStatus: 'blocked');
    final second = makeContainer(blocked, store: store, overrides: [snapshotStoreProvider.overrideWithValue(saved)]);
    await second.read(sessionProvider.notifier).restore();
    expect(second.read(sessionProvider).deviceActive, isFalse);
  });

  test('with no connection and no saved download the login screen is shown', () async {
    final store = MemorySecureStore();
    store.values[SecureKeys.accessToken] = '1|secret-token';
    final offline = FakeApi()..on('GET', 'auth/me', (_) => const FakeReply.network());
    final c = makeContainer(offline, store: store);
    await c.read(sessionProvider.notifier).restore();
    expect(c.read(sessionProvider).status, SessionStatus.unauthenticated);
  });

  test('login stores the token securely, never the password, and registers the device', () async {
    final api = FakeApi();
    stubSignIn(api, deviceStatus: 'pending');
    final store = MemorySecureStore();
    final c = makeContainer(api, store: store);

    await c.read(sessionProvider.notifier).login('nimal', 'p@ss');
    final s = c.read(sessionProvider);

    expect(s.status, SessionStatus.authenticated);
    expect(s.user!.name, 'Nimal Perera');
    expect(store.values[SecureKeys.accessToken], '1|secret-token');
    expect(store.values.values, isNot(contains('p@ss')));
    final login = api.calls('POST', 'auth/login').single.json;
    expect(login['device_name'], 'Test Phone (Rasamuthu Mobile)');
    expect(login['device_identifier'], testDevice.identifier);
    final reg = api.calls('POST', 'mobile/devices').single.json;
    expect(reg['platform'], 'android');
    expect(s.device, DeviceApproval.pending);
    expect(s.deviceId, '01JDEVICE00000000000000000');
    expect(s.needsDeviceGate, isTrue);
  });

  test('an administrator-set password must be changed before the device is registered', () async {
    final api = FakeApi();
    stubSignIn(api);
    final firstLogin = {
      'data': {
        'token_type': 'Bearer',
        'access_token': '1|secret-token',
        'user': userJson(mustChangePassword: true),
        'permissions': repPermissions,
      }
    };
    api.reply('POST', 'auth/login', 200, firstLogin);
    api.reply('POST', 'auth/change-password', 200, {'data': {'password_changed': true}});
    final c = makeContainer(api);

    await c.read(sessionProvider.notifier).login('nimal', 'Temp-Passw0rd-1');

    expect(c.read(sessionProvider).needsPasswordChange, isTrue);
    expect(c.read(sessionProvider).needsDeviceGate, isFalse);
    expect(api.calls('POST', 'mobile/devices'), isEmpty);

    await c.read(sessionProvider.notifier).changePassword(currentPassword: 'Temp-Passw0rd-1', newPassword: 'Own-Passw0rd-22');

    final body = api.calls('POST', 'auth/change-password').single.json;
    expect(body['current_password'], 'Temp-Passw0rd-1');
    expect(body['password'], 'Own-Passw0rd-22');
    expect(body['password_confirmation'], 'Own-Passw0rd-22');
    expect(c.read(sessionProvider).needsPasswordChange, isFalse);
    expect(api.calls('POST', 'mobile/devices'), hasLength(1));
    expect(c.read(sessionProvider).deviceActive, isTrue);
  });

  test('wrong credentials surface INVALID_CREDENTIALS and keep the user signed out', () async {
    final api = FakeApi();
    api.reply('POST', 'auth/login', 401, {'message': 'The username or password is incorrect.', 'error': {'code': 'INVALID_CREDENTIALS'}});
    final c = makeContainer(api);
    c.read(sessionProvider.notifier).state = const SessionState(status: SessionStatus.unauthenticated);

    await expectLater(c.read(sessionProvider.notifier).login('x', 'y'),
        throwsA(isA<ApiException>().having((e) => e.code, 'code', 'INVALID_CREDENTIALS')));
    expect(c.read(sessionProvider).status, SessionStatus.unauthenticated);
  });

  test('a stored token is restored through auth/me (token persistence)', () async {
    final api = FakeApi();
    stubSignIn(api);
    final store = MemorySecureStore()..values[SecureKeys.accessToken] = '1|secret-token';
    final c = makeContainer(api, store: store);

    await c.read(sessionProvider.notifier).restore();

    expect(c.read(sessionProvider).status, SessionStatus.authenticated);
    expect(api.calls('GET', 'auth/me').single.headers['Authorization'], 'Bearer 1|secret-token');
    expect(c.read(sessionProvider).deviceActive, isTrue);
  });

  test('an expired token stored locally is discarded without calling the server', () async {
    final api = FakeApi();
    final store = MemorySecureStore()
      ..values[SecureKeys.accessToken] = 'old'
      ..values[SecureKeys.tokenExpiresAt] = DateTime.now().toUtc().subtract(const Duration(minutes: 1)).toIso8601String();
    final c = makeContainer(api, store: store);

    await c.read(sessionProvider.notifier).restore();

    expect(c.read(sessionProvider).status, SessionStatus.unauthenticated);
    expect(api.requests, isEmpty);
    expect(store.values.containsKey(SecureKeys.accessToken), isFalse);
  });

  test('a token revoked on the server (401) ends the session with a notice', () async {
    final api = FakeApi();
    api.reply('GET', 'auth/me', 401, {'message': 'Unauthenticated.', 'error': {'code': 'UNAUTHENTICATED'}});
    final store = MemorySecureStore()..values[SecureKeys.accessToken] = 'revoked';
    final c = makeContainer(api, store: store);

    await c.read(sessionProvider.notifier).restore();

    final s = c.read(sessionProvider);
    expect(s.status, SessionStatus.unauthenticated);
    expect(s.expiredNotice, isTrue);
    expect(store.values.containsKey(SecureKeys.accessToken), isFalse);
  });

  test('any 401 during use signs the user out (unauthorized access)', () async {
    final api = FakeApi();
    stubSignIn(api);
    final store = MemorySecureStore();
    final c = makeContainer(api, store: store);
    await c.read(sessionProvider.notifier).login('nimal', 'p');
    api.reply('GET', 'master-data/customers', 401, {'message': 'Unauthenticated.', 'error': {'code': 'UNAUTHENTICATED'}});

    await expectLater(c.read(apiClientProvider).getData('master-data/customers'), throwsA(isA<ApiException>()));
    await Future<void>.delayed(Duration.zero);

    expect(c.read(sessionProvider).status, SessionStatus.unauthenticated);
    expect(store.values.containsKey(SecureKeys.accessToken), isFalse);
  });

  test('logout revokes the token on the server and removes it locally', () async {
    final api = FakeApi();
    stubSignIn(api);
    final store = MemorySecureStore();
    final c = makeContainer(api, store: store);
    await c.read(sessionProvider.notifier).login('nimal', 'p');

    await c.read(sessionProvider.notifier).logout();

    expect(api.calls('POST', 'auth/logout'), hasLength(1));
    expect(store.values.containsKey(SecureKeys.accessToken), isFalse);
    expect(c.read(sessionProvider).status, SessionStatus.unauthenticated);
  });

  test('logout still clears the token when offline', () async {
    final api = FakeApi();
    stubSignIn(api);
    final store = MemorySecureStore();
    final c = makeContainer(api, store: store);
    await c.read(sessionProvider.notifier).login('nimal', 'p');
    api.on('POST', 'auth/logout', (_) => const FakeReply.network());

    await c.read(sessionProvider.notifier).logout();

    expect(store.values.containsKey(SecureKeys.accessToken), isFalse);
  });

  test('a user without mobile.sync is not registered as a device', () async {
    final api = FakeApi();
    stubSignIn(api);
    api.reply('POST', 'auth/login', 200, {
      'data': {'access_token': 't', 'user': userJson(), 'permissions': ['master_data.customers.view']}
    });
    final c = makeContainer(api);

    await c.read(sessionProvider.notifier).login('viewer', 'p');

    expect(c.read(sessionProvider).device, DeviceApproval.notPermitted);
    expect(api.calls('POST', 'mobile/devices'), isEmpty);
  });
}
