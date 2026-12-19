import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:ulid/ulid.dart';

import '../../../core/config/app_config.dart';
import '../../../core/errors/api_exception.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../data/gps_store.dart';
import '../data/location_platform.dart';
import '../domain/gps_filter.dart';
import '../domain/heading_estimator.dart';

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
      );
}

final locationPlatformProvider = Provider<LocationPlatform>((ref) => GeolocatorPlatformImpl());

final trackingProvider = NotifierProvider<TrackingController, TrackingState>(TrackingController.new);

/// Transparent, representative-controlled GPS tracking.
///
/// - Nothing is collected until the representative presses Start and permission is granted.
/// - While tracking, Android shows a persistent notification (foreground service).
/// - Points are saved locally first, then uploaded; a failed upload never discards them.
/// - Stop ends collection immediately and tries one last upload of what was already recorded.
class TrackingController extends Notifier<TrackingState> {
  StreamSubscription<LocationFix>? _sub;
  Timer? _uploadTimer;
  Timer? _restartTimer;
  DateTime? _lastRecorded;
  bool _streamError = false;
  final GpsFilter _filter = GpsFilter();
  int _diagRejected = 0;
  int _diagStationary = 0;
  int _diagSinceSave = 0;
  String _diagDay = '';
  final HeadingEstimator _heading = HeadingEstimator();

  /// Wait before re-subscribing after the platform location stream failed or ended.
  static Duration streamRestartDelay = const Duration(seconds: 15);

  static const _intervalKey = 'gps.interval_seconds';
  static const _diagKey = 'gps.fix_counts';

  LocationPlatform get _platform => ref.read(locationPlatformProvider);
  GpsStore get _store => ref.read(gpsStoreProvider);

  @override
  TrackingState build() {
    ref.onDispose(_teardown);
    // Stop tracking when the user signs out.
    ref.listen(sessionProvider.select((s) => s.status), (prev, next) {
      if (next != SessionStatus.authenticated && state.isTracking) stop();
    });
    Future.microtask(_init);
    return const TrackingState();
  }

  Future<void> _init() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      final saved = prefs.getInt(_intervalKey);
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
    if (state.isTracking) {
      await _stopStream();
      _startStream();
    }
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
    state = state.copyWith(status: TrackingStatus.starting, clearMessage: true);
    final access = await _platform.check();
    if (access != LocationAccess.whileInUse && access != LocationAccess.always) {
      state = state.copyWith(status: TrackingStatus.stopped, access: access, message: _accessMessage(access));
      return false;
    }
    // Android 13+: the tracking notification needs notification permission to be visible.
    await _platform.requestNotifications();
    state = state.copyWith(access: access);
    await _seedFilter();
    _startStream();
    _uploadTimer?.cancel();
    _uploadTimer = Timer.periodic(Duration(seconds: (state.intervalSeconds * 2).clamp(60, 600)), (_) => uploadNow());
    state = state.copyWith(status: TrackingStatus.tracking);
    unawaited(uploadNow());
    return true;
  }

  void _startStream() {
    _restartTimer?.cancel();
    _sub = _platform
        .positions(interval: Duration(seconds: state.intervalSeconds), distanceFilterMeters: AppConfig.gpsDistanceFilterMeters)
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
    await _sub?.cancel();
    _sub = null;
  }

  Future<void> _onFix(LocationFix fix) async {
    if (!state.isTracking && state.status != TrackingStatus.starting) return;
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
    await _stopStream();
    _uploadTimer?.cancel();
    _uploadTimer = null;
    _lastRecorded = null;
    _filter.reset();
    _heading.reset();
    await _saveDiagnostics(force: true);
    state = state.copyWith(status: TrackingStatus.stopped, stationary: false);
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
