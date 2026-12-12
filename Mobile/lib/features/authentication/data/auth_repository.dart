import '../../../core/api/api_client.dart';
import '../../../core/device/device_identity.dart';
import '../../../core/utils/json.dart';
import 'auth_models.dart';

class LoginResult {
  const LoginResult({required this.token, required this.expiresAt, required this.user, required this.permissions});

  final String token;
  final String? expiresAt;
  final AppUser user;
  final Set<String> permissions;
}

class MeResult {
  const MeResult({required this.user, required this.permissions, required this.isSuperAdministrator});

  final AppUser user;
  final Set<String> permissions;
  final bool isSuperAdministrator;
}

class DeviceRegistration {
  const DeviceRegistration({required this.deviceId, required this.status});

  /// Server ULID of the device (give it to the administrator for approval).
  final String deviceId;
  final DeviceApproval status;
}

/// Endpoints: `POST auth/login`, `GET auth/me`, `POST auth/logout`, `POST mobile/devices`.
class AuthRepository {
  AuthRepository(this._api, this._device);

  final ApiClient _api;
  final DeviceIdentity _device;

  Future<LoginResult> login(String login, String password) async {
    final facts = await _device.facts();
    final data = asMap(await _api.postData('auth/login', skipAuth: true, body: {
          'login': login.trim(),
          'password': password,
          'device_name': facts.deviceName,
          'device_identifier': facts.identifier,
        })) ??
        const {};
    return LoginResult(
      token: asString(data['access_token']) ?? '',
      expiresAt: asString(data['expires_at']),
      user: AppUser.fromJson(asMap(data['user']) ?? const {}),
      permissions: _perms(data['permissions']),
    );
  }

  Future<MeResult> me() async {
    final data = asMap(await _api.getData('auth/me')) ?? const {};
    return MeResult(
      user: AppUser.fromJson(asMap(data['user']) ?? const {}),
      permissions: _perms(data['permissions']),
      isSuperAdministrator: asBool(data['is_super_administrator']),
    );
  }

  Future<void> logout() => _api.postData('auth/logout');

  /// Registers or refreshes this device. Returns the current approval status.
  Future<DeviceRegistration> registerDevice() async {
    final facts = await _device.facts();
    final data = asMap(await _api.postData('mobile/devices', body: {
          'device_identifier': facts.identifier,
          'platform': 'android',
          'model': facts.model,
          if (facts.osVersion.isNotEmpty) 'os_version': facts.osVersion,
          if (facts.appVersion.isNotEmpty) 'app_version': facts.appVersion,
        })) ??
        const {};
    return DeviceRegistration(
      deviceId: asString(data['device_id']) ?? '',
      status: deviceApprovalFrom(asString(data['status'])),
    );
  }

  static Set<String> _perms(Object? v) => v is List ? v.map((e) => e.toString()).toSet() : <String>{};
}
