import 'dart:async';

import 'package:rasamuthu_erp_mobile/features/location/data/location_platform.dart';

class FakeLocationPlatform implements LocationPlatform {
  Duration? lastInterval;
  int? lastDistanceFilter;
  FakeLocationPlatform({this.access = LocationAccess.whileInUse, this.afterRequest});

  LocationAccess access;
  LocationAccess? afterRequest;
  final controller = StreamController<LocationFix>.broadcast();
  int streamsStarted = 0;
  int notificationRequests = 0;
  int foregroundRequests = 0;
  int batteryRequests = 0;
  int exactAlarmRequests = 0;
  bool startsByItself = true;

  @override
  Future<LocationAccess> check() async => access;

  @override
  Future<LocationAccess> requestForeground() async {
    foregroundRequests++;
    if (afterRequest != null) access = afterRequest!;
    return access;
  }

  @override
  Future<bool> requestNotifications() async {
    notificationRequests++;
    return true;
  }

  @override
  Future<void> requestBackground() async => access = LocationAccess.always;

  @override
  Future<void> requestExactAlarm() async => exactAlarmRequests++;

  @override
  Future<bool> canStartByItself() async => startsByItself;

  @override
  Future<void> openBatterySettings() async => batteryRequests++;

  @override
  Future<bool> openAppSettings() async => true;

  @override
  Future<bool> openLocationSettings() async => true;

  /// Answer of [current]; null means no signal.
  LocationFix? fix;

  @override
  Future<LocationFix> current() async => fix ?? (throw TimeoutException('No position'));

  @override
  Stream<LocationFix> positions({required Duration interval, required int distanceFilterMeters}) {
    lastInterval = interval;
    lastDistanceFilter = distanceFilterMeters;
    streamsStarted++;
    return controller.stream;
  }

  bool get hasListener => controller.hasListener;
}
