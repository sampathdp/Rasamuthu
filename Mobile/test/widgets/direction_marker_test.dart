import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/features/location/presentation/route_map.dart';

double? _rotation(WidgetTester t) {
  final finder = find.byType(Transform);
  for (final e in finder.evaluate()) {
    final w = e.widget as Transform;
    if (w.child is CustomPaint) return math.atan2(w.transform.storage[1], w.transform.storage[0]) * 180 / math.pi;
  }
  return null;
}

Widget _host(double angle, {bool arrow = true, bool stationary = false}) => MaterialApp(
      home: Center(child: DirectionMarker(angleDegrees: angle, showArrow: arrow, stationary: stationary)),
    );

void main() {
  testWidgets('arrow points to the given heading', (t) async {
    await t.pumpWidget(_host(90));
    await t.pumpAndSettle();
    expect(_rotation(t), closeTo(90, 0.5));
  });

  testWidgets('arrow turns the short way through north (unwrapped angle, no spin back)', (t) async {
    await t.pumpWidget(_host(350));
    await t.pumpAndSettle();
    await t.pumpWidget(_host(370)); // 350 -> 10 degrees is +20, not -340
    await t.pump(const Duration(milliseconds: 200));
    final mid = _rotation(t)!;
    // atan2 reports -180..180; mid-way must be between 350 and 370 degrees, i.e. near north
    expect(mid.abs() < 30 || (mid - -10).abs() < 30, isTrue, reason: 'rotation $mid');
    await t.pumpAndSettle();
    expect(_rotation(t)!.abs(), closeTo(10, 0.5));
  });

  testWidgets('no arrow when direction is unknown', (t) async {
    await t.pumpWidget(_host(0, arrow: false));
    await t.pumpAndSettle();
    expect(_rotation(t), isNull);
  });
}
