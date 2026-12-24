/// Minimal fixed-point decimal for **display and preview** of server-provided strings.
///
/// The backend sends money and quantities as strings so clients never use floats. This class
/// keeps that guarantee for the few preview figures the app shows before submission
/// (price x quantity). Final amounts always come from the server.
class Dec implements Comparable<Dec> {
  const Dec._(this._units);

  /// Internal scale: 6 decimal places.
  static const int scale = 6;
  static final BigInt _factor = BigInt.from(10).pow(scale);

  final BigInt _units;

  static final Dec zero = Dec._(BigInt.zero);

  static Dec? tryParse(String? input) {
    if (input == null) return null;
    final s = input.trim();
    if (s.isEmpty) return null;
    final match = RegExp(r'^([+-])?(\d*)(?:\.(\d*))?$').firstMatch(s);
    if (match == null) return null;
    final negative = match.group(1) == '-';
    final whole = match.group(2) ?? '';
    var frac = match.group(3) ?? '';
    if (whole.isEmpty && frac.isEmpty) return null;
    var roundUp = false;
    if (frac.length > scale) {
      roundUp = int.parse(frac[scale]) >= 5;
      frac = frac.substring(0, scale);
    }
    frac = frac.padRight(scale, '0');
    var units = BigInt.parse(whole.isEmpty ? '0' : whole) * _factor + BigInt.parse(frac);
    if (roundUp) units += BigInt.one;
    return Dec._(negative ? -units : units);
  }

  static Dec parse(String? input) => tryParse(input) ?? zero;

  static Dec fromInt(int v) => Dec._(BigInt.from(v) * _factor);

  Dec operator +(Dec o) => Dec._(_units + o._units);
  Dec operator -(Dec o) => Dec._(_units - o._units);
  Dec operator *(Dec o) => Dec._(_divRound(_units * o._units, _factor));

  /// Percentage of this value, e.g. `amount.percent(Dec.parse('10'))`.
  Dec percent(Dec pct) => Dec._(_divRound(_units * pct._units, _factor * BigInt.from(100)));

  bool operator <(Dec o) => _units < o._units;
  bool operator >(Dec o) => _units > o._units;
  bool operator <=(Dec o) => _units <= o._units;
  bool operator >=(Dec o) => _units >= o._units;

  bool get isZero => _units == BigInt.zero;
  bool get isNegative => _units < BigInt.zero;

  /// `this / divisor` rounded up to [places] decimals. Both must be positive.
  Dec ceilDiv(Dec divisor, int places) {
    final step = BigInt.from(10).pow(places);
    final n = _units * step;
    final q = n ~/ divisor._units;
    final up = n.remainder(divisor._units) == BigInt.zero ? q : q + BigInt.one;
    return Dec._(up * _factor ~/ step);
  }

  /// How many whole times [divisor] fits into this value. Both must be positive.
  Dec wholeTimes(Dec divisor) => Dec.fromInt((_units ~/ divisor._units).toInt());

  /// `this * times / divisor`, rounded half away from zero.
  Dec mulDiv(Dec times, Dec divisor) => Dec._(_divRound(_units * times._units, divisor._units));

  /// Rounds half away from zero to [places] decimals.
  Dec round(int places) {
    final step = BigInt.from(10).pow(scale - places);
    return Dec._(_divRound(_units, step) * step);
  }

  static BigInt _divRound(BigInt a, BigInt b) {
    final q = a ~/ b;
    final r = a.remainder(b).abs();
    if (r * BigInt.two >= b.abs()) {
      return (a.isNegative != b.isNegative) ? q - BigInt.one : q + BigInt.one;
    }
    return q;
  }

  /// Plain string with [places] decimals, e.g. `1485.00`.
  String toFixed(int places) {
    final r = round(places)._units;
    final negative = r.isNegative;
    final abs = r.abs();
    final whole = abs ~/ _factor;
    final frac = (abs % _factor).toString().padLeft(scale, '0').substring(0, places);
    final body = places == 0 ? whole.toString() : '$whole.$frac';
    return negative ? '-$body' : body;
  }

  @override
  int compareTo(Dec other) => _units.compareTo(other._units);

  @override
  bool operator ==(Object other) => other is Dec && other._units == _units;

  @override
  int get hashCode => _units.hashCode;

  @override
  String toString() => toFixed(scale);
}
