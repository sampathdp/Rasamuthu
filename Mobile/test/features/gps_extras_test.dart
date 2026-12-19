import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/data/auth_models.dart';
import 'package:rasamuthu_erp_mobile/features/location/application/tracking_controller.dart';
import 'package:rasamuthu_erp_mobile/features/location/data/gps_store.dart';
import 'package:rasamuthu_erp_mobile/features/location/data/location_platform.dart';
import 'package:rasamuthu_erp_mobile/features/location/data/matched_route_repository.dart';
import 'package:rasamuthu_erp_mobile/features/location/domain/route_geometry.dart';
import 'package:rasamuthu_erp_mobile/features/location/presentation/location_screen.dart';
import 'package:rasamuthu_erp_mobile/features/location/presentation/route_map.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../support/fake_api.dart';
import '../support/fake_location.dart';

ProviderContainer _container(FakeApi api, [FakeLocationPlatform? platform]) {
  final c = makeContainer(api, overrides: [if (platform != null) locationPlatformProvider.overrideWithValue(platform)]);
  c.read(sessionProvider.notifier).state =
      SessionState(status: SessionStatus.authenticated, permissions: repPermissions.toSet(), device: DeviceApproval.active);
  c.listen(trackingProvider, (_, _) {});
  return c;
}

GpsPoint _point(int i, DateTime t) => GpsPoint(
      clientPointId: 'P${i.toString().padLeft(25, '0')}',
      latitude: 6.7 + i * 0.0001,
      longitude: 81.1,
      recordedAt: t.add(Duration(seconds: i)),
    );

void main() {
  setUp(() => SharedPreferences.setMockInitialValues({}));

  test('partial batch failure: acknowledged points are confirmed, the rest stay waiting for retry', () async {
    final api = FakeApi();
    var calls = 0;
    api.on('POST', 'mobile/sync', (r) {
      calls++;
      if (calls > 1) return const FakeReply.network();
      final item = (r.json['items'] as List).single as Map;
      return FakeReply(200, {
        'data': {
          'results': [
            {'client_transaction_id': item['client_transaction_id'], 'status': 'processed', 'server_reference': 'ok'}
          ]
        }
      });
    });
    final c = _container(api);
    final store = c.read(gpsStoreProvider);
    final t = DateTime.now().toUtc().subtract(const Duration(hours: 1));
    for (var i = 0; i < 250; i++) {
      await store.insert(_point(i, t));
    }

    final result = await store.upload();
    expect(result.uploaded, 200);
    expect(result.remaining, 50);
    expect(result.error, isNotNull);

    api.on('POST', 'mobile/sync', (r) {
      final item = (r.json['items'] as List).single as Map;
      expect(((item['payload'] as Map)['points'] as List), hasLength(50)); // only the unconfirmed ones are re-sent
      return FakeReply(200, {
        'data': {
          'results': [
            {'client_transaction_id': item['client_transaction_id'], 'status': 'duplicate'}
          ]
        }
      });
    });
    final retry = await store.upload();
    expect(retry.remaining, 0);
    expect(retry.error, isNull);
  });

  test('after an app restart the last saved point is the stationary reference', () async {
    final platform = FakeLocationPlatform();
    final api = FakeApi()..on('POST', 'mobile/sync', (_) => const FakeReply.network());
    final c = _container(api, platform);
    final now = DateTime.now().toUtc();
    await c.read(gpsStoreProvider).insert(GpsPoint(
        clientPointId: 'SEED0000000000000000000001', latitude: 6.734, longitude: 81.101, recordedAt: now.subtract(const Duration(minutes: 2))));
    await c.read(trackingProvider.notifier).start();
    await waitFor(() => !c.read(trackingProvider).uploading);

    platform.controller.add(LocationFix(latitude: 6.73412, longitude: 81.101, timestamp: now, accuracy: 8)); // ~13 m away
    await Future<void>.delayed(const Duration(milliseconds: 60));

    expect(await c.read(gpsStoreProvider).pendingCount(), 1); // still only the old point
    expect(c.read(trackingProvider).stationary, isTrue);
    await c.read(trackingProvider.notifier).stop();
  });

  test('fix diagnostics keep counts only, persisted when tracking stops', () async {
    final platform = FakeLocationPlatform();
    final api = FakeApi()..on('POST', 'mobile/sync', (_) => const FakeReply.network());
    final c = _container(api, platform);
    final ctrl = c.read(trackingProvider.notifier);
    await ctrl.start();
    await waitFor(() => !c.read(trackingProvider).uploading);
    final t = DateTime.now().toUtc();
    platform.controller.add(LocationFix(latitude: 6.734, longitude: 81.101, timestamp: t, accuracy: 8));
    await Future<void>.delayed(const Duration(milliseconds: 40));
    platform.controller.add(LocationFix(latitude: 6.734, longitude: 81.101, timestamp: t.add(const Duration(seconds: 70)), accuracy: 8));
    platform.controller.add(LocationFix(latitude: 6.74, longitude: 81.101, timestamp: t.add(const Duration(seconds: 140)), accuracy: 500));
    await Future<void>.delayed(const Duration(milliseconds: 80));
    await ctrl.stop();

    expect(c.read(trackingProvider).stationaryFixes, 1);
    expect(c.read(trackingProvider).rejectedFixes, 1);
    final saved = (await SharedPreferences.getInstance()).getString('gps.fix_counts')!;
    expect(saved.split('|').skip(1).toList(), ['1', '1']); // no coordinates stored
  });

  test('matched route is cached and still shown when the server cannot be reached', () async {
    final api = FakeApi();
    api.on('GET', 'gps/my-route', (_) => FakeReply(200, {
          'data': {
            'date': '2026-12-07',
            'matched_route': {
              'points_not_yet_processed': 0,
              'segments': [
                {'started_at': '2026-12-07T03:00:00Z', 'ended_at': '2026-12-07T03:04:00Z', 'status': 'matched', 'confidence': 0.9, 'parts': [[[6.7, 79.9], [6.71, 79.9]]]}
              ]
            }
          }
        }));
    final c = _container(api);
    final online = await c.read(matchedRouteProvider('2026-12-07').future);
    expect(online!.matchedSegments, hasLength(1));

    api.on('GET', 'gps/my-route', (_) => const FakeReply.network());
    c.invalidate(matchedRouteProvider('2026-12-07'));
    final offline = await c.read(matchedRouteProvider('2026-12-07').future);
    expect(offline!.matchedSegments, hasLength(1));
    expect(await c.read(matchedRouteProvider('2026-12-08').future), isNull); // another day: nothing cached
  });

  test('matched road direction is used only near the road', () {
    final north = <List<(double, double)>>[
      [(6.7000, 81.1), (6.7010, 81.1), (6.7020, 81.1)]
    ];
    expect(matchedLineBearing(north, 6.7005, 81.1), closeTo(0, 0.5));
    expect(matchedLineBearing(north, 6.7020, 81.1), closeTo(0, 0.5)); // end of the line keeps its direction
    expect(matchedLineBearing(north, 6.7500, 81.1), isNull); // too far from any road
    expect(matchedLineBearing(const [], 6.7, 81.1), isNull);
  });

  test('GPS signal label follows accuracy and age of the last fix', () {
    final now = DateTime.utc(2026, 1, 1, 10);
    LocationFix fix(double? acc, int ageSec) =>
        LocationFix(latitude: 6.7, longitude: 81.1, timestamp: now.subtract(Duration(seconds: ageSec)), accuracy: acc);
    TrackingState s(LocationFix? f, {bool tracking = true}) =>
        TrackingState(status: tracking ? TrackingStatus.tracking : TrackingStatus.stopped, lastFix: f);
    expect(gpsSignal(s(fix(10, 5)), now: now), GpsSignal.good);
    expect(gpsSignal(s(fix(40, 5)), now: now), GpsSignal.fair);
    expect(gpsSignal(s(fix(90, 5)), now: now), GpsSignal.poor);
    expect(gpsSignal(s(fix(10, 400)), now: now), GpsSignal.none); // silent for > 3 intervals
    expect(gpsSignal(s(null), now: now), GpsSignal.none);
  });

  testWidgets('route map draws a 3000-point route with controls and no customer pins', (t) async {
    final start = DateTime.utc(2026, 1, 1);
    final pts = [for (var i = 0; i < 3000; i++) RoutePoint(6.7 + i * 0.0002, 81.1 + (i % 7) * 0.00001, start.add(Duration(seconds: 30 * i)))];
    final sw = Stopwatch()..start();
    await t.pumpWidget(MaterialApp(home: Scaffold(body: RouteMap(points: pts, headingDegrees: 0, stationary: false))));
    await t.pump();
    sw.stop();
    expect(sw.elapsedMilliseconds, lessThan(3000));
    expect(find.bySemanticsLabel('Zoom in'), findsOneWidget);
    expect(find.bySemanticsLabel('Centre on current location'), findsOneWidget);
    expect(find.byType(DirectionMarker), findsOneWidget);
  });
}
