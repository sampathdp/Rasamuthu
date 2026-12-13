import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/utils/decimal.dart';
import 'package:rasamuthu_erp_mobile/core/utils/format.dart';

void main() {
  test('Dec multiplies server strings without float error', () {
    expect((Dec.parse('130.0000') * Dec.parse('3')).toFixed(2), '390.00');
    expect((Dec.parse('0.1') + Dec.parse('0.2')).toFixed(2), '0.30');
    expect((Dec.parse('19.99') * Dec.parse('1.005')).round(2).toFixed(2), '20.09');
  });

  test('Dec percent and rounding half away from zero', () {
    expect(Dec.parse('200.00').percent(Dec.parse('12.5')).toFixed(2), '25.00');
    expect(Dec.parse('0.125').round(2).toFixed(2), '0.13');
    expect(Dec.parse('-0.125').round(2).toFixed(2), '-0.13');
  });

  test('Dec rejects invalid input', () {
    expect(Dec.tryParse('abc'), isNull);
    expect(Dec.tryParse(''), isNull);
    expect(Dec.tryParse('1.2.3'), isNull);
  });

  test('money formats with grouping', () {
    expect(money('1485.5'), 'LKR 1,485.50');
    expect(money('1234567.891'), 'LKR 1,234,567.89');
    expect(money('-50'), 'LKR -50.00');
    expect(money(null), '—');
  });

  test('quantity trims trailing zeros', () {
    expect(quantity('10.0000'), '10');
    expect(quantity('2.5000'), '2.5');
  });

  test('todayColombo uses UTC+05:30', () {
    expect(todayColombo(DateTime.utc(2026, 12, 11, 19, 0)), '2026-12-12');
    expect(todayColombo(DateTime.utc(2026, 12, 11, 18, 0)), '2026-12-11');
  });
}
