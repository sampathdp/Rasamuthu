import 'dart:async';

import 'package:geolocator/geolocator.dart';
import 'package:permission_handler/permission_handler.dart' as ph;

/// Location permission as the app reasons about it.
enum LocationAccess { unknown, servicesDisabled, denied, deniedForever, whileInUse, always }

class LocationFix {
  const LocationFix({
    required this.latitude,
    required this.longitude,
    required this.timestamp,
    this.accuracy,
    this.speed,
    this.heading,
  });

  final double latitude;
  final double longitude;
  final DateTime timestamp;
  final double? accuracy;
  final double? speed;
  final double? heading;
}

/// Thin wrapper over geolocator / permission_handler so the controller can be tested.
abstract class LocationPlatform {
  Future<LocationAccess> check();
  Future<LocationAccess> requestForeground();
  Future<bool> requestNotifications();

  /// "Allow all the time". Android opens the app's location settings for this.
  Future<void> requestBackground();

  /// Stops battery saving from closing the app during working hours.
  Future<void> requestBatteryExemption();
  Future<bool> openAppSettings();
  Future<bool> openLocationSettings();

  /// One fresh position. Throws when none arrives in time.
  Future<LocationFix> current();

  /// Starts position updates. The notification and keeping the app alive are the job of
  /// `TrackingHost`.
  Stream<LocationFix> positions({required Duration interval, required int distanceFilterMeters});
}

class GeolocatorPlatformImpl implements LocationPlatform {
  @override
  Future<LocationAccess> check() async {
    if (!await Geolocator.isLocationServiceEnabled()) return LocationAccess.servicesDisabled;
    return _map(await Geolocator.checkPermission());
  }

  @override
  Future<LocationAccess> requestForeground() async {
    if (!await Geolocator.isLocationServiceEnabled()) return LocationAccess.servicesDisabled;
    return _map(await Geolocator.requestPermission());
  }

  @override
  Future<bool> requestNotifications() async {
    try {
      var status = await ph.Permission.notification.status;
      if (!status.isGranted) status = await ph.Permission.notification.request();
      return status.isGranted || status.isLimited;
    } catch (_) {
      // No screen to ask from (started by the alarm).
      return false;
    }
  }

  @override
  Future<void> requestBackground() async {
    await ph.Permission.locationAlways.request();
  }

  @override
  Future<void> requestBatteryExemption() async {
    await ph.Permission.ignoreBatteryOptimizations.request();
  }

  @override
  Future<bool> openAppSettings() => Geolocator.openAppSettings();

  @override
  Future<bool> openLocationSettings() => Geolocator.openLocationSettings();

  @override
  Future<LocationFix> current() async => _fix(await Geolocator.getCurrentPosition(
        // Same Android LocationManager as tracking, see [positions].
        locationSettings: AndroidSettings(accuracy: LocationAccuracy.high, forceLocationManager: true, timeLimit: const Duration(seconds: 30)),
      ));

  static LocationFix _fix(Position p) => LocationFix(
        latitude: p.latitude,
        longitude: p.longitude,
        timestamp: p.timestamp.toUtc(),
        accuracy: p.accuracy,
        speed: p.speed >= 0 ? p.speed : null,
        heading: p.heading >= 0 ? p.heading : null,
      );

  @override
  Stream<LocationFix> positions({required Duration interval, required int distanceFilterMeters}) {
    final settings = AndroidSettings(
      accuracy: LocationAccuracy.high,
      distanceFilter: distanceFilterMeters,
      intervalDuration: interval,
      // Android's own LocationManager instead of the Google Play Services fused provider.
      // Found in live testing: when "Google Location Accuracy" is off (or on phones
      // without Play Services) the fused path reports "location service disabled" even
      // though location is on, and tracking never receives a fix.
      forceLocationManager: true,
    );
    return Geolocator.getPositionStream(locationSettings: settings).map(_fix);
  }

  static LocationAccess _map(LocationPermission p) => switch (p) {
        LocationPermission.denied => LocationAccess.denied,
        LocationPermission.deniedForever => LocationAccess.deniedForever,
        LocationPermission.whileInUse => LocationAccess.whileInUse,
        LocationPermission.always => LocationAccess.always,
        LocationPermission.unableToDetermine => LocationAccess.unknown,
      };
}
