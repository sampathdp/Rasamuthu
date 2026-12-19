import 'dart:math' as math;

import 'geo.dart';

/// Minimal point used for route drawing and statistics.
class RoutePoint {
  const RoutePoint(this.latitude, this.longitude, this.time);

  final double latitude;
  final double longitude;
  final DateTime time;
}

/// Splits recorded points into continuous runs. A new run starts when two consecutive points are
/// more than [maxGap] apart in time, so no line is drawn across a stationary period or a
/// tracking gap.
List<List<RoutePoint>> splitRuns(List<RoutePoint> points, {Duration maxGap = const Duration(minutes: 10)}) {
  final runs = <List<RoutePoint>>[];
  List<RoutePoint>? current;
  RoutePoint? prev;
  for (final p in points) {
    if (prev == null || p.time.difference(prev.time) > maxGap) {
      current = [];
      runs.add(current);
    }
    current!.add(p);
    prev = p;
  }
  return runs;
}

/// Distance travelled along runs of recorded points, in metres. Pairs separated by a tracking
/// gap are not counted, so the figure never includes distance nobody recorded. Returns null if
/// fewer than two points exist.
double? travelledMeters(List<RoutePoint> points, {Duration maxGap = const Duration(minutes: 10)}) {
  if (points.length < 2) return null;
  var total = 0.0;
  for (final run in splitRuns(points, maxGap: maxGap)) {
    for (var i = 1; i < run.length; i++) {
      total += distanceMeters(run[i - 1].latitude, run[i - 1].longitude, run[i].latitude, run[i].longitude);
    }
  }
  return total;
}

/// Direction of the road-matched line nearest to a position, in degrees (0 = north), or null if
/// no matched segment lies within [maxDistanceMeters]. Matched polylines are stored in travel
/// order. This is a visualisation aid used only when no device or position-based heading exists.
double? matchedLineBearing(List<List<(double, double)>> parts, double latitude, double longitude, {double maxDistanceMeters = 30}) {
  double best = maxDistanceMeters;
  double? bearing;
  for (final part in parts) {
    for (var i = 0; i < part.length - 1; i++) {
      final d = _distanceToSegmentMeters(latitude, longitude, part[i], part[i + 1]);
      if (d == null || d > best) continue;
      best = d;
      bearing = bearingDegrees(part[i].$1, part[i].$2, part[i + 1].$1, part[i + 1].$2);
    }
  }
  return bearing;
}

/// Distance from a point to a short segment, using a local flat projection (fine for road segments).
double? _distanceToSegmentMeters(double lat, double lng, (double, double) a, (double, double) b) {
  const mPerDegLat = 111195.0;
  final mPerDegLng = mPerDegLat * math.cos(lat * math.pi / 180);
  final ax = (a.$2 - lng) * mPerDegLng, ay = (a.$1 - lat) * mPerDegLat;
  final bx = (b.$2 - lng) * mPerDegLng, by = (b.$1 - lat) * mPerDegLat;
  final dx = bx - ax, dy = by - ay;
  final len2 = dx * dx + dy * dy;
  if (len2 < 1) return null; // zero-length segment has no direction
  final t = (-(ax * dx + ay * dy) / len2).clamp(0.0, 1.0);
  final px = ax + t * dx, py = ay + t * dy;
  return math.sqrt(px * px + py * py);
}
