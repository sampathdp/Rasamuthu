/// When location may be recorded: a daily window in business time (Asia/Colombo, UTC+05:30),
/// except on the representative's days off. The server applies the same rule to uploads.
class TrackingSchedule {
  const TrackingSchedule({this.startMinute = 7 * 60 + 30, this.endMinute = 20 * 60 + 30, this.daysOff = const {}});

  /// Minutes after midnight.
  final int startMinute;
  final int endMinute;

  /// Dates as YYYY-MM-DD.
  final Set<String> daysOff;

  static DateTime _businessTime(DateTime moment) => moment.toUtc().add(const Duration(hours: 5, minutes: 30));

  bool isDayOff(DateTime moment) => daysOff.contains(_businessTime(moment).toIso8601String().substring(0, 10));

  bool inHours(DateTime moment) {
    final t = _businessTime(moment);
    final minute = t.hour * 60 + t.minute;
    return minute >= startMinute && minute < endMinute;
  }

  bool allows(DateTime moment) => inHours(moment) && !isDayOff(moment);

  static String _label(int minute) => '${(minute ~/ 60).toString().padLeft(2, '0')}:${(minute % 60).toString().padLeft(2, '0')}';

  String get startLabel => _label(startMinute);
  String get endLabel => _label(endMinute);

  /// Reads the `GET mobile/tracking-schedule` shape; anything unreadable keeps the default.
  factory TrackingSchedule.fromJson(Map<String, dynamic> json) {
    int? minutes(Object? value) {
      final parts = '$value'.split(':');
      if (parts.length != 2) return null;
      final h = int.tryParse(parts[0]), m = int.tryParse(parts[1]);
      return h == null || m == null ? null : h * 60 + m;
    }

    const fallback = TrackingSchedule();
    return TrackingSchedule(
      startMinute: minutes(json['tracking_start']) ?? fallback.startMinute,
      endMinute: minutes(json['tracking_end']) ?? fallback.endMinute,
      daysOff: {for (final d in (json['days_off'] as List?) ?? const []) '$d'},
    );
  }
}
