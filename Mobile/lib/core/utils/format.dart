import 'package:intl/intl.dart';

import 'decimal.dart';

/// Formats a backend money string ("1485.5" -> "LKR 1,485.50") without converting to float.
String money(String? value, {String currency = 'LKR', bool withCurrency = true}) {
  final d = Dec.tryParse(value);
  if (d == null) return '—';
  final fixed = d.toFixed(2);
  final negative = fixed.startsWith('-');
  final body = negative ? fixed.substring(1) : fixed;
  final parts = body.split('.');
  final grouped = parts[0].replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => ',');
  final text = '${negative ? '-' : ''}$grouped.${parts.length > 1 ? parts[1] : '00'}';
  return withCurrency ? '$currency $text' : text;
}

String moneyDec(Dec value, {bool withCurrency = true}) => money(value.toFixed(2), withCurrency: withCurrency);

/// Quantity without trailing zeros ("10.0000" -> "10", "2.5000" -> "2.5").
String quantity(String? value) {
  final d = Dec.tryParse(value);
  if (d == null) return '—';
  var s = d.toFixed(4);
  if (s.contains('.')) {
    s = s.replaceFirst(RegExp(r'0+$'), '');
    s = s.replaceFirst(RegExp(r'\.$'), '');
  }
  return s;
}

/// Business date (YYYY-MM-DD) to "12 Dec 2026".
String businessDate(String? ymd) {
  if (ymd == null || ymd.isEmpty) return '—';
  final parsed = DateTime.tryParse(ymd);
  if (parsed == null) return ymd;
  return DateFormat('d MMM yyyy').format(parsed);
}

/// ISO timestamp (UTC) to local "12 Dec, 14:05".
String timestamp(String? iso) {
  if (iso == null || iso.isEmpty) return '—';
  final parsed = DateTime.tryParse(iso);
  if (parsed == null) return iso;
  return DateFormat('d MMM, HH:mm').format(parsed.toLocal());
}

String timeOfDay(DateTime? t) => t == null ? '—' : DateFormat('HH:mm:ss').format(t.toLocal());

/// Today's business date in Asia/Colombo (UTC+05:30, no daylight saving).
String todayColombo([DateTime? now]) {
  final colombo = (now ?? DateTime.now()).toUtc().add(const Duration(hours: 5, minutes: 30));
  return DateFormat('yyyy-MM-dd').format(colombo);
}

String titleCase(String? s) {
  if (s == null || s.isEmpty) return '—';
  return s.split(RegExp(r'[_\s]+')).map((w) => w.isEmpty ? w : '${w[0].toUpperCase()}${w.substring(1)}').join(' ');
}
