import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/features/location/domain/geo.dart';
import 'package:rasamuthu_erp_mobile/features/location/domain/gps_filter.dart';
import 'package:rasamuthu_erp_mobile/features/location/domain/heading_estimator.dart';

final _t0 = DateTime.utc(2026, 1, 1, 10);
const _lat = 6.734, _lng = 81.101;
// ~111,320 m per degree latitude.
double _north(double m) => _lat + m / 111320;

FilterFix _f(int sec, double lat, {double? acc = 10, double? speed, double lng = _lng}) =>
    FilterFix(latitude: lat, longitude: lng, timestamp: _t0.add(Duration(seconds: sec)), accuracy: acc, speed: speed);

void main() {
  group('GpsFilter', () {
    test('first valid fix accepted; standing still is not recorded', () {
      final f = GpsFilter();
      expect(f.evaluate(_f(0, _lat)), FixDecision.accept);
      for (var i = 1; i < 6; i++) {
        expect(f.evaluate(_f(i * 60, _lat)), FixDecision.stationary); // duplicates
      }
    });

    test('drift within 35 m is stationary, also with poor accuracy', () {
      final f = GpsFilter()..evaluate(_f(0, _lat));
      expect(f.evaluate(_f(60, _north(30))), FixDecision.stationary);
      expect(f.evaluate(_f(120, _north(50), acc: 55)), FixDecision.stationary); // threshold grows to 55
    });

    test('adaptive threshold is capped at 60 m', () {
      final f = GpsFilter();
      expect(f.thresholdFor(null), 35);
      expect(f.thresholdFor(48), 48);
      expect(f.thresholdFor(90), 60);
    });

    test('movement needs two consecutive agreeing fixes', () {
      final f = GpsFilter()..evaluate(_f(0, _lat));
      expect(f.evaluate(_f(60, _north(80))), FixDecision.awaitingConfirmation);
      expect(f.evaluate(_f(120, _north(100))), FixDecision.accept);
      expect(f.anchor!.latitude, closeTo(_north(100), 1e-9));
    });

    test('a single outlier followed by a return is not movement', () {
      final f = GpsFilter()..evaluate(_f(0, _lat));
      expect(f.evaluate(_f(60, _north(90))), FixDecision.awaitingConfirmation);
      expect(f.evaluate(_f(120, _north(5))), FixDecision.stationary);
      expect(f.evaluate(_f(180, _north(90))), FixDecision.awaitingConfirmation); // counter restarted
    });

    test('precise fix with real speed confirms movement at once', () {
      final f = GpsFilter()..evaluate(_f(0, _lat));
      expect(f.evaluate(_f(30, _north(120), acc: 8, speed: 6)), FixDecision.accept);
    });

    test('movement resumes after a long stationary period', () {
      final f = GpsFilter()..evaluate(_f(0, _lat));
      for (var i = 1; i <= 60; i++) {
        expect(f.evaluate(_f(i * 60, _lat)), FixDecision.stationary);
      }
      expect(f.evaluate(_f(3700, _north(100))), FixDecision.awaitingConfirmation);
      expect(f.evaluate(_f(3760, _north(180))), FixDecision.accept);
    });

    test('impossible jump rejected; reference unchanged', () {
      final f = GpsFilter()..evaluate(_f(0, _lat));
      expect(f.evaluate(_f(10, _lat + 0.5)), FixDecision.rejectedJump);
      expect(f.anchor!.latitude, _lat);
    });

    test('poor accuracy, invalid and out-of-order fixes are rejected', () {
      final f = GpsFilter()..evaluate(_f(0, _lat));
      expect(f.evaluate(_f(60, _north(200), acc: 250)), FixDecision.rejectedAccuracy);
      expect(f.evaluate(_f(60, 0, lng: 0)), FixDecision.rejectedInvalid);
      expect(f.evaluate(_f(60, 95)), FixDecision.rejectedInvalid);
      expect(f.evaluate(_f(-5, _north(200))), FixDecision.rejectedOutOfOrder);
    });

    test('temporary signal loss: bad fixes ignored, first good one after a gap is judged normally', () {
      final f = GpsFilter()..evaluate(_f(0, _lat));
      expect(f.evaluate(_f(60, _north(500), acc: 400)), FixDecision.rejectedAccuracy);
      // 10 minutes later, 2 km away at good accuracy: plausible speed, still needs confirmation
      expect(f.evaluate(_f(660, _north(2000))), FixDecision.awaitingConfirmation);
      expect(f.evaluate(_f(720, _north(2060))), FixDecision.accept);
    });
  });

  group('geo', () {
    test('bearing for cardinal and diagonal movement', () {
      expect(bearingDegrees(_lat, _lng, _lat + .01, _lng), closeTo(0, .01));
      expect(bearingDegrees(_lat, _lng, _lat, _lng + .01), closeTo(90, .1));
      expect(bearingDegrees(_lat, _lng, _lat - .01, _lng), closeTo(180, .01));
      expect(bearingDegrees(_lat, _lng, _lat, _lng - .01), closeTo(270, .1));
      expect(bearingDegrees(_lat, _lng, _lat + .01, _lng + .01), closeTo(45, .5));
    });

    test('shortest rotation wraps through 0/360', () {
      expect(shortestAngleDelta(350, 10), 20);
      expect(shortestAngleDelta(10, 350), -20);
      expect(shortestAngleDelta(0, 180).abs(), 180);
    });
  });

  group('HeadingEstimator', () {
    test('device heading used while moving; smoothing crosses 360 correctly', () {
      final h = HeadingEstimator(smoothing: .5);
      h.update(latitude: _lat, longitude: _lng, speed: 5, deviceHeading: 350);
      final v = h.update(latitude: _lat, longitude: _lng, speed: 5, deviceHeading: 10)!;
      expect(v, closeTo(0, .001));
    });

    test('bearing from consecutive positions when device bearing is missing', () {
      final h = HeadingEstimator(smoothing: 1);
      h.update(latitude: _lat, longitude: _lng, accuracy: 8);
      expect(h.update(latitude: _lat, longitude: _lng + .001, accuracy: 8), closeTo(90, .5));
    });

    test('stationary or tiny movement keeps heading stable', () {
      final h = HeadingEstimator(smoothing: 1);
      h.update(latitude: _lat, longitude: _lng, accuracy: 8);
      h.update(latitude: _lat, longitude: _lng + .001, accuracy: 8);
      final before = h.heading;
      expect(h.update(latitude: _lat + .00002, longitude: _lng + .001, accuracy: 8, speed: 0, deviceHeading: 200), before);
    });

    test('poor accuracy never changes heading; no heading until reliable', () {
      final h = HeadingEstimator();
      expect(h.update(latitude: _lat, longitude: _lng, accuracy: 120, speed: 5, deviceHeading: 90), isNull);
      h.update(latitude: _lat, longitude: _lng, accuracy: 5, speed: 5, deviceHeading: 90);
      expect(h.update(latitude: _lat, longitude: _lng, accuracy: 120, speed: 5, deviceHeading: 270), 90);
    });
  });
}
