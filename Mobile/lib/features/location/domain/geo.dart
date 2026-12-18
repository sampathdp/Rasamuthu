import 'dart:math' as math;

const double _earthRadiusM = 6371008.8;

double _rad(double d) => d * math.pi / 180;
double _deg(double r) => r * 180 / math.pi;

/// Great-circle distance in metres.
double distanceMeters(double lat1, double lng1, double lat2, double lng2) {
  final dLat = _rad(lat2 - lat1);
  final dLng = _rad(lng2 - lng1);
  final a = math.pow(math.sin(dLat / 2), 2) +
      math.cos(_rad(lat1)) * math.cos(_rad(lat2)) * math.pow(math.sin(dLng / 2), 2);
  return 2 * _earthRadiusM * math.asin(math.min(1, math.sqrt(a.toDouble())));
}

/// Initial bearing from point 1 to point 2, 0 <= result < 360 (0 = north, 90 = east).
double bearingDegrees(double lat1, double lng1, double lat2, double lng2) {
  final p1 = _rad(lat1);
  final p2 = _rad(lat2);
  final dLng = _rad(lng2 - lng1);
  final y = math.sin(dLng) * math.cos(p2);
  final x = math.cos(p1) * math.sin(p2) - math.sin(p1) * math.cos(p2) * math.cos(dLng);
  return (_deg(math.atan2(y, x)) + 360) % 360;
}

/// Signed shortest rotation from [from] to [to], in (-180, 180].
double shortestAngleDelta(double from, double to) {
  var d = (to - from) % 360;
  if (d > 180) d -= 360;
  if (d <= -180) d += 360;
  return d;
}
