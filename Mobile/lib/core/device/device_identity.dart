import 'package:device_info_plus/device_info_plus.dart';
import 'package:package_info_plus/package_info_plus.dart';
import 'package:ulid/ulid.dart';

import '../auth/secure_store.dart';

/// Facts about this installation sent to `POST /mobile/devices`.
class DeviceFacts {
  const DeviceFacts({
    required this.identifier,
    required this.model,
    required this.osVersion,
    required this.appVersion,
  });

  /// Random, per-installation identifier (never a hardware id). Sent as `device_identifier`
  /// and as the `X-Device-Id` header on sync.
  final String identifier;
  final String model;
  final String osVersion;
  final String appVersion;

  String get deviceName => '$model (Wellawaya Mobile)';
}

abstract class DeviceIdentity {
  Future<DeviceFacts> facts();
}

class PlatformDeviceIdentity implements DeviceIdentity {
  PlatformDeviceIdentity(this._store);

  final SecureStore _store;
  DeviceFacts? _cached;

  @override
  Future<DeviceFacts> facts() async {
    if (_cached != null) return _cached!;
    var identifier = await _store.read(SecureKeys.deviceIdentifier);
    if (identifier == null || identifier.isEmpty) {
      identifier = 'android-${Ulid().toString()}';
      await _store.write(SecureKeys.deviceIdentifier, identifier);
    }
    var model = 'Android device';
    var os = '';
    try {
      final info = await DeviceInfoPlugin().androidInfo;
      model = '${info.manufacturer} ${info.model}'.trim();
      os = 'Android ${info.version.release}';
    } catch (_) {
      // Non-Android platform (tests, desktop): keep defaults.
    }
    var appVersion = '';
    try {
      final pkg = await PackageInfo.fromPlatform();
      appVersion = '${pkg.version}+${pkg.buildNumber}';
    } catch (_) {}
    return _cached = DeviceFacts(
      identifier: identifier,
      model: model.length > 100 ? model.substring(0, 100) : model,
      osVersion: os.length > 30 ? os.substring(0, 30) : os,
      appVersion: appVersion.length > 30 ? appVersion.substring(0, 30) : appVersion,
    );
  }
}

class FixedDeviceIdentity implements DeviceIdentity {
  FixedDeviceIdentity(this.value);

  final DeviceFacts value;

  @override
  Future<DeviceFacts> facts() async => value;
}
