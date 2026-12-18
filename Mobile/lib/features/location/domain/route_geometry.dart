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
