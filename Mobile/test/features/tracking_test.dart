import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/data/auth_models.dart';
import 'package:rasamuthu_erp_mobile/features/location/application/tracking_controller.dart';
import 'package:rasamuthu_erp_mobile/features/location/data/gps_store.dart';
import 'package:rasamuthu_erp_mobile/features/location/data/location_platform.dart';

import '../support/fake_api.dart';
import '../support/fake_location.dart';

Future<void> settle() async {
  for (var i = 0; i < 10; i++) {
    await Future<void>.delayed(const Duration(milliseconds: 5));
  }
}

ProviderContainer _container(FakeApi api, FakeLocationPlatform platform, {DeviceApproval device = DeviceApproval.active}) {
  final c = makeContainer(api, overrides: [locationPlatformProvider.overrideWithValue(platform)]);
  c.read(sessionProvider.notifier).state =
      SessionState(status: SessionStatus.authenticated, permissions: repPermissions.toSet(), device: device);
  c.listen(trackingProvider, (_, _) {});
  return c;
}

LocationFix _fix(DateTime t, {double lat = 6.734, double lng = 81.101}) =>
    LocationFix(latitude: lat, longitude: lng, timestamp: t, accuracy: 8.5, speed: 3.2, heading: 120.4);

void _ackAll(FakeApi api) {
  api.on('POST', 'mobile/sync', (r) {
    final item = (r.json['items'] as List).single as Map;
    return FakeReply(200, {
      'data': {
        'results': [
          {'client_transaction_id': item['client_transaction_id'], 'status': 'processed', 'server_reference': '1 point(s)'}
        ]
      }
    });
  });
}

void main() {
  setUp(() => SharedPreferences.setMockInitialValues({}));

  test('permission denied: tracking does not start and nothing is collected', () async {
    final platform = FakeLocationPlatform(access: LocationAccess.denied);
    final c = _container(FakeApi(), platform);
    final started = await c.read(trackingProvider.notifier).start();
    expect(started, isFalse);
    expect(platform.streamsStarted, 0);
    expect(c.read(trackingProvider).message, contains('permission is needed'));
  });

  test('permanently denied and services disabled have their own messages', () async {
    final p1 = FakeLocationPlatform(access: LocationAccess.deniedForever);
    final c1 = _container(FakeApi(), p1);
    await c1.read(trackingProvider.notifier).start();
    expect(c1.read(trackingProvider).message, contains('app settings'));

    final p2 = FakeLocationPlatform(access: LocationAccess.servicesDisabled);
    final c2 = _container(FakeApi(), p2);
    await c2.read(trackingProvider.notifier).start();
    expect(c2.read(trackingProvider).message, contains('turned off'));
    expect(p1.streamsStarted + p2.streamsStarted, 0);
  });

  test('permission request after explanation then start', () async {
    final platform = FakeLocationPlatform(access: LocationAccess.denied, afterRequest: LocationAccess.whileInUse);
    final api = FakeApi();
    _ackAll(api);
    final c = _container(api, platform);
    final ctrl = c.read(trackingProvider.notifier);
    expect(await ctrl.requestPermission(), LocationAccess.whileInUse);
    expect(await ctrl.start(), isTrue);
    expect(platform.notificationRequests, 1);
    expect(c.read(trackingProvider).isTracking, isTrue);
    await ctrl.stop();
  });

  test('an unapproved device cannot start tracking', () async {
    final platform = FakeLocationPlatform();
    final c = _container(FakeApi(), platform, device: DeviceApproval.pending);
    expect(await c.read(trackingProvider.notifier).start(), isFalse);
    expect(platform.streamsStarted, 0);
  });

  test('fixes are stored, respect the interval and are uploaded as gps_points', () async {
    final platform = FakeLocationPlatform();
    final api = FakeApi();
    // Offline while recording, so all points wait in the local queue.
    api.on('POST', 'mobile/sync', (_) => const FakeReply.network());
    final c = _container(api, platform);
    final ctrl = c.read(trackingProvider.notifier);
    await ctrl.setInterval(60);
    await ctrl.start();
    await waitFor(() => !c.read(trackingProvider).uploading); // initial upload on Start has finished
    final t0 = DateTime.now().toUtc();
    platform.controller.add(_fix(t0));
    platform.controller.add(_fix(t0.add(const Duration(seconds: 10)))); // too soon: not stored
    platform.controller.add(_fix(t0.add(const Duration(seconds: 61)), lat: 6.735));
    await settle();
    await waitFor(() => c.read(trackingProvider).pendingCount == 2);
    expect(c.read(trackingProvider).pendingCount, 2);
    _ackAll(api);

    await waitFor(() => !c.read(trackingProvider).uploading);
    await ctrl.uploadNow();

    final sync = api.calls('POST', 'mobile/sync').last;
    final item = (sync.json['items'] as List).single as Map;
    expect(item['type'], 'gps_points');
    final points = (item['payload'] as Map)['points'] as List;
    expect(points, hasLength(2));
    final first = points.first as Map;
    expect((first['client_point_id'] as String).length, 26);
    expect(first['heading_degrees'], 120);
    expect(first['event_type'], 'track');
    expect(first.keys, containsAll(['latitude', 'longitude', 'accuracy_meters', 'speed_mps', 'recorded_at']));
    expect(c.read(trackingProvider).pendingCount, 0);
    expect(c.read(trackingProvider).lastUploadAt, isNotNull);
    expect(c.read(trackingProvider).connection, NetState.online);
    await ctrl.stop();
  });

  test('the phone is asked for positions often enough for satellite-only fixes, whatever the saving interval', () async {
    final platform = FakeLocationPlatform();
    final api = FakeApi();
    _ackAll(api);
    final c = _container(api, platform);
    final ctrl = c.read(trackingProvider.notifier);
    await ctrl.setInterval(60);
    await ctrl.start();
    expect(platform.lastInterval, const Duration(seconds: 10));
    expect(platform.lastDistanceFilter, 0);
    await ctrl.stop();
  });

  test('network failure keeps points for the next upload', () async {
    final platform = FakeLocationPlatform();
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (_) => const FakeReply.network());
    final c = _container(api, platform);
    final ctrl = c.read(trackingProvider.notifier);
    await ctrl.start();
    await waitFor(() => !c.read(trackingProvider).uploading); // initial upload on Start has finished
    platform.controller.add(_fix(DateTime.now().toUtc()));
    await waitFor(() => c.read(trackingProvider).pendingCount == 1 && !c.read(trackingProvider).uploading);
    await ctrl.uploadNow();

    expect(c.read(trackingProvider).pendingCount, 1);
    expect(c.read(trackingProvider).connection, NetState.offline);

    _ackAll(api);
    await waitFor(() => !c.read(trackingProvider).uploading);
    await ctrl.uploadNow();
    expect(c.read(trackingProvider).pendingCount, 0);
    await ctrl.stop();
  });

  test('stop ends collection: later fixes are ignored', () async {
    final platform = FakeLocationPlatform();
    final api = FakeApi();
    _ackAll(api);
    final c = _container(api, platform);
    final ctrl = c.read(trackingProvider.notifier);
    await ctrl.start();
    await waitFor(() => !c.read(trackingProvider).uploading); // initial upload on Start has finished
    await ctrl.stop();
    expect(platform.hasListener, isFalse);
    platform.controller.add(_fix(DateTime.now().toUtc()));
    await settle();
    final stored = await c.read(gpsStoreProvider).since(DateTime.utc(2000));
    expect(stored, isEmpty);
    expect(c.read(trackingProvider).status, TrackingStatus.stopped);
  });

  test('signing out stops tracking', () async {
    final platform = FakeLocationPlatform();
    final api = FakeApi();
    _ackAll(api);
    stubSignIn(api);
    final c = _container(api, platform);
    await c.read(trackingProvider.notifier).start();
    await c.read(sessionProvider.notifier).logout();
    await settle();
    expect(c.read(trackingProvider).isTracking, isFalse);
  });

  test('a location stream error does not end tracking: the stream is resumed and recovers', () async {
    TrackingController.streamRestartDelay = const Duration(milliseconds: 20);
    addTearDown(() => TrackingController.streamRestartDelay = const Duration(seconds: 15));
    final platform = FakeLocationPlatform();
    final api = FakeApi();
    api.on('POST', 'mobile/sync', (_) => const FakeReply.network());
    final c = _container(api, platform);
    final ctrl = c.read(trackingProvider.notifier);
    await ctrl.start();
    await waitFor(() => !c.read(trackingProvider).uploading);
    expect(platform.streamsStarted, 1);

    // Seen on a real emulator: location services off -> the platform stream errors and ends.
    platform.controller.addError(Exception('The location service on the device is disabled.'));
    await waitFor(() => (c.read(trackingProvider).message ?? '').contains('Retrying'));
    expect(c.read(trackingProvider).isTracking, isTrue);
    await waitFor(() => platform.streamsStarted == 2);

    platform.controller.add(_fix(DateTime.now().toUtc()));
    await waitFor(() => c.read(trackingProvider).pendingCount == 1);
    expect(c.read(trackingProvider).message, isNull);

    await ctrl.stop();
    await Future<void>.delayed(const Duration(milliseconds: 60));
    expect(platform.streamsStarted, 2, reason: 'no restart after stop');
  });
}
