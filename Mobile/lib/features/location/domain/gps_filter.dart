import 'geo.dart';

/// Result of evaluating one fix. Only [accept] fixes become route points.
enum FixDecision {
  accept,
  stationary,
  awaitingConfirmation,
  rejectedInvalid,
  rejectedAccuracy,
  rejectedOutOfOrder,
  rejectedJump,
}

class GpsFilterConfig {
  const GpsFilterConfig({
    this.stationaryRadiusMeters = 35,
    this.maxThresholdMeters = 60,
    this.preferredAccuracyMeters = 25,
    this.maxAcceptableAccuracyMeters = 100,
    this.confirmationFixes = 2,
    this.maxPlausibleSpeedMps = 60,
    this.reliableMovementSpeedMps = 2,
  });

  final double stationaryRadiusMeters;
  final double maxThresholdMeters;
  final double preferredAccuracyMeters;

  /// Fixes less precise than this are never used.
  final double maxAcceptableAccuracyMeters;
  final int confirmationFixes;

  /// Implied speed (distance / time) above this is treated as a GPS jump.
  final double maxPlausibleSpeedMps;

  /// A fix this precise and reporting at least this speed confirms movement on its own.
  final double reliableMovementSpeedMps;
}

class FilterFix {
  const FilterFix({required this.latitude, required this.longitude, required this.timestamp, this.accuracy, this.speed});

  final double latitude;
  final double longitude;
  final DateTime timestamp;
  final double? accuracy;
  final double? speed;
}

/// Decides which fixes become route points. The last accepted point is the stationary
/// reference. Rejected and stationary fixes are not stored; counters are kept in memory only.
class GpsFilter {
  GpsFilter([this.config = const GpsFilterConfig()]);

  final GpsFilterConfig config;
  FilterFix? _anchor;
  final List<FilterFix> _pending = [];

  final Map<FixDecision, int> counters = {};

  FilterFix? get anchor => _anchor;

  /// Seeds the reference from an already recorded point (for example after an app restart).
  void seed(FilterFix anchor) {
    _anchor = anchor;
    _pending.clear();
  }

  void reset() {
    _anchor = null;
    _pending.clear();
    counters.clear();
  }

  /// Threshold grows with poor accuracy but never exceeds [GpsFilterConfig.maxThresholdMeters].
  double thresholdFor(double? accuracy) {
    final t = accuracy == null ? config.stationaryRadiusMeters : (accuracy > config.stationaryRadiusMeters ? accuracy : config.stationaryRadiusMeters);
    return t > config.maxThresholdMeters ? config.maxThresholdMeters : t;
  }

  FixDecision evaluate(FilterFix fix) {
    final d = _evaluate(fix);
    counters[d] = (counters[d] ?? 0) + 1;
    return d;
  }

  FixDecision _evaluate(FilterFix fix) {
    final lat = fix.latitude, lng = fix.longitude;
    if (lat.isNaN || lng.isNaN || lat < -90 || lat > 90 || lng < -180 || lng > 180 || (lat == 0 && lng == 0)) {
      return FixDecision.rejectedInvalid;
    }
    final acc = fix.accuracy;
    if (acc != null && (acc < 0 || acc.isNaN)) return FixDecision.rejectedInvalid;
    if (acc != null && acc > config.maxAcceptableAccuracyMeters) return FixDecision.rejectedAccuracy;

    final anchor = _anchor;
    if (anchor == null) return _accept(fix);

    final dt = fix.timestamp.difference(anchor.timestamp).inMilliseconds / 1000;
    if (dt <= 0) return FixDecision.rejectedOutOfOrder;

    final dist = distanceMeters(anchor.latitude, anchor.longitude, lat, lng);
    if (dist / dt > config.maxPlausibleSpeedMps && dist > config.maxThresholdMeters) return FixDecision.rejectedJump;

    final threshold = thresholdFor(acc);
    if (dist <= threshold) {
      _pending.clear();
      return FixDecision.stationary;
    }

    final reliable = acc != null &&
        acc <= config.preferredAccuracyMeters &&
        (fix.speed ?? 0) >= config.reliableMovementSpeedMps;
    if (reliable) return _accept(fix);

    // Movement must be confirmed by consecutive fixes that agree with each other.
    if (_pending.isNotEmpty) {
      final last = _pending.last;
      final apart = distanceMeters(last.latitude, last.longitude, lat, lng);
      final lastDt = fix.timestamp.difference(last.timestamp).inMilliseconds / 1000;
      if (lastDt <= 0 || apart > threshold + config.maxThresholdMeters * (lastDt / 60).clamp(1, 10)) {
        _pending
          ..clear()
          ..add(fix);
        return config.confirmationFixes <= 1 ? _accept(fix) : FixDecision.awaitingConfirmation;
      }
    }
    _pending.add(fix);
    if (_pending.length >= config.confirmationFixes) return _accept(fix);
    return FixDecision.awaitingConfirmation;
  }

  FixDecision _accept(FilterFix fix) {
    _anchor = fix;
    _pending.clear();
    return FixDecision.accept;
  }
}
