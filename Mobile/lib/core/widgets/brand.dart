import 'dart:math' as math;

import 'package:flutter/material.dart';

import '../theme/app_theme.dart';

/// Rounded gradient tile with the app's delivery-truck mark.
class BrandMark extends StatelessWidget {
  const BrandMark({super.key, this.size = 56});

  final double size;

  @override
  Widget build(BuildContext context) => Container(
        width: size,
        height: size,
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(size * 0.3),
          gradient: const LinearGradient(
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
            colors: [Color(0xFF4B7BFF), AppColors.accent, Color(0xFF1E3F9E)],
          ),
          boxShadow: [
            BoxShadow(color: AppColors.accent.withValues(alpha: 0.45), blurRadius: size * 0.5, offset: Offset(0, size * 0.15)),
          ],
          border: Border.all(color: Colors.white.withValues(alpha: 0.18)),
        ),
        child: Icon(Icons.local_shipping_rounded, color: Colors.white, size: size * 0.5),
      );
}

/// Deep navy backdrop with soft accent glows and a faint route-line pattern.
class BrandBackdrop extends StatelessWidget {
  const BrandBackdrop({super.key, this.child});

  final Widget? child;

  @override
  Widget build(BuildContext context) => DecoratedBox(
        decoration: const BoxDecoration(
          gradient: LinearGradient(
            begin: Alignment.topCenter,
            end: Alignment.bottomCenter,
            colors: [Color(0xFF0E1426), AppColors.navy, AppColors.navy2],
          ),
        ),
        child: Stack(fit: StackFit.expand, children: [
          const Positioned(top: -120, right: -90, child: _Glow(size: 320, color: AppColors.accent, opacity: 0.35)),
          const Positioned(top: 140, left: -140, child: _Glow(size: 280, color: Color(0xFF6A4BFF), opacity: 0.18)),
          const Positioned.fill(child: CustomPaint(painter: _RoutePainter())),
          ?child,
        ]),
      );
}

class _Glow extends StatelessWidget {
  const _Glow({required this.size, required this.color, required this.opacity});

  final double size;
  final Color color;
  final double opacity;

  @override
  Widget build(BuildContext context) => IgnorePointer(
        child: Container(
          width: size,
          height: size,
          decoration: BoxDecoration(
            shape: BoxShape.circle,
            gradient: RadialGradient(colors: [color.withValues(alpha: opacity), color.withValues(alpha: 0)]),
          ),
        ),
      );
}

/// Dotted curves suggesting delivery routes.
class _RoutePainter extends CustomPainter {
  const _RoutePainter();

  @override
  void paint(Canvas canvas, Size size) {
    // The first frame can be laid out at 0x0 (dividing by width gives NaN).
    if (size.width <= 0 || size.height <= 0) return;
    final dot = Paint()..color = Colors.white.withValues(alpha: 0.07);
    void route(double y0, double amp, double phase) {
      for (double x = -10; x < size.width + 10; x += 9) {
        final y = y0 + math.sin(x / size.width * math.pi * 1.6 + phase) * amp;
        canvas.drawCircle(Offset(x, y), 1.3, dot);
      }
    }

    route(size.height * 0.16, 34, 0.4);
    route(size.height * 0.30, 26, 2.2);
    route(size.height * 0.62, 40, 1.1);
    final pin = Paint()..color = AppColors.accent.withValues(alpha: 0.35);
    canvas.drawCircle(Offset(size.width * 0.82, size.height * 0.16 + math.sin(0.82 * math.pi * 1.6 + 0.4) * 34), 3.2, pin);
    canvas.drawCircle(Offset(size.width * 0.18, size.height * 0.30 + math.sin(0.18 * math.pi * 1.6 + 2.2) * 26), 3.2, pin);
  }

  @override
  bool shouldRepaint(covariant CustomPainter oldDelegate) => false;
}
