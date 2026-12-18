import 'geo.dart';

/// Smoothed travel direction for the marker arrow. [heading] is null until a trustworthy
/// direction exists; while stationary or when accuracy is poor the last value is kept.
class HeadingEstimator {
  HeadingEstimator({
    this.minMoveMeters = 15,
    this.maxAccuracyMeters = 50,
    this.minSpeedMps = 1.0,
    this.smoothing = 0.5,
  });

  final double minMoveMeters;
  final double maxAccuracyMeters;
  final double minSpeedMps;

  /// Share of the new direction applied per update (1 = no smoothing).
  final double smoothing;

  double? _heading;
  double? _lat;
  double? _lng;

  double? get heading => _heading;

  void reset() {
    _heading = null;
    _lat = null;
    _lng = null;
  }

  /// [deviceHeading] is the platform course over ground, not a compass reading.
  double? update({
    required double latitude,
    required double longitude,
    double? accuracy,
    double? speed,
    double? deviceHeading,
  }) {
    final poor = accuracy != null && accuracy > maxAccuracyMeters;
    if (poor) return _heading;

    double? target;
    final moving = (speed ?? 0) >= minSpeedMps;
    if (moving && deviceHeading != null && deviceHeading >= 0 && deviceHeading < 360) {
      target = deviceHeading;
      _lat = latitude;
      _lng = longitude;
    } else if (_lat != null && _lng != null) {
      final moved = distanceMeters(_lat!, _lng!, latitude, longitude);
      final needed = accuracy == null || accuracy < minMoveMeters ? minMoveMeters : accuracy;
      if (moved >= needed) {
        target = bearingDegrees(_lat!, _lng!, latitude, longitude);
        _lat = latitude;
        _lng = longitude;
      }
    } else {
      _lat = latitude;
      _lng = longitude;
    }

    if (target == null) return _heading;
    final current = _heading;
    _heading = current == null ? target : (current + shortestAngleDelta(current, target) * smoothing + 360) % 360;
    return _heading;
  }
}
