import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../application/tracking_controller.dart';
import '../data/gps_store.dart';
import '../data/matched_route_repository.dart';
import '../domain/route_geometry.dart';
import 'route_map.dart';
import '../data/location_platform.dart';

/// Points recorded on this device today (Asia/Colombo day), from the local store.
final todayLocalPointsProvider = FutureProvider.autoDispose<List<GpsPoint>>((ref) {
  ref.watch(trackingProvider.select((s) => s.pendingCount));
  final nowColombo = DateTime.now().toUtc().add(const Duration(hours: 5, minutes: 30));
  final startColomboAsUtc = DateTime.utc(nowColombo.year, nowColombo.month, nowColombo.day).subtract(const Duration(hours: 5, minutes: 30));
  return ref.watch(gpsStoreProvider).since(startColomboAsUtc);
});

class LocationScreen extends ConsumerWidget {
  const LocationScreen({super.key});

  Future<void> _setUp(BuildContext context, WidgetRef ref) async {
    final agreed = await showModalBottomSheet<bool>(
      context: context,
      showDragHandle: true,
      isScrollControlled: true,
      builder: (_) => const _PermissionExplainer(),
    );
    if (agreed != true) return;
    await ref.read(trackingProvider.notifier).setUpPermissions();
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final t = ref.watch(trackingProvider);
    final session = ref.watch(sessionProvider);
    final ctrl = ref.read(trackingProvider.notifier);

    return Scaffold(
      appBar: AppBar(
        title: const Text('Location'),
        actions: [
          Padding(padding: const EdgeInsets.only(right: 16), child: _ConnectionPill(state: t.connection)),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () async {
          await ctrl.refreshAccess();
          ref.invalidate(todayLocalPointsProvider);
        },
        child: ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 32), children: [
          _HeroCard(
            state: t,
          ),
          const SizedBox(height: 12),
          if (!session.deviceActive)
            const Padding(
              padding: EdgeInsets.only(bottom: 12),
              child: Notice(
                tone: NoticeTone.warning,
                title: 'Device not approved',
                message: 'Location can only be sent from a device approved by an administrator.',
              ),
            ),
          _AccessNotice(access: t.access, onOpenSettings: ctrl.openSettings),
          if (t.access == LocationAccess.denied || t.access == LocationAccess.whileInUse)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: Notice(
                tone: NoticeTone.warning,
                title: 'Finish location setup',
                message: 'Choose "Allow all the time" so your route is recorded even when the app is closed.',
                action: TextButton(onPressed: () => _setUp(context, ref), child: const Text('Set up')),
              ),
            ),
          if (t.access == LocationAccess.always && !t.canStartByItself)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: Notice(
                tone: NoticeTone.warning,
                title: 'Finish location setup',
                message: 'Allow "Alarms & reminders" so tracking starts by itself each morning.',
                action: TextButton(onPressed: () => _setUp(context, ref), child: const Text('Set up')),
              ),
            ),
          if (t.message != null) ...[
            const SizedBox(height: 12),
            Notice(tone: NoticeTone.warning, message: t.message!),
          ],
          _StatusCard(state: t),
          _FixCard(state: t),
          const SizedBox(height: 12),
          _SyncCard(state: t, onUpload: ctrl.uploadNow),
          const SizedBox(height: 12),
          _IntervalCard(seconds: t.intervalSeconds, onChanged: ctrl.setInterval),
          const SizedBox(height: 12),
          const _LocalRouteCard(),
          const SizedBox(height: 16),
          Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            const Padding(
              padding: EdgeInsets.only(top: 1),
              child: Icon(Icons.shield_outlined, size: 16, color: AppColors.fgSubtle),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: Text(
                'Tracking runs from ${t.schedule.startLabel} to ${t.schedule.endLabel}, except on your days off. '
                'A notification stays visible the whole time. '
                'Points are stored on this phone until the server confirms them.',
                style: const TextStyle(color: AppColors.fgSubtle, fontSize: 12.5, height: 1.45),
              ),
            ),
          ]),
        ]),
      ),
    );
  }
}

String _intervalLabel(int s) => s < 60 ? '${s}s' : '${s ~/ 60} min${s % 60 == 0 ? '' : ' ${s % 60}s'}';

class _ConnectionPill extends StatelessWidget {
  const _ConnectionPill({required this.state});

  final NetState state;

  @override
  Widget build(BuildContext context) {
    final (label, icon, color) = switch (state) {
      NetState.online => ('Online', Icons.wifi_rounded, AppColors.success),
      NetState.offline => ('Offline', Icons.wifi_off_rounded, AppColors.danger),
      NetState.unknown => ('Not checked', Icons.wifi_find_rounded, AppColors.fgMuted),
    };
    return Center(
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
        decoration: BoxDecoration(color: color.withValues(alpha: 0.1), borderRadius: BorderRadius.circular(999)),
        child: Row(mainAxisSize: MainAxisSize.min, children: [
          Icon(icon, size: 14, color: color),
          const SizedBox(width: 5),
          Text(label, style: TextStyle(color: color, fontSize: 12, fontWeight: FontWeight.w600)),
        ]),
      ),
    );
  }
}

/// Gradient status card with the start / stop action.
class _HeroCard extends StatelessWidget {
  const _HeroCard({required this.state});

  final TrackingState state;

  @override
  Widget build(BuildContext context) {
    final t = state;
    final now = DateTime.now().toUtc();
    final hours = '${t.schedule.startLabel} to ${t.schedule.endLabel}';
    final offText = t.schedule.isDayOff(now)
        ? 'Day off: location is not tracked today'
        : t.schedule.allows(now)
            ? 'Not recording yet: check the notices below'
            : 'Starts by itself, daily from $hours';
    final (title, subtitle, colors) = switch (t.status) {
      TrackingStatus.tracking => (
          'Tracking is on',
          'Recording your location every ${_intervalLabel(t.intervalSeconds)}',
          const [Color(0xFF15885A), Color(0xFF0E6B45)],
        ),
      TrackingStatus.starting => (
          'Starting…',
          'Waiting for the first GPS fix',
          const [Color(0xFFB7791F), Color(0xFF8C5A12)],
        ),
      TrackingStatus.stopped => (
          'Tracking is off',
          offText,
          const [AppColors.navy2, AppColors.navy],
        ),
    };

    return AnimatedContainer(
      duration: const Duration(milliseconds: 400),
      curve: Curves.easeOut,
      padding: const EdgeInsets.all(20),
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(20),
        gradient: LinearGradient(begin: Alignment.topLeft, end: Alignment.bottomRight, colors: colors),
        boxShadow: [BoxShadow(color: colors.last.withValues(alpha: 0.3), blurRadius: 20, offset: const Offset(0, 8))],
      ),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Row(children: [
          _Beacon(active: t.status != TrackingStatus.stopped),
          const SizedBox(width: 16),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(title,
                  style: const TextStyle(color: Colors.white, fontSize: 21, fontWeight: FontWeight.w700, letterSpacing: -0.3)),
              const SizedBox(height: 3),
              Text(subtitle, style: TextStyle(color: Colors.white.withValues(alpha: 0.72), fontSize: 13.5)),
            ]),
          ),
        ]),
        const SizedBox(height: 14),
        Text('Automatic, $hours. It cannot be switched off.',
            style: TextStyle(color: Colors.white.withValues(alpha: 0.72), fontSize: 12.5)),
      ]),
    );
  }
}

/// Location icon with a radiating ring while tracking.
class _Beacon extends StatefulWidget {
  const _Beacon({required this.active});

  final bool active;

  @override
  State<_Beacon> createState() => _BeaconState();
}

class _BeaconState extends State<_Beacon> with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(vsync: this, duration: const Duration(milliseconds: 1800));

  @override
  void initState() {
    super.initState();
    if (widget.active) _c.repeat();
  }

  @override
  void didUpdateWidget(covariant _Beacon old) {
    super.didUpdateWidget(old);
    if (widget.active && !_c.isAnimating) _c.repeat();
    if (!widget.active && _c.isAnimating) _c.reset();
  }

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => SizedBox(
        width: 56,
        height: 56,
        child: Stack(alignment: Alignment.center, children: [
          AnimatedBuilder(
            animation: _c,
            builder: (_, _) => widget.active
                ? Container(
                    width: 36 + 20 * _c.value,
                    height: 36 + 20 * _c.value,
                    decoration: BoxDecoration(
                      shape: BoxShape.circle,
                      color: Colors.white.withValues(alpha: 0.25 * (1 - _c.value)),
                    ),
                  )
                : const SizedBox.shrink(),
          ),
          Container(
            width: 44,
            height: 44,
            decoration: BoxDecoration(shape: BoxShape.circle, color: Colors.white.withValues(alpha: 0.16)),
            child: Icon(widget.active ? Icons.my_location_rounded : Icons.location_disabled_rounded, color: Colors.white, size: 22),
          ),
        ]),
      );
}

enum GpsSignal { none, good, fair, poor }

/// GPS signal quality from the latest fix: good <= 25 m, fair <= 50 m, poor above. No signal when
/// tracking is on but no fix has arrived for three sampling intervals (at least 3 minutes).
GpsSignal gpsSignal(TrackingState t, {DateTime? now}) {
  final f = t.lastFix;
  if (f == null) return GpsSignal.none;
  final age = (now ?? DateTime.now().toUtc()).difference(f.timestamp);
  final limit = Duration(seconds: t.intervalSeconds * 3 < 180 ? 180 : t.intervalSeconds * 3);
  if (t.isTracking && age > limit) return GpsSignal.none;
  final a = f.accuracy;
  if (a == null) return GpsSignal.fair;
  return a <= 25 ? GpsSignal.good : (a <= 50 ? GpsSignal.fair : GpsSignal.poor);
}

/// Tracking status: on/off, GPS signal, moving or stationary, fixes that were not saved.
class _StatusCard extends StatelessWidget {
  const _StatusCard({required this.state});

  final TrackingState state;

  @override
  Widget build(BuildContext context) {
    final signal = gpsSignal(state);
    final (signalLabel, signalColor) = switch (signal) {
      GpsSignal.good => ('GPS signal good', AppColors.success),
      GpsSignal.fair => ('GPS signal fair', AppColors.warning),
      GpsSignal.poor => ('GPS signal poor', AppColors.danger),
      GpsSignal.none => ('No GPS signal yet', AppColors.fgMuted),
    };
    Widget chip(String text, Color c, IconData icon) => Container(
          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
          decoration: BoxDecoration(color: c.withValues(alpha: 0.1), borderRadius: BorderRadius.circular(999)),
          child: Row(mainAxisSize: MainAxisSize.min, children: [
            Icon(icon, size: 14, color: c),
            const SizedBox(width: 5),
            Text(text, style: TextStyle(color: c, fontSize: 12.5, fontWeight: FontWeight.w600)),
          ]),
        );
    return Padding(
      padding: const EdgeInsets.only(top: 12),
      child: SectionCard(
        title: 'Tracking status',
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Wrap(spacing: 8, runSpacing: 8, children: [
            chip(state.isTracking ? 'Tracking active' : 'Tracking inactive', state.isTracking ? AppColors.success : AppColors.fgMuted,
                state.isTracking ? Icons.radio_button_checked : Icons.radio_button_unchecked),
            chip(signalLabel, signalColor, Icons.gps_fixed_rounded),
            if (state.isTracking)
              chip(state.stationary ? 'Stationary: not saving repeats' : 'Moving', state.stationary ? AppColors.fgMuted : AppColors.accent,
                  state.stationary ? Icons.pause_circle_outline : Icons.directions_car_outlined),
          ]),
          const SizedBox(height: 10),
          Text(
            'Last update: ${state.lastFix == null ? 'none yet' : timeOfDay(state.lastFix!.timestamp)} · '
            'Last successful upload: ${state.lastUploadAt == null ? 'not yet' : timeOfDay(state.lastUploadAt)} · '
            '${state.pendingCount} pending',
            style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5, height: 1.4),
          ),
          if (state.rejectedFixes > 0 || state.stationaryFixes > 0) ...[
            const SizedBox(height: 4),
            Text('Today: ${state.stationaryFixes} stationary and ${state.rejectedFixes} unreliable readings were not saved as route points.',
                style: const TextStyle(color: AppColors.fgSubtle, fontSize: 12)),
          ],
        ]),
      ),
    );
  }
}

/// Latest GPS fix: coordinates plus accuracy and time tiles.
class _FixCard extends StatelessWidget {
  const _FixCard({required this.state});

  final TrackingState state;

  @override
  Widget build(BuildContext context) {
    final f = state.lastFix;
    final coords = f == null ? null : '${f.latitude.toStringAsFixed(6)}, ${f.longitude.toStringAsFixed(6)}';
    return Padding(
      padding: const EdgeInsets.only(top: 12),
      child: SectionCard(
        title: 'Last position',
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Container(
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(color: AppColors.surface2, borderRadius: BorderRadius.circular(12)),
            child: Row(children: [
              Container(
                padding: const EdgeInsets.all(8),
                decoration: BoxDecoration(color: AppColors.accentSoft, borderRadius: BorderRadius.circular(10)),
                child: const Icon(Icons.place_rounded, color: AppColors.accent, size: 20),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  const Text('Latitude, longitude', style: TextStyle(color: AppColors.fgMuted, fontSize: 12)),
                  const SizedBox(height: 2),
                  Text(
                    coords ?? 'No fix yet',
                    style: TextStyle(
                      fontWeight: FontWeight.w600,
                      fontSize: 15,
                      color: coords == null ? AppColors.fgSubtle : AppColors.fg,
                      fontFeatures: const [FontFeature.tabularFigures()],
                    ),
                  ),
                ]),
              ),
            ]),
          ),
          const SizedBox(height: 10),
          Row(children: [
            Expanded(
              child: _StatTile(
                icon: Icons.gps_fixed_rounded,
                label: 'Accuracy',
                value: f?.accuracy == null ? '—' : '± ${f!.accuracy!.toStringAsFixed(0)} m',
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: _StatTile(icon: Icons.schedule_rounded, label: 'Last fix', value: f == null ? '—' : timeOfDay(f.timestamp)),
            ),
          ]),
        ]),
      ),
    );
  }
}

class _StatTile extends StatelessWidget {
  const _StatTile({required this.icon, required this.label, required this.value});

  final IconData icon;
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(border: Border.all(color: AppColors.border), borderRadius: BorderRadius.circular(12)),
        child: Row(children: [
          Icon(icon, size: 18, color: AppColors.fgSubtle),
          const SizedBox(width: 10),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(label, style: const TextStyle(color: AppColors.fgMuted, fontSize: 12)),
              const SizedBox(height: 2),
              Text(value,
                  style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 14.5, fontFeatures: [FontFeature.tabularFigures()])),
            ]),
          ),
        ]),
      );
}

/// Upload queue. "All points uploaded" appears only when nothing is waiting or rejected.
class _SyncCard extends StatelessWidget {
  const _SyncCard({required this.state, required this.onUpload});

  final TrackingState state;
  final Future<void> Function() onUpload;

  @override
  Widget build(BuildContext context) {
    final t = state;
    final waiting = t.pendingCount;
    final rejected = t.rejectedCount;
    final failed = waiting > 0 && t.uploadFailed;
    final (title, icon, color) = switch ((rejected, failed, waiting)) {
      (> 0, _, _) => ('$rejected point${rejected == 1 ? '' : 's'} rejected by the server', Icons.error_outline_rounded, AppColors.danger),
      (_, true, _) => ('Upload failed · $waiting waiting', Icons.cloud_off_outlined, AppColors.danger),
      (_, _, > 0) => ('$waiting point${waiting == 1 ? '' : 's'} waiting to upload', Icons.cloud_upload_outlined, AppColors.warning),
      _ => ('All points uploaded', Icons.cloud_done_outlined, AppColors.success),
    };
    return SectionCard(
      child: Row(children: [
        Container(
          width: 44,
          height: 44,
          decoration: BoxDecoration(color: color.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(12)),
          child: Icon(icon, color: color),
        ),
        const SizedBox(width: 12),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(title, style: Theme.of(context).textTheme.titleSmall),
            const SizedBox(height: 2),
            Text('Last successful upload: ${t.lastUploadAt == null ? 'not yet' : timeOfDay(t.lastUploadAt)}',
                style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5)),
          ]),
        ),
        if (waiting > 0 || t.uploading)
          FilledButton.tonal(
            style: FilledButton.styleFrom(minimumSize: const Size(0, 40), padding: const EdgeInsets.symmetric(horizontal: 14)),
            onPressed: t.uploading ? null : onUpload,
            child: t.uploading
                ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
                : const Text('Upload'),
          ),
      ]),
    );
  }
}

class _AccessNotice extends StatelessWidget {
  const _AccessNotice({required this.access, required this.onOpenSettings});

  final LocationAccess access;
  final Future<void> Function() onOpenSettings;

  @override
  Widget build(BuildContext context) => switch (access) {
        LocationAccess.servicesDisabled => Notice(
            tone: NoticeTone.danger,
            title: 'Location services off',
            message: 'Turn on location (GPS) on this phone to use tracking.',
            action: TextButton(onPressed: onOpenSettings, child: const Text('Open location settings')),
          ),
        LocationAccess.deniedForever => Notice(
            tone: NoticeTone.danger,
            title: 'Permission permanently denied',
            message: 'Location was denied with "Don\'t ask again". Allow "While using the app" in the app settings.',
            action: TextButton(onPressed: onOpenSettings, child: const Text('Open app settings')),
          ),
        LocationAccess.denied => const Notice(
            tone: NoticeTone.info,
            title: 'Permission needed',
            message: 'You will be asked for location permission when you start tracking.',
          ),
        // Granted: a compact confirmation instead of a full notice.
        LocationAccess.whileInUse || LocationAccess.always => const Row(children: [
            Icon(Icons.check_circle_rounded, size: 16, color: AppColors.success),
            SizedBox(width: 6),
            Text('Location permission granted', style: TextStyle(color: AppColors.success, fontSize: 13, fontWeight: FontWeight.w500)),
          ]),
        LocationAccess.unknown => const SizedBox.shrink(),
      };
}

class _IntervalCard extends StatelessWidget {
  const _IntervalCard({required this.seconds, required this.onChanged});

  final int seconds;
  final ValueChanged<int> onChanged;

  static const _options = [30, 60, 120, 300];

  @override
  Widget build(BuildContext context) {
    final options = {..._options, seconds}.toList()..sort();
    return SectionCard(
      title: 'Sampling interval',
      trailing: const Text('How often a point is saved', style: TextStyle(color: AppColors.fgSubtle, fontSize: 12)),
      child: Container(
        padding: const EdgeInsets.all(4),
        decoration: BoxDecoration(color: AppColors.surface2, borderRadius: BorderRadius.circular(12)),
        child: Row(children: [
          for (final s in options)
            Expanded(
              child: GestureDetector(
                behavior: HitTestBehavior.opaque,
                onTap: () => onChanged(s),
                child: AnimatedContainer(
                  duration: const Duration(milliseconds: 200),
                  padding: const EdgeInsets.symmetric(vertical: 10),
                  decoration: BoxDecoration(
                    color: seconds == s ? AppColors.surface : Colors.transparent,
                    borderRadius: BorderRadius.circular(9),
                    boxShadow: seconds == s ? const [BoxShadow(color: Color(0x14000000), blurRadius: 6, offset: Offset(0, 2))] : null,
                  ),
                  child: Text(
                    _intervalLabel(s),
                    textAlign: TextAlign.center,
                    style: TextStyle(
                      fontWeight: seconds == s ? FontWeight.w700 : FontWeight.w500,
                      color: seconds == s ? AppColors.accent : AppColors.fgMuted,
                    ),
                  ),
                ),
              ),
            ),
        ]),
      ),
    );
  }
}

String _colomboToday() {
  final d = DateTime.now().toUtc().add(const Duration(hours: 5, minutes: 30));
  return '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';
}

String _distanceLabel(double? meters) {
  if (meters == null) return '—';
  return meters < 1000 ? '${meters.round()} m' : '${(meters / 1000).toStringAsFixed(1)} km';
}

class _LocalRouteCard extends ConsumerWidget {
  const _LocalRouteCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final points = ref.watch(todayLocalPointsProvider);
    final t = ref.watch(trackingProvider);
    // Road-matched geometry comes from the server when available; the raw route always works offline.
    final matched = ref.watch(matchedRouteProvider(_colomboToday())).valueOrNull;
    return SectionCard(
      title: "Today's route on this phone",
      child: points.when(
        loading: () => const LinearProgressIndicator(),
        error: (e, _) => ErrorView(error: e, compact: true),
        data: (list) {
          if (list.isEmpty) {
            return Container(
              padding: const EdgeInsets.symmetric(vertical: 24, horizontal: 16),
              decoration: BoxDecoration(color: AppColors.surface2, borderRadius: BorderRadius.circular(12)),
              child: const Column(children: [
                Icon(Icons.map_outlined, size: 36, color: AppColors.fgSubtle),
                SizedBox(height: 10),
                Text('No points recorded today', style: TextStyle(fontWeight: FontWeight.w600)),
                SizedBox(height: 4),
                Text('The map appears once tracking has recorded a location.',
                    textAlign: TextAlign.center, style: TextStyle(color: AppColors.fgMuted, fontSize: 13)),
              ]),
            );
          }
          final route = [for (final p in list) RoutePoint(p.latitude, p.longitude, p.recordedAt)];
          final confirmed = list.where((p) => p.uploaded == 1).length;
          final waiting = list.where((p) => p.uploaded == 0).length;
          final hasMatch = matched != null && matched.matchedSegments.isNotEmpty;
          return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            RouteMap(points: route, headingDegrees: t.headingDegrees, stationary: t.stationary, matched: matched),
            const SizedBox(height: 8),
            _Legend(roadMatched: hasMatch),
            const SizedBox(height: 10),
            Row(children: [
              Expanded(child: _StatTile(icon: Icons.pin_drop_outlined, label: 'Route points', value: '${list.length}')),
              const SizedBox(width: 10),
              Expanded(child: _StatTile(icon: Icons.route_outlined, label: 'Distance', value: _distanceLabel(travelledMeters(route)))),
            ]),
            const SizedBox(height: 10),
            Row(children: [
              Expanded(child: _StatTile(icon: Icons.cloud_done_outlined, label: 'Server confirmed', value: '$confirmed')),
              const SizedBox(width: 10),
              Expanded(child: _StatTile(icon: Icons.cloud_upload_outlined, label: 'Pending upload', value: '$waiting')),
            ]),
            const SizedBox(height: 10),
            Row(children: [
              Expanded(child: _StatTile(icon: Icons.flag_outlined, label: 'First recorded', value: timeOfDay(list.first.recordedAt))),
              const SizedBox(width: 10),
              Expanded(child: _StatTile(icon: Icons.schedule_rounded, label: 'Last recorded', value: timeOfDay(list.last.recordedAt))),
            ]),
          ]);
        },
      ),
    );
  }
}

class _Legend extends StatelessWidget {
  const _Legend({required this.roadMatched});

  final bool roadMatched;

  @override
  Widget build(BuildContext context) {
    Widget item(Color c, String text, {bool dashed = false}) => Row(mainAxisSize: MainAxisSize.min, children: [
          Container(width: 18, height: dashed ? 2 : 4, color: c),
          const SizedBox(width: 6),
          Text(text, style: const TextStyle(color: AppColors.fgMuted, fontSize: 12)),
        ]);
    return Wrap(spacing: 14, runSpacing: 4, children: [
      if (roadMatched) item(AppColors.accent, 'Road-matched'),
      item(roadMatched ? AppColors.fgSubtle : AppColors.accent, roadMatched ? 'Recorded points' : 'Recorded points (straight lines)', dashed: roadMatched),
    ]);
  }
}

class _PermissionExplainer extends StatelessWidget {
  const _PermissionExplainer();

  @override
  Widget build(BuildContext context) => SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            const Icon(Icons.location_on_outlined, size: 40, color: AppColors.accent),
            const SizedBox(height: 10),
            Text('Location collected in the background', style: Theme.of(context).textTheme.titleLarge, textAlign: TextAlign.center),
            const SizedBox(height: 12),
            // Google Play requires this statement before the permission is asked.
            const Text(
              'Rasamuthu ERP collects location data to record your delivery route, customer visits and '
              'where invoices are made, even when the app is closed or not in use.',
              style: TextStyle(fontWeight: FontWeight.w600, height: 1.4),
            ),
            const SizedBox(height: 10),
            const Text(
              '• While tracking is on, your location is recorded at the interval you choose and sent to the Rasamuthu ERP.\n'
              '• It is sent to your company only. It is not used for advertising or sold.\n'
              '• Tracking starts and stops by itself with working hours.\n'
              '• Nothing is recorded outside working hours or on your days off.\n'
              '• A notification is shown the whole time tracking is on.\n'
              '• Android will ask for location: choose "While using the app", then "Allow all the time". '
              'Next, allow "Alarms & reminders", and set this app\'s battery use to unrestricted.',
              style: TextStyle(height: 1.5),
            ),
            const SizedBox(height: 16),
            FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Continue')),
            TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Not now')),
          ]),
        ),
      );
}
