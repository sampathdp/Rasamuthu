import 'dart:async';
import 'dart:convert';
import 'dart:math' show min;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:ulid/ulid.dart';

import '../../../core/config/app_config.dart';
import '../../../core/errors/api_exception.dart';
import '../../../core/providers.dart';
import '../../../core/utils/json.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../data/gps_store.dart';
import '../data/location_platform.dart';
import '../data/tracking_host.dart';
import '../domain/gps_filter.dart';
import '../domain/heading_estimator.dart';
import '../domain/tracking_schedule.dart';

enum TrackingStatus { stopped, starting, tracking }

enum NetState { unknown, online, offline }

class TrackingState {
  const TrackingState({
    this.status = TrackingStatus.stopped,
    this.access = LocationAccess.unknown,
    this.lastFix,
    this.lastUploadAt,
    this.pendingCount = 0,
    this.connection = NetState.unknown,
    this.message,
    this.intervalSeconds = AppConfig.defaultGpsIntervalSeconds,
    this.uploading = false,
    this.headingDegrees,
    this.stationary = false,
    this.rejectedCount = 0,
    this.uploadFailed = false,
    this.rejectedFixes = 0,
    this.stationaryFixes = 0,
    this.schedule = const TrackingSchedule(),
    this.canStartByItself = true,
  });

  final TrackingStatus status;
  final LocationAccess access;
  final LocationFix? lastFix;
  final DateTime? lastUploadAt;
  final int pendingCount;
  final NetState connection;
  final String? message;
  final int intervalSeconds;
  final bool uploading;

  /// Smoothed travel direction; null when no trustworthy direction exists.
  final double? headingDegrees;

  /// True while within the stationary radius (fixes are not saved).
  final bool stationary;

  /// Points the server rejected, and whether the latest upload attempt failed.
  final int rejectedCount;
  final bool uploadFailed;

  /// Today's counts of fixes that were not route points (counts only, no coordinates).
  final int rejectedFixes;
  final int stationaryFixes;

  /// Working hours and days off.
  final TrackingSchedule schedule;

  /// False when Android will not let tracking start while the app is closed.
  final bool canStartByItself;

  bool get isTracking => status == TrackingStatus.tracking;

  /// Last fix if it is less than 5 minutes old (attached to invoices).
  LocationFix? get recentFix {
    final f = lastFix;
    if (f == null) return null;
    return DateTime.now().toUtc().difference(f.timestamp) < const Duration(minutes: 5) ? f : null;
  }

  TrackingState copyWith({
    TrackingStatus? status,
    LocationAccess? access,
    LocationFix? lastFix,
    DateTime? lastUploadAt,
    int? pendingCount,
    NetState? connection,
    String? message,
    bool clearMessage = false,
    int? intervalSeconds,
    bool? uploading,
    double? headingDegrees,
    bool? stationary,
    int? rejectedCount,
    bool? uploadFailed,
    int? rejectedFixes,
    int? stationaryFixes,
    TrackingSchedule? schedule,
    bool? canStartByItself,
  }) =>
      TrackingState(
        status: status ?? this.status,
        access: access ?? this.access,
        lastFix: lastFix ?? this.lastFix,
        lastUploadAt: lastUploadAt ?? this.lastUploadAt,
        pendingCount: pendingCount ?? this.pendingCount,
        connection: connection ?? this.connection,
        message: clearMessage ? null : (message ?? this.message),
        intervalSeconds: intervalSeconds ?? this.intervalSeconds,
        uploading: uploading ?? this.uploading,
        headingDegrees: headingDegrees ?? this.headingDegrees,
        stationary: stationary ?? this.stationary,
        rejectedCount: rejectedCount ?? this.rejectedCount,
        uploadFailed: uploadFailed ?? this.uploadFailed,
        rejectedFixes: rejectedFixes ?? this.rejectedFixes,
        stationaryFixes: stationaryFixes ?? this.stationaryFixes,
        schedule: schedule ?? this.schedule,
        canStartByItself: canStartByItself ?? this.canStartByItself,
      );
}

final locationPlatformProvider = Provider<LocationPlatform>((ref) => GeolocatorPlatformImpl());

final trackingProvider = NotifierProvider<TrackingController, TrackingState>(TrackingController.new);

/// Current UTC time; replaced in tests.
final trackingClockProvider = Provider<DateTime Function()>((ref) => () => DateTime.now().toUtc());

/// Used until the server's schedule has been read.
final defaultTrackingScheduleProvider = Provider<TrackingSchedule>((ref) => const TrackingSchedule());

/// Transparent GPS tracking inside working hours.
///
/// - Nothing is collected until permission is granted (asked once, after sign-in).
/// - Tracking starts and stops by itself with working hours; with "Allow all the time" also
///   while the app is closed. Nothing is recorded outside those hours or on a day off.
/// - While tracking, Android shows a persistent notification (foreground service).
/// - Points are saved locally first, then uploaded; a failed upload never discards them.
/// - The representative has no off switch; signing out ends it.
class TrackingController extends Notifier<TrackingState> {
  StreamSubscription<LocationFix>? _sub;
  Timer? _uploadTimer;
  Timer? _restartTimer;
  DateTime? _lastRecorded;
  bool _streamError = false;
  bool _restartingStream = false;

  /// When the stream last started or delivered a position.
  DateTime? _streamAliveAt;
  final GpsFilter _filter = GpsFilter();
  int _diagRejected = 0;
  int _diagStationary = 0;
  int _diagSinceSave = 0;
  String _diagDay = '';
  final HeadingEstimator _heading = HeadingEstimator();

  /// Wait before re-subscribing after the platform location stream failed or ended.
  static Duration streamRestartDelay = const Duration(seconds: 15);

  /// Positions are requested every few seconds, so a stream silent for this long is restarted.
  static const streamSilenceLimit = Duration(seconds: 90);

  static const _intervalKey = 'gps.interval_seconds';
  static const _diagKey = 'gps.fix_counts';
  static const _scheduleKey = 'gps.schedule';

  static const _trackingText = 'Your location is shared with the ERP during working hours.';

  Future<void>? _ready;

  DateTime get _now => ref.read(trackingClockProvider)();

  LocationPlatform get _platform => ref.read(locationPlatformProvider);
  GpsStore get _store => ref.read(gpsStoreProvider);
  TrackingHost get _host => ref.read(trackingHostProvider);

  @override
  TrackingState build() {
    ref.onDispose(_teardown);
    // Stop tracking when the user signs out.
    ref.listen(sessionProvider.select((s) => s.status), (prev, next) {
      if (next == SessionStatus.authenticated) return;
      if (state.isTracking) stop();
      if (prev == SessionStatus.authenticated) _host.disable().ignore();
      // The next representative on this phone has their own days off.
      state = state.copyWith(schedule: ref.read(defaultTrackingScheduleProvider));
      SharedPreferences.getInstance().then((p) => p.remove(_scheduleKey)).ignore();
    });
    _ready = Future.microtask(_init);
    return TrackingState(schedule: ref.read(defaultTrackingScheduleProvider));
  }

  Future<void> _init() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      final saved = prefs.getInt(_intervalKey);
      final cached = prefs.getString(_scheduleKey);
      if (cached != null) state = state.copyWith(schedule: TrackingSchedule.fromJson(asMap(jsonDecode(cached)) ?? const {}));
      final access = await _platform.check();
      final pending = await _store.pendingCount();
      // Read `state` only after every await, so a change made meanwhile (e.g. Start) is kept.
      await _loadDiagnostics(prefs);
      final rejectedPoints = await _store.rejectedCount();
      state = state.copyWith(
          access: access,
          intervalSeconds: saved ?? state.intervalSeconds,
          pendingCount: pending,
          rejectedCount: rejectedPoints,
          rejectedFixes: _diagRejected,
          stationaryFixes: _diagStationary);
    } catch (_) {
      // Platform channels are unavailable in some test environments.
    }
  }

  /// Reads working hours and days off. Offline, the last saved copy stays in use.
  Future<void> refreshSchedule() async {
    await _ready;
    try {
      final device = await ref.read(deviceIdentityProvider).facts();
      final data = asMap(await ref.read(apiClientProvider).getData('mobile/tracking-schedule', headers: {'X-Device-Id': device.identifier}));
      if (data == null) return;
      state = state.copyWith(schedule: TrackingSchedule.fromJson(data));
      (await SharedPreferences.getInstance()).setString(_scheduleKey, jsonEncode(data));
    } catch (_) {}
  }

  /// Starts or stops tracking to match the schedule. Without "Allow all the time" Android
  /// only allows a start while the app is on screen ([foreground]).
  Future<void> applySchedule({bool foreground = true}) async {
    await _ready;
    final session = ref.read(sessionProvider);
    if (session.status != SessionStatus.authenticated) return;
    if (!session.deviceActive || !session.can(Perm.mobileSync)) {
      if (state.isTracking) await stop();
      await _host.stop();
      return;
    }
    final schedule = state.schedule;
    await _host.setSchedule(schedule.startMinute, schedule.endMinute);
    if (!schedule.inHours(_now)) {
      if (state.isTracking) await stop();
      await _host.stop();
      return;
    }
    final access = await _platform.check();
    state = state.copyWith(access: access, canStartByItself: await _platform.canStartByItself());
    final canRun = foreground || access == LocationAccess.always;
    if (schedule.isDayOff(_now)) {
      if (state.isTracking) await stop();
      // Stays running so that a cancelled day off takes effect without opening the app.
      if (canRun) await _host.start('Day off: your location is not recorded.');
      return;
    }
    await _restartIfSilent();
    if (!canRun || state.status == TrackingStatus.starting) return;
    if (access == LocationAccess.servicesDisabled) {
      await _host.start('Turn on location (GPS) so your route can be recorded.');
      return;
    }
    if (access != LocationAccess.whileInUse && access != LocationAccess.always) return;
    if (state.isTracking) {
      await _host.start(_trackingText);
    } else {
      await start();
    }
  }

  /// Asks, in the order Android requires, for everything tracking needs to run by itself.
  Future<void> setUpPermissions() async {
    var access = await requestPermission();
    if (access == LocationAccess.whileInUse) {
      await _platform.requestNotifications();
      await _platform.requestBackground();
      access = await _platform.check();
      state = state.copyWith(access: access);
    }
    if (access == LocationAccess.always) {
      await _platform.requestExactAlarm();
      await _platform.openBatterySettings();
    }
    await applySchedule();
  }

  Future<void> refreshAccess() async {
    final access = await _platform.check();
    state = state.copyWith(access: access);
  }

  Future<void> setInterval(int seconds) async {
    final value = seconds.clamp(15, 900);
    state = state.copyWith(intervalSeconds: value);
    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.setInt(_intervalKey, value);
    } catch (_) {}
    await restartStream();
  }

  /// Requests foreground location permission. Call after the explanation screen.
  Future<LocationAccess> requestPermission() async {
    final access = await _platform.requestForeground();
    state = state.copyWith(access: access);
    return access;
  }

  Future<void> openSettings() async {
    if (state.access == LocationAccess.servicesDisabled) {
      await _platform.openLocationSettings();
    } else {
      await _platform.openAppSettings();
    }
  }

  Future<bool> start() async {
    if (state.isTracking || state.status == TrackingStatus.starting) return state.isTracking;
    final session = ref.read(sessionProvider);
    if (!session.can(Perm.mobileSync)) {
      state = state.copyWith(message: 'Your account is not permitted to send location data.');
      return false;
    }
    if (!session.deviceActive) {
      state = state.copyWith(message: 'This device must be approved by an administrator before tracking can start.');
      return false;
    }
    if (!state.schedule.allows(_now)) {
      state = state.copyWith(
          message: state.schedule.isDayOff(_now)
              ? 'Today is marked as your day off: location is not tracked.'
              : 'Location is tracked only from ${state.schedule.startLabel} to ${state.schedule.endLabel}.');
      return false;
    }
    state = state.copyWith(status: TrackingStatus.starting, clearMessage: true);
    final access = await _platform.check();
    if (access != LocationAccess.whileInUse && access != LocationAccess.always) {
      state = state.copyWith(status: TrackingStatus.stopped, access: access, message: _accessMessage(access));
      return false;
    }
    // Android 13+: the tracking notification needs notification permission to be visible.
    await _platform.requestNotifications();
    state = state.copyWith(access: access);
    await _host.start(_trackingText);
    await _seedFilter();
    _startStream();
    _uploadTimer?.cancel();
    _uploadTimer = Timer.periodic(Duration(seconds: (state.intervalSeconds * 2).clamp(60, 600)), (_) => uploadNow());
    state = state.copyWith(status: TrackingStatus.tracking);
    unawaited(uploadNow());
    return true;
  }

  /// Requests positions again. Also needed when the app's screen closes: the location plugin then
  /// stops the updates without reporting an error or ending the stream.
  Future<void> restartStream() async {
    if (!state.isTracking || _restartingStream) return;
    _restartingStream = true;
    try {
      await _stopStream();
      // Tracking may have been stopped meanwhile.
      if (state.isTracking) _startStream();
    } finally {
      _restartingStream = false;
    }
  }

  Future<void> _restartIfSilent() async {
    final alive = _streamAliveAt;
    // Without a subscription a restart is already scheduled.
    if (_sub == null || alive == null || _now.difference(alive) < streamSilenceLimit) return;
    await restartStream();
  }

  void _startStream() {
    _restartTimer?.cancel();
    _streamAliveAt = _now;
    _sub = _platform
        .positions(
            interval: Duration(seconds: min(state.intervalSeconds, AppConfig.gpsRequestSeconds)),
            distanceFilterMeters: AppConfig.gpsDistanceFilterMeters)
        .listen(
      _onFix,
      onError: (Object e) {
        _streamError = true;
        state = state.copyWith(message: 'Location error: $e Retrying automatically.');
        _scheduleRestart();
      },
      // The platform stream ends after some errors (for example location services turned
      // off). While the representative still has tracking on, keep trying to resume it.
      onDone: _scheduleRestart,
      cancelOnError: true,
    );
  }

  void _scheduleRestart() {
    _sub = null;
    if (!state.isTracking) return;
    _restartTimer?.cancel();
    _restartTimer = Timer(streamRestartDelay, () {
      if (state.isTracking && _sub == null) _startStream();
    });
  }

  Future<void> _stopStream() async {
    _restartTimer?.cancel();
    _restartTimer = null;
    final sub = _sub;
    _sub = null;
    await sub?.cancel();
  }

  Future<void> _onFix(LocationFix fix) async {
    _streamAliveAt = _now;
    if (!state.isTracking && state.status != TrackingStatus.starting) return;
    if (!state.schedule.allows(fix.timestamp)) {
      // The minute timer can be late while the phone sleeps.
      if (!state.schedule.allows(_now)) await stop();
      return;
    }
    // Enforce the sampling interval even if the platform delivers updates faster.
    final last = _lastRecorded;
    final minGap = Duration(seconds: (state.intervalSeconds * 0.8).floor());
    if (last != null && fix.timestamp.difference(last) < minGap) {
      state = state.copyWith(lastFix: fix);
      return;
    }
    final decision = _filter.evaluate(FilterFix(
      latitude: fix.latitude,
      longitude: fix.longitude,
      timestamp: fix.timestamp,
      accuracy: fix.accuracy,
      speed: fix.speed,
    ));
    if (decision != FixDecision.accept) {
      // Not a route point: shown as the latest fix but never queued or uploaded.
      if (decision == FixDecision.stationary) {
        _diagStationary++;
      } else if (decision != FixDecision.awaitingConfirmation) {
        _diagRejected++;
      }
      unawaited(_saveDiagnostics());
      state = state.copyWith(
          lastFix: fix, stationary: decision == FixDecision.stationary, rejectedFixes: _diagRejected, stationaryFixes: _diagStationary);
      return;
    }
    _lastRecorded = fix.timestamp;
    final heading = _heading.update(
      latitude: fix.latitude,
      longitude: fix.longitude,
      accuracy: fix.accuracy,
      speed: fix.speed,
      deviceHeading: fix.heading,
    );
    await _store.insert(GpsPoint(
      clientPointId: Ulid().toString(),
      latitude: fix.latitude,
      longitude: fix.longitude,
      accuracyMeters: fix.accuracy,
      speedMps: fix.speed,
      headingDegrees: fix.heading == null ? null : fix.heading!.round() % 360,
      recordedAt: fix.timestamp,
    ));
    final pending = await _store.pendingCount();
    final recovered = _streamError;
    _streamError = false;
    state = state.copyWith(lastFix: fix, pendingCount: pending, clearMessage: recovered, headingDegrees: heading, stationary: false);
  }

  /// The filter's reference point survives an app restart, so a restart is not read as movement.
  Future<void> _seedFilter() async {
    try {
      final last = await _store.lastPoint();
      if (last == null || DateTime.now().toUtc().difference(last.recordedAt) > const Duration(hours: 6)) return;
      _filter.seed(FilterFix(
        latitude: last.latitude,
        longitude: last.longitude,
        timestamp: last.recordedAt,
        accuracy: last.accuracyMeters,
        speed: last.speedMps,
      ));
    } catch (_) {}
  }

  static String _today() => DateTime.now().toUtc().add(const Duration(hours: 5, minutes: 30)).toIso8601String().substring(0, 10);

  Future<void> _loadDiagnostics(SharedPreferences prefs) async {
    final raw = prefs.getString(_diagKey);
    _diagDay = _today();
    if (raw == null) return;
    final parts = raw.split('|'); // day|rejected|stationary
    if (parts.length == 3 && parts[0] == _diagDay) {
      _diagRejected = int.tryParse(parts[1]) ?? 0;
      _diagStationary = int.tryParse(parts[2]) ?? 0;
    }
  }

  /// Counts only, never coordinates. Written every 20 events so stationary tracking causes almost no writes.
  Future<void> _saveDiagnostics({bool force = false}) async {
    final day = _today();
    if (day != _diagDay) {
      _diagDay = day;
      _diagRejected = 0;
      _diagStationary = 0;
    }
    if (!force && ++_diagSinceSave < 20) return;
    _diagSinceSave = 0;
    try {
      (await SharedPreferences.getInstance()).setString(_diagKey, '$_diagDay|$_diagRejected|$_diagStationary');
    } catch (_) {}
  }

  Future<void> uploadNow() async {
    if (state.uploading) return;
    state = state.copyWith(uploading: true);
    try {
      final result = await _store.upload();
      final err = result.error;
      // Await before reading `state`, so a change made meanwhile (e.g. Stop) is not overwritten.
      final rejected = await _store.rejectedCount();
      state = state.copyWith(
        uploading: false,
        pendingCount: result.remaining,
        lastUploadAt: result.uploaded > 0 ? DateTime.now() : null,
        rejectedCount: rejected,
        uploadFailed: err != null,
        connection: err == null
            ? NetState.online
            : (err.kind == ApiFailureKind.network ? NetState.offline : NetState.online),
        message: err == null ? null : 'Upload: ${err.userMessage}',
        clearMessage: err == null,
      );
      await _store.purgeUploaded();
    } catch (e) {
      state = state.copyWith(uploading: false, uploadFailed: true, message: 'Upload failed: $e');
    }
  }

  Future<void> stop() async {
    // First, so that a restart in progress does not start the positions again.
    state = state.copyWith(status: TrackingStatus.stopped, stationary: false);
    await _stopStream();
    _uploadTimer?.cancel();
    _uploadTimer = null;
    _lastRecorded = null;
    _filter.reset();
    _heading.reset();
    await _saveDiagnostics(force: true);
    // Points already recorded are sent once more; nothing new is collected.
    if (ref.read(sessionProvider).status == SessionStatus.authenticated) {
      await uploadNow();
    }
  }

  void _teardown() {
    _restartTimer?.cancel();
    _sub?.cancel();
    _uploadTimer?.cancel();
  }

  static String _accessMessage(LocationAccess a) => switch (a) {
        LocationAccess.servicesDisabled => 'Location services are turned off. Turn them on to start tracking.',
        LocationAccess.denied => 'Location permission is needed to start tracking.',
        LocationAccess.deniedForever => 'Location permission was denied permanently. Allow it in the app settings.',
        _ => 'Location permission is not available.',
      };
}
