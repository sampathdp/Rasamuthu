/// Road-matched geometry returned by `GET gps/my-route`. Derived data only: the recorded GPS
/// points remain the record, and an unmatched segment has no geometry (draw the raw points).
class MatchedSegment {
  const MatchedSegment({required this.startedAt, required this.endedAt, required this.matched, required this.parts, this.confidence});

  final DateTime startedAt;
  final DateTime endedAt;
  final bool matched;
  final double? confidence;

  /// Road-following polylines as (latitude, longitude) pairs.
  final List<List<(double, double)>> parts;

  factory MatchedSegment.fromJson(Map<String, dynamic> j) => MatchedSegment(
        startedAt: DateTime.parse(j['started_at'] as String),
        endedAt: DateTime.parse(j['ended_at'] as String),
        matched: j['status'] == 'matched',
        confidence: (j['confidence'] as num?)?.toDouble(),
        parts: [
          for (final part in (j['parts'] as List? ?? const []))
            [for (final c in (part as List)) (((c as List)[0] as num).toDouble(), (c[1] as num).toDouble())],
        ],
      );
}

class MatchedRoute {
  const MatchedRoute({required this.segments, required this.pointsNotYetProcessed});

  static const empty = MatchedRoute(segments: [], pointsNotYetProcessed: 0);

  final List<MatchedSegment> segments;
  final int pointsNotYetProcessed;

  Iterable<MatchedSegment> get matchedSegments => segments.where((s) => s.matched && s.parts.isNotEmpty);

  factory MatchedRoute.fromJson(Map<String, dynamic> j) => MatchedRoute(
        segments: [for (final s in (j['segments'] as List? ?? const [])) MatchedSegment.fromJson(s as Map<String, dynamic>)],
        pointsNotYetProcessed: (j['points_not_yet_processed'] as num?)?.toInt() ?? 0,
      );
}
