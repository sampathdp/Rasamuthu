import 'dart:async';

import 'package:rasamuthu_erp_mobile/features/location/data/location_platform.dart';

class FakeLocationPlatform implements LocationPlatform {
  FakeLocationPlatform({this.access = LocationAccess.whileInUse, this.afterRequest});

  LocationAccess access;
  LocationAccess? afterRequest;
  final controller = StreamController<LocationFix>.broadcast();
  int streamsStarted = 0;
  int notificationRequests = 0;
  int foregroundRequests = 0;
  int batteryRequests = 0;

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
  Future<void> requestBatteryExemption() async => batteryRequests++;

  @override
  Future<bool> openAppSettings() async => true;

  @override
  Future<bool> openLocationSettings() async => true;

  @override
  Stream<LocationFix> positions({required Duration interval, required int distanceFilterMeters}) {
    streamsStarted++;
    return controller.stream;
  }

  bool get hasListener => controller.hasListener;
}
