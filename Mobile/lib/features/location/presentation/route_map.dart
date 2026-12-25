import 'dart:math' as math;
import 'dart:ui' as ui;

import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';

import '../../../core/config/app_config.dart';
import '../../../core/theme/app_theme.dart';
import '../domain/geo.dart';
import '../domain/matched_route.dart';
import '../domain/route_geometry.dart';

/// Today's route: raw recorded runs (dashed, grey), road-matched geometry on top (solid),
/// start marker, and the latest position with a direction arrow. No customer pins.
class RouteMap extends StatefulWidget {
  const RouteMap({super.key, required this.points, required this.headingDegrees, required this.stationary, this.matched, this.height = 280});

  final List<RoutePoint> points;

  /// Smoothed travel direction; null hides the arrow.
  final double? headingDegrees;
  final bool stationary;
  final MatchedRoute? matched;
  final double height;

  @override
  State<RouteMap> createState() => _RouteMapState();
}

class _RouteMapState extends State<RouteMap> with SingleTickerProviderStateMixin {
  final _controller = MapController();
  late final AnimationController _move = AnimationController(vsync: this, duration: const Duration(milliseconds: 700));
  late LatLng _from;
  late LatLng _to;
  // Unwrapped angle so the arrow always turns the short way, also across 0/360.
  double _angle = 0;
  double? _shownHeading;

  LatLng get _latest => LatLng(widget.points.last.latitude, widget.points.last.longitude);

  @override
  void initState() {
    super.initState();
    _from = _to = _latest;
    _syncHeading();
  }

  @override
  void didUpdateWidget(covariant RouteMap old) {
    super.didUpdateWidget(old);
    final next = _latest;
    if (next.latitude != _to.latitude || next.longitude != _to.longitude) {
      _from = _current;
      _to = next;
      _move.forward(from: 0); // animates only the marker, never the route
    }
    _syncHeading();
  }

  void _syncHeading() {
    // Device / position heading first; the matched road's direction only as a visual fallback.
    final h = widget.headingDegrees ?? _matchedHeading();
    _shownHeading = h;
    if (h != null) _angle += shortestAngleDelta(_angle % 360, h);
  }

  double? _matchedHeading() {
    final parts = [for (final s in widget.matched?.matchedSegments ?? const <MatchedSegment>[]) ...s.parts];
    if (parts.isEmpty) return null;
    return matchedLineBearing(parts, widget.points.last.latitude, widget.points.last.longitude);
  }

  LatLng get _current {
    final t = Curves.easeOut.transform(_move.value);
    return LatLng(_from.latitude + (_to.latitude - _from.latitude) * t, _from.longitude + (_to.longitude - _from.longitude) * t);
  }

  @override
  void dispose() {
    _move.dispose();
    _controller.dispose();
    super.dispose();
  }

  void _zoom(double delta) {
    final cam = _controller.camera;
    _controller.move(cam.center, (cam.zoom + delta).clamp(3, 19));
  }

  void _recenter() => _controller.move(_latest, math.max(_controller.camera.zoom, 16));

  void _fit(List<LatLng> all) {
    if (all.length > 1) {
      _controller.fitCamera(CameraFit.coordinates(coordinates: all, padding: const EdgeInsets.all(32), maxZoom: 17));
    }
  }

  @override
  Widget build(BuildContext context) {
    final raw = [
      for (final run in splitRuns(widget.points)) [for (final p in run) LatLng(p.latitude, p.longitude)],
    ];
    final all = [for (final run in raw) ...run];
    final start = widget.points.first;
    final matchedLines = [
      for (final s in widget.matched?.matchedSegments ?? const <MatchedSegment>[])
        for (final part in s.parts) [for (final c in part) LatLng(c.$1, c.$2)],
    ];

    return ClipRRect(
      borderRadius: BorderRadius.circular(12),
      child: SizedBox(
        height: widget.height,
        child: Stack(children: [
          FlutterMap(
            mapController: _controller,
            options: MapOptions(
              initialCameraFit: all.length > 1 ? CameraFit.coordinates(coordinates: all, padding: const EdgeInsets.all(32), maxZoom: 17) : null,
              initialCenter: _latest,
              initialZoom: 16,
              minZoom: 3,
              maxZoom: 19,
            ),
            children: [
              TileLayer(urlTemplate: AppConfig.mapTileUrl, userAgentPackageName: 'lk.codeplay.rasamuthu_erp_mobile'),
              // Raw recorded points: the record. Dashed where no road match exists.
              PolylineLayer(polylines: [
                for (final run in raw)
                  if (run.length > 1)
                    Polyline(
                      points: run,
                      strokeWidth: matchedLines.isEmpty ? 4 : 2.5,
                      color: matchedLines.isEmpty ? AppColors.accent : AppColors.fgSubtle,
                      pattern: matchedLines.isEmpty ? const StrokePattern.solid() : StrokePattern.dashed(segments: const [6, 6]),
                    ),
                for (final line in matchedLines) Polyline(points: line, strokeWidth: 5, color: AppColors.accent),
              ]),
              MarkerLayer(markers: [
                Marker(
                  point: LatLng(start.latitude, start.longitude),
                  width: 26,
                  height: 26,
                  child: const _EndpointDot(color: AppColors.success, icon: Icons.flag_rounded),
                ),
              ]),
              // Only this layer rebuilds while the marker moves.
              AnimatedBuilder(
                animation: _move,
                builder: (_, _) => MarkerLayer(markers: [
                  Marker(
                    point: _current,
                    width: 44,
                    height: 44,
                    child: DirectionMarker(angleDegrees: _angle, showArrow: _shownHeading != null, stationary: widget.stationary),
                  ),
                ]),
              ),
              SimpleAttributionLayer.singleLink(text: '© OpenStreetMap contributors'),
            ],
          ),
          Positioned(
            right: 8,
            top: 8,
            child: Column(children: [
              MapButton(icon: Icons.add, label: 'Zoom in', onTap: () => _zoom(1)),
              const SizedBox(height: 6),
              MapButton(icon: Icons.remove, label: 'Zoom out', onTap: () => _zoom(-1)),
              const SizedBox(height: 6),
              MapButton(icon: Icons.my_location_rounded, label: 'Centre on current location', onTap: _recenter),
              if (all.length > 1) ...[
                const SizedBox(height: 6),
                MapButton(icon: Icons.fit_screen_rounded, label: 'Show whole route', onTap: () => _fit(all)),
              ],
            ]),
          ),
        ]),
      ),
    );
  }
}

/// Blue dot with a direction arrow. The arrow animates to the new angle (shortest way round)
/// and is hidden when no trustworthy direction exists; a stationary marker is dimmed.
class DirectionMarker extends StatelessWidget {
  const DirectionMarker({super.key, required this.angleDegrees, required this.showArrow, required this.stationary});

  final double angleDegrees;
  final bool showArrow;
  final bool stationary;

  @override
  Widget build(BuildContext context) {
    final color = stationary ? AppColors.fgMuted : AppColors.accent;
    return Stack(alignment: Alignment.center, children: [
      Container(
        width: 36,
        height: 36,
        decoration: BoxDecoration(shape: BoxShape.circle, color: color.withValues(alpha: 0.18)),
      ),
      if (showArrow)
        TweenAnimationBuilder<double>(
          tween: Tween<double>(end: angleDegrees),
          duration: const Duration(milliseconds: 400),
          curve: Curves.easeOut,
          builder: (_, deg, child) => Transform.rotate(angle: deg * math.pi / 180, child: child),
          child: CustomPaint(size: const Size(44, 44), painter: _ArrowPainter(color)),
        ),
      Container(
        width: 18,
        height: 18,
        decoration: BoxDecoration(color: color, shape: BoxShape.circle, border: Border.all(color: Colors.white, width: 3)),
      ),
    ]);
  }
}

class _ArrowPainter extends CustomPainter {
  const _ArrowPainter(this.color);

  final Color color;

  @override
  void paint(Canvas canvas, Size size) {
    final c = size.center(Offset.zero);
    final path = ui.Path()
      ..moveTo(c.dx, c.dy - 21)
      ..lineTo(c.dx + 7, c.dy - 10)
      ..lineTo(c.dx - 7, c.dy - 10)
      ..close();
    canvas.drawPath(path, Paint()..color = color);
    canvas.drawPath(path, Paint()..color = Colors.white..style = PaintingStyle.stroke..strokeWidth = 1.5);
  }

  @override
  bool shouldRepaint(covariant _ArrowPainter old) => old.color != color;
}

class _EndpointDot extends StatelessWidget {
  const _EndpointDot({required this.color, required this.icon});

  final Color color;
  final IconData icon;

  @override
  Widget build(BuildContext context) => Container(
        decoration: BoxDecoration(color: color, shape: BoxShape.circle, border: Border.all(color: Colors.white, width: 2)),
        child: Icon(icon, size: 14, color: Colors.white),
      );
}

class MapButton extends StatelessWidget {
  const MapButton({super.key, required this.icon, required this.label, required this.onTap});

  final IconData icon;
  final String label;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => Semantics(
        button: true,
        label: label,
        child: Material(
          color: Colors.white,
          elevation: 2,
          borderRadius: BorderRadius.circular(8),
          child: InkWell(
            borderRadius: BorderRadius.circular(8),
            onTap: onTap,
            child: SizedBox(width: 36, height: 36, child: Icon(icon, size: 20, color: AppColors.fg)),
          ),
        ),
      );
}
