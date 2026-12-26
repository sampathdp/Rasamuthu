import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/data/auth_models.dart';
import 'package:rasamuthu_erp_mobile/features/location/application/tracking_controller.dart';
import 'package:rasamuthu_erp_mobile/features/location/data/location_platform.dart';
import 'package:rasamuthu_erp_mobile/features/location/data/tracking_host.dart';
import 'package:rasamuthu_erp_mobile/features/location/domain/tracking_schedule.dart';

import '../support/fake_api.dart';
import '../support/fake_location.dart';

void main() {
  setUp(() => SharedPreferences.setMockInitialValues({}));

  // 07:30 Asia/Colombo is 02:00 UTC; 20:30 is 15:00 UTC.
  final morning = DateTime.utc(2026, 12, 21, 2);
  final evening = DateTime.utc(2026, 12, 21, 15);

  test('the window is 07:30 to 20:30 business time, except days off', () {
    const schedule = TrackingSchedule(daysOff: {'2026-12-22'});
    expect(schedule.allows(morning.subtract(const Duration(minutes: 1))), isFalse);
    expect(schedule.allows(morning), isTrue);
    expect(schedule.allows(evening.subtract(const Duration(minutes: 1))), isTrue);
    expect(schedule.allows(evening), isFalse);
    expect(schedule.allows(DateTime.utc(2026, 12, 22, 5)), isFalse);
  });

  ProviderContainer container(FakeApi api, FakeLocationPlatform platform, FakeHost host, DateTime Function() clock) {
    final c = makeContainer(api, overrides: [
      locationPlatformProvider.overrideWithValue(platform),
      trackingHostProvider.overrideWithValue(host),
      trackingClockProvider.overrideWithValue(clock),
    ]);
    c.read(sessionProvider.notifier).state = SessionState(
        status: SessionStatus.authenticated, permissions: repPermissions.toSet(), device: DeviceApproval.active);
    c.listen(trackingProvider, (_, _) {});
    return c;
  }

  FakeApi scheduleApi(List<String> daysOff) => FakeApi()
    ..on('GET', 'mobile/tracking-schedule', (_) => FakeReply(200, {
          'data': {'tracking_start': '07:30', 'tracking_end': '20:30', 'days_off': daysOff}
        }));

  test('tracking starts and stops by itself, also from the background', () async {
    var now = morning.subtract(const Duration(minutes: 1));
    final host = FakeHost();
    final c = container(scheduleApi([]), FakeLocationPlatform(access: LocationAccess.always), host, () => now);
    final ctrl = c.read(trackingProvider.notifier);
    bool tracking() => c.read(trackingProvider).isTracking;

    await ctrl.refreshSchedule();
    await ctrl.applySchedule(foreground: false);
    expect(tracking(), isFalse);
    expect(host.running, isFalse);
    expect(host.schedule, (450, 1230));

    now = morning;
    await ctrl.applySchedule(foreground: false);
    expect(tracking(), isTrue);
    expect(host.running, isTrue);

    now = evening;
    await ctrl.applySchedule(foreground: false);
    expect(tracking(), isFalse);
    expect(host.running, isFalse);
  });

  test('without "allow all the time" tracking only starts while the app is on screen', () async {
    final c = container(scheduleApi([]), FakeLocationPlatform(), FakeHost(), () => morning);
    final ctrl = c.read(trackingProvider.notifier);
    await ctrl.applySchedule(foreground: false);
    expect(c.read(trackingProvider).isTracking, isFalse);
    await ctrl.applySchedule();
    expect(c.read(trackingProvider).isTracking, isTrue);
    await ctrl.stop();
  });

  test('a stream that goes silent is restarted, one that delivers is not', () async {
    var now = morning;
    final platform = FakeLocationPlatform(access: LocationAccess.always);
    final c = container(scheduleApi([]), platform, FakeHost(), () => now);
    final ctrl = c.read(trackingProvider.notifier);
    await ctrl.applySchedule(foreground: false);
    expect(platform.streamsStarted, 1);

    now = morning.add(const Duration(seconds: 60));
    platform.controller.add(LocationFix(latitude: 6.9, longitude: 80.1, timestamp: now, accuracy: 10));
    await waitFor(() => c.read(trackingProvider).pendingCount == 1);
    now = morning.add(const Duration(seconds: 120));
    await ctrl.applySchedule(foreground: false);
    expect(platform.streamsStarted, 1);

    now = morning.add(const Duration(seconds: 150));
    await ctrl.applySchedule(foreground: false);
    expect(platform.streamsStarted, 2);
    expect(platform.hasListener, isTrue);

    // A running service may resume with "While using the app" only.
    platform.access = LocationAccess.whileInUse;
    now = morning.add(const Duration(seconds: 240));
    await ctrl.applySchedule(foreground: false);
    expect(platform.streamsStarted, 3);
    await ctrl.stop();
  });

  test('closing the screen restarts the stream once, and never after tracking stopped', () async {
    final platform = FakeLocationPlatform(access: LocationAccess.always);
    final c = container(scheduleApi([]), platform, FakeHost(), () => morning);
    final ctrl = c.read(trackingProvider.notifier);
    await ctrl.applySchedule();
    await Future.wait([ctrl.restartStream(), ctrl.restartStream()]);
    expect(platform.streamsStarted, 2);

    await Future.wait([ctrl.restartStream(), ctrl.stop()]);
    expect(platform.streamsStarted, 2);
    expect(platform.hasListener, isFalse);
    await ctrl.restartStream();
    expect(platform.streamsStarted, 2);
  });

  test('a day off records nothing, and removing it starts tracking again', () async {
    final daysOff = ['2026-12-21'];
    final host = FakeHost();
    final c = container(scheduleApi(daysOff), FakeLocationPlatform(access: LocationAccess.always), host, () => morning);
    final ctrl = c.read(trackingProvider.notifier);

    await ctrl.refreshSchedule();
    await ctrl.applySchedule(foreground: false);
    expect(c.read(trackingProvider).isTracking, isFalse);
    expect(host.text, contains('Day off'));
    expect(await ctrl.start(), isFalse);
    expect(c.read(trackingProvider).message, contains('day off'));

    daysOff.clear();
    await ctrl.refreshSchedule();
    await ctrl.applySchedule(foreground: false);
    expect(c.read(trackingProvider).isTracking, isTrue);
    await ctrl.stop();
  });

  test('setup asks for everything, and signing out removes the alarms', () async {
    final platform = FakeLocationPlatform(access: LocationAccess.denied, afterRequest: LocationAccess.whileInUse);
    final host = FakeHost();
    final api = scheduleApi([]);
    stubSignIn(api);
    final c = container(api, platform, host, () => morning);
    await c.read(trackingProvider.notifier).setUpPermissions();
    expect(platform.access, LocationAccess.always);
    expect(platform.exactAlarmRequests, 1);
    expect(platform.batteryRequests, 1);
    expect(c.read(trackingProvider).isTracking, isTrue);

    await c.read(sessionProvider.notifier).logout();
    await waitFor(() => host.disabled);
    expect(host.disabled, isTrue);
    expect(host.running, isFalse);
  });
}

class FakeHost implements TrackingHost {
  bool running = false;
  bool disabled = false;
  String? text;
  (int, int)? schedule;

  @override
  Future<void> setSchedule(int startMinute, int endMinute) async => schedule = (startMinute, endMinute);

  @override
  Future<void> start(String text) async {
    running = true;
    this.text = text;
  }

  @override
  Future<void> stop() async => running = false;

  @override
  Future<void> disable() async {
    disabled = true;
    running = false;
  }
}
