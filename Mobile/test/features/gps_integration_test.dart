import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mocktail/mocktail.dart';
import 'package:rasamuthu_erp_mobile/core/storage/local_db.dart';
import 'package:rasamuthu_erp_mobile/core/sync/sync_client.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/data/auth_models.dart';
import 'package:rasamuthu_erp_mobile/features/location/application/tracking_controller.dart';
import 'package:rasamuthu_erp_mobile/features/location/data/gps_store.dart';
import 'package:rasamuthu_erp_mobile/features/location/data/location_platform.dart';
import 'package:rasamuthu_erp_mobile/features/location/domain/geo.dart';
import 'package:rasamuthu_erp_mobile/features/location/domain/gps_filter.dart';
import 'package:rasamuthu_erp_mobile/features/location/domain/matched_route.dart';
import 'package:rasamuthu_erp_mobile/features/location/domain/route_geometry.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../support/fake_api.dart';
import '../support/fake_location.dart';

class _MockSync extends Mock implements SyncClient {}

ProviderContainer _container(FakeApi api, FakeLocationPlatform platform) {
  final c = makeContainer(api, overrides: [locationPlatformProvider.overrideWithValue(platform)]);
  c.read(sessionProvider.notifier).state =
      SessionState(status: SessionStatus.authenticated, permissions: repPermissions.toSet(), device: DeviceApproval.active);
  c.listen(trackingProvider, (_, _) {});
  return c;
}

LocationFix _fix(DateTime t, double lat, {double acc = 8, double? speed, double? heading}) =>
    LocationFix(latitude: lat, longitude: 81.101, timestamp: t, accuracy: acc, speed: speed, heading: heading);

Future<void> _settle() async {
  for (var i = 0; i < 10; i++) {
    await Future<void>.delayed(const Duration(milliseconds: 5));
  }
}

void main() {
  setUp(() => SharedPreferences.setMockInitialValues({}));

  test('standing still saves one point only; the screen knows the phone is stationary', () async {
    final platform = FakeLocationPlatform();
    final api = FakeApi()..on('POST', 'mobile/sync', (_) => const FakeReply.network());
    final c = _container(api, platform);
    final ctrl = c.read(trackingProvider.notifier);
    await ctrl.setInterval(60);
    await ctrl.start();
    await waitFor(() => !c.read(trackingProvider).uploading);
    final t0 = DateTime.now().toUtc();
    for (var i = 0; i < 5; i++) {
      platform.controller.add(_fix(t0.add(Duration(seconds: 61 * i)), 6.734 + (i.isEven ? 0 : 0.00002)));
      await _settle();
    }
    expect(await c.read(gpsStoreProvider).pendingCount(), 1);
    expect(c.read(trackingProvider).stationary, isTrue);
    expect(c.read(trackingProvider).lastFix, isNotNull); // latest fix still shown
    await ctrl.stop();
  });

  test('movement resumes and records points; heading comes from the device course', () async {
    final platform = FakeLocationPlatform();
    final api = FakeApi()..on('POST', 'mobile/sync', (_) => const FakeReply.network());
    final c = _container(api, platform);
    final ctrl = c.read(trackingProvider.notifier);
    await ctrl.setInterval(60);
    await ctrl.start();
    await waitFor(() => !c.read(trackingProvider).uploading);
    final t0 = DateTime.now().toUtc();
    platform.controller.add(_fix(t0, 6.734));
    await _settle();
    platform.controller.add(_fix(t0.add(const Duration(seconds: 61)), 6.735, speed: 6, heading: 90));
    await _settle();
    platform.controller.add(_fix(t0.add(const Duration(seconds: 122)), 6.736, speed: 6, heading: 90));
    await _settle();
    expect(await c.read(gpsStoreProvider).pendingCount(), 3);
    expect(c.read(trackingProvider).stationary, isFalse);
    expect(c.read(trackingProvider).headingDegrees, closeTo(90, 0.01));
    await ctrl.stop();
  });

  test('a poor-accuracy fix is never saved', () async {
    final platform = FakeLocationPlatform();
    final api = FakeApi()..on('POST', 'mobile/sync', (_) => const FakeReply.network());
    final c = _container(api, platform);
    await c.read(trackingProvider.notifier).start();
    await waitFor(() => !c.read(trackingProvider).uploading);
    platform.controller.add(_fix(DateTime.now().toUtc(), 6.734, acc: 400));
    await _settle();
    expect(await c.read(gpsStoreProvider).pendingCount(), 0);
    await c.read(trackingProvider.notifier).stop();
  });

  test('rejected points are reported and never shown as uploaded', () async {
    final platform = FakeLocationPlatform();
    final api = FakeApi()..on('POST', 'mobile/sync', (_) => const FakeReply.network());
    final c = _container(api, platform);
    final ctrl = c.read(trackingProvider.notifier);
    await ctrl.start();
    await waitFor(() => !c.read(trackingProvider).uploading);
    platform.controller.add(_fix(DateTime.now().toUtc(), 6.734));
    await waitFor(() => c.read(trackingProvider).pendingCount == 1 && !c.read(trackingProvider).uploading);
    api.on('POST', 'mobile/sync', (r) {
      final item = (r.json['items'] as List).single as Map;
      return FakeReply(200, {
        'data': {
          'results': [
            {'client_transaction_id': item['client_transaction_id'], 'status': 'rejected', 'error': {'code': 'X', 'message': 'bad point'}}
          ]
        }
      });
    });
    await ctrl.uploadNow();
    final s = c.read(trackingProvider);
    expect(s.rejectedCount, 1);
    expect(s.pendingCount, 0);
    expect(s.lastUploadAt, isNull);
    await ctrl.stop();
  });

  test('app restart: points waiting in the database are still pending and keep their ids', () async {
    sqfliteFfiInit();
    final path = '${Directory.systemTemp.path}/gps_restart_${DateTime.now().microsecondsSinceEpoch}.db';
    final first = GpsStore(LocalDb.forTesting(databaseFactoryFfi, path), _MockSync());
    final p = GpsPoint(clientPointId: '01JTESTPOINT00000000000001', latitude: 6.7, longitude: 81.1, recordedAt: DateTime.utc(2026, 1, 1, 4));
    await first.insert(p);
    await first.insert(p); // duplicate insert is ignored

    final restarted = GpsStore(LocalDb.forTesting(databaseFactoryFfi, path), _MockSync());
    expect(await restarted.pendingCount(), 1);
    expect((await restarted.pending()).single.clientPointId, '01JTESTPOINT00000000000001');
  });

  group('geometry and performance', () {
    test('no line is drawn across a long gap and distance ignores unrecorded time', () {
      final t = DateTime.utc(2026, 1, 1, 4);
      final pts = [
        RoutePoint(6.7000, 81.1, t),
        RoutePoint(6.7010, 81.1, t.add(const Duration(minutes: 1))),
        RoutePoint(6.8000, 81.1, t.add(const Duration(hours: 3))), // after a 3 h gap, 11 km away
        RoutePoint(6.8010, 81.1, t.add(const Duration(hours: 3, minutes: 1))),
      ];
      expect(splitRuns(pts), hasLength(2));
      expect(travelledMeters(pts)!, closeTo(2 * 111.2, 3));
      expect(travelledMeters(pts.take(1).toList()), isNull);
    });

    test('filtering and route statistics stay fast for thousands of points', () {
      final filter = GpsFilter();
      final t = DateTime.utc(2026, 1, 1);
      final sw = Stopwatch()..start();
      var accepted = 0;
      final route = <RoutePoint>[];
      for (var i = 0; i < 5000; i++) {
        final lat = 6.7 + i * 0.0004; // ~44 m per step
        final d = filter.evaluate(FilterFix(latitude: lat, longitude: 81.1, timestamp: t.add(Duration(seconds: 30 * i)), accuracy: 8, speed: 5));
        if (d == FixDecision.accept) {
          accepted++;
          route.add(RoutePoint(lat, 81.1, t.add(Duration(seconds: 30 * i))));
        }
      }
      final km = travelledMeters(route)! / 1000;
      sw.stop();
      expect(accepted, 5000);
      expect(km, closeTo(5000 * 0.0004 * 111.19, 5));
      expect(sw.elapsedMilliseconds, lessThan(1000));
      expect(distanceMeters(0.0, 0.0, 0.0, 1.0), closeTo(111195, 50));
    });

    test('matched route parses; an unmatched segment carries no geometry', () {
      final r = MatchedRoute.fromJson({
        'points_not_yet_processed': 3,
        'segments': [
          {'started_at': '2026-12-07T03:00:00Z', 'ended_at': '2026-12-07T03:04:00Z', 'status': 'matched', 'confidence': 0.9, 'parts': [[[6.7, 79.9], [6.71, 79.9]]]},
          {'started_at': '2026-12-07T03:10:00Z', 'ended_at': '2026-12-07T03:14:00Z', 'status': 'unmatched', 'reason': 'low_confidence', 'parts': []},
        ],
      });
      expect(r.pointsNotYetProcessed, 3);
      expect(r.segments, hasLength(2));
      expect(r.matchedSegments.single.parts.single.first, (6.7, 79.9));
    });
  });

  test("a user's waiting points are not counted or sent for the next user of the phone", () async {
    sqfliteFfiInit();
    final path = '${Directory.systemTemp.path}/gps_owner_${DateTime.now().microsecondsSinceEpoch}.db';
    var user = 'a';
    final store = GpsStore(LocalDb.forTesting(databaseFactoryFfi, path), _MockSync(), owner: () => user);
    await store.insert(GpsPoint(clientPointId: '01JTESTPOINT00000000000002', latitude: 6.7, longitude: 81.1, recordedAt: DateTime.utc(2026, 1, 1, 4)));

    user = 'b';
    expect(await store.pendingCount(), 0);
    expect(await store.pending(), isEmpty);
    expect(await store.lastPoint(), isNull);

    user = 'a';
    expect((await store.pending()).single.clientPointId, '01JTESTPOINT00000000000002');
  });

  test('points saved before the update are given to the signed-in user', () async {
    sqfliteFfiInit();
    final path = '${Directory.systemTemp.path}/gps_upgrade_${DateTime.now().microsecondsSinceEpoch}.db';
    final old = await databaseFactoryFfi.openDatabase(path,
        options: OpenDatabaseOptions(
            version: 3,
            onCreate: (db, _) async {
              await db.execute('CREATE TABLE kv (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
              await db.execute('CREATE TABLE outbox (client_transaction_id TEXT PRIMARY KEY)');
              await db.execute('CREATE TABLE gps_points (client_point_id TEXT PRIMARY KEY, latitude REAL, longitude REAL, '
                  'accuracy_meters REAL, speed_mps REAL, heading_degrees INTEGER, event_type TEXT, recorded_at TEXT, '
                  'uploaded INTEGER NOT NULL DEFAULT 0, uploaded_at TEXT)');
              await db.insert('kv', {'key': 'session_profile', 'value': '{"user":{"id":"a"}}'});
              await db.insert('gps_points', {
                'client_point_id': '01JTESTPOINT00000000000003',
                'latitude': 6.7,
                'longitude': 81.1,
                'event_type': 'track',
                'recorded_at': '2026-01-01T04:00:00.000Z',
              });
            }));
    await old.close();

    final store = GpsStore(LocalDb.forTesting(databaseFactoryFfi, path), _MockSync(), owner: () => 'a');
    expect(await store.pendingCount(), 1);
  });
}
