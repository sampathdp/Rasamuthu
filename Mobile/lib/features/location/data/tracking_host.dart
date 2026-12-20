import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

/// The Android service and alarms that keep the app running during working hours, so tracking
/// works while the app is closed. Failures (tests, other platforms) are ignored: tracking then
/// runs only while the app is open.
class TrackingHost {
  static const _channel = MethodChannel('rasamuthu/tracking_host');

  Future<void> _call(String method, [Map<String, Object?>? arguments]) async {
    try {
      await _channel.invokeMethod<void>(method, arguments);
    } catch (_) {}
  }

  /// Sets the alarms that wake the app at the start of each day.
  Future<void> setSchedule(int startMinute, int endMinute) => _call('setSchedule', {'startMinute': startMinute, 'endMinute': endMinute});

  /// Shows the notification and keeps the app running; calling again only changes the text.
  Future<void> start(String text) => _call('start', {'text': text});

  Future<void> stop() => _call('stop');

  /// Also removes the alarms (signed out).
  Future<void> disable() => _call('disable');
}

final trackingHostProvider = Provider<TrackingHost>((ref) => TrackingHost());
