import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:latlong2/latlong.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../application/tracking_controller.dart';
import '../data/gps_store.dart';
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

  Future<void> _start(BuildContext context, WidgetRef ref) async {
    final ctrl = ref.read(trackingProvider.notifier);
    await ctrl.refreshAccess();
    final access = ref.read(trackingProvider).access;
    if (access == LocationAccess.denied || access == LocationAccess.unknown) {
      if (!context.mounted) return;
      final agreed = await showModalBottomSheet<bool>(
        context: context,
        showDragHandle: true,
        isScrollControlled: true,
        builder: (_) => const _PermissionExplainer(),
      );
      if (agreed != true) return;
      await ctrl.requestPermission();
    }
    // start() re-checks permission and sets an explanatory message when it is missing.
    await ctrl.start();
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final t = ref.watch(trackingProvider);
    final session = ref.watch(sessionProvider);
    final ctrl = ref.read(trackingProvider.notifier);

    return Scaffold(
      appBar: AppBar(title: const Text('Location')),
      body: RefreshIndicator(
        onRefresh: () async {
          await ctrl.refreshAccess();
          ref.invalidate(todayLocalPointsProvider);
        },
        child: ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 32), children: [
          _StatusCard(state: t),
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
          if (t.message != null) ...[
            const SizedBox(height: 12),
            Notice(tone: NoticeTone.warning, message: t.message!),
          ],
          const SizedBox(height: 12),
          if (t.status == TrackingStatus.stopped)
            FilledButton.icon(
              onPressed: () => _start(context, ref),
              icon: const Icon(Icons.play_arrow_rounded),
              label: const Text('Start tracking'),
            )
          else
            FilledButton.icon(
              style: FilledButton.styleFrom(backgroundColor: AppColors.danger),
              onPressed: t.status == TrackingStatus.starting ? null : ctrl.stop,
              icon: const Icon(Icons.stop_rounded),
              label: Text(t.status == TrackingStatus.starting ? 'Starting…' : 'Stop tracking'),
            ),
          const SizedBox(height: 10),
          OutlinedButton.icon(
            onPressed: t.uploading || t.pendingCount == 0 ? null : ctrl.uploadNow,
            icon: const Icon(Icons.cloud_upload_outlined),
            label: Text(t.uploading ? 'Uploading…' : 'Upload ${t.pendingCount} waiting point${t.pendingCount == 1 ? '' : 's'}'),
          ),
          const SizedBox(height: 12),
          _IntervalCard(seconds: t.intervalSeconds, onChanged: ctrl.setInterval),
          const SizedBox(height: 12),
          const _LocalRouteCard(),
          const SizedBox(height: 12),
          const Notice(
            message: 'Tracking runs only while you have started it. A notification stays visible the whole time. '
                'Points are stored on this phone until the server confirms them.',
          ),
        ]),
      ),
    );
  }
}

class _StatusCard extends StatelessWidget {
  const _StatusCard({required this.state});

  final TrackingState state;

  @override
  Widget build(BuildContext context) {
    final t = state;
    final f = t.lastFix;
    final (label, color) = switch (t.status) {
      TrackingStatus.tracking => ('Tracking on', AppColors.success),
      TrackingStatus.starting => ('Starting', AppColors.warning),
      TrackingStatus.stopped => ('Tracking off', AppColors.fgMuted),
    };
    return SectionCard(
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Row(children: [
          Container(width: 12, height: 12, decoration: BoxDecoration(color: color, shape: BoxShape.circle)),
          const SizedBox(width: 10),
          Expanded(child: Text(label, style: Theme.of(context).textTheme.titleMedium)),
          StatusChip(switch (t.connection) {
            NetState.online => 'online',
            NetState.offline => 'offline',
            NetState.unknown => 'not checked',
          }, tone: t.connection == NetState.offline ? AppColors.danger : (t.connection == NetState.online ? AppColors.success : AppColors.fgMuted)),
        ]),
        const SizedBox(height: 12),
        InfoRow('Latitude', f?.latitude.toStringAsFixed(6)),
        InfoRow('Longitude', f?.longitude.toStringAsFixed(6)),
        InfoRow('Accuracy', f?.accuracy == null ? null : '± ${f!.accuracy!.toStringAsFixed(0)} m'),
        InfoRow('Last fix', f == null ? null : timeOfDay(f.timestamp)),
        InfoRow('Last upload', t.lastUploadAt == null ? 'Not yet' : timeOfDay(t.lastUploadAt)),
        InfoRow('Waiting to upload', '${t.pendingCount}'),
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
        LocationAccess.whileInUse || LocationAccess.always => const Notice(
            tone: NoticeTone.success,
            message: 'Location permission granted.',
          ),
        LocationAccess.unknown => const SizedBox.shrink(),
      };
}

class _IntervalCard extends StatelessWidget {
  const _IntervalCard({required this.seconds, required this.onChanged});

  final int seconds;
  final ValueChanged<int> onChanged;

  static const _options = [30, 60, 120, 300];

  @override
  Widget build(BuildContext context) => SectionCard(
        title: 'Sampling interval',
        child: Wrap(spacing: 8, runSpacing: 8, children: [
          for (final s in {..._options, seconds}.toList()..sort())
            ChoiceChip(
              label: Text(s < 60 ? '${s}s' : '${s ~/ 60} min${s % 60 == 0 ? '' : ' ${s % 60}s'}'),
              selected: seconds == s,
              onSelected: (_) => onChanged(s),
            ),
        ]),
      );
}

class _LocalRouteCard extends ConsumerWidget {
  const _LocalRouteCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final points = ref.watch(todayLocalPointsProvider);
    return SectionCard(
      title: "Today's points recorded on this phone",
      child: points.when(
        loading: () => const LinearProgressIndicator(),
        error: (e, _) => ErrorView(error: e, compact: true),
        data: (list) {
          if (list.isEmpty) {
            return const Text('No points recorded today. The map appears once tracking has recorded a location.',
                style: TextStyle(color: AppColors.fgMuted));
          }
          final latLngs = list.map((p) => LatLng(p.latitude, p.longitude)).toList();
          final uploaded = list.where((p) => p.uploaded == 1).length;
          return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            ClipRRect(
              borderRadius: BorderRadius.circular(12),
              child: SizedBox(
                height: 240,
                child: FlutterMap(
                  options: MapOptions(
                    initialCameraFit: latLngs.length > 1
                        ? CameraFit.coordinates(coordinates: latLngs, padding: const EdgeInsets.all(28), maxZoom: 17)
                        : null,
                    initialCenter: latLngs.last,
                    initialZoom: 15,
                  ),
                  children: [
                    TileLayer(
                      urlTemplate: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
                      userAgentPackageName: 'lk.codeplay.wellawaya_erp_mobile',
                    ),
                    if (latLngs.length > 1)
                      PolylineLayer(polylines: [Polyline(points: latLngs, strokeWidth: 4, color: AppColors.accent)]),
                    MarkerLayer(markers: [
                      Marker(
                        point: latLngs.last,
                        width: 22,
                        height: 22,
                        child: Container(
                          decoration: BoxDecoration(
                            color: AppColors.accent,
                            shape: BoxShape.circle,
                            border: Border.all(color: Colors.white, width: 3),
                          ),
                        ),
                      ),
                    ]),
                    SimpleAttributionLayer.singleLink(text: '© OpenStreetMap contributors'),
                  ],
                ),
              ),
            ),
            const SizedBox(height: 8),
            Text('${list.length} points · $uploaded confirmed by server · first ${timeOfDay(list.first.recordedAt)}, last ${timeOfDay(list.last.recordedAt)}',
                style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5)),
            const Text('Server route history is not available to representatives yet (see the API audit).',
                style: TextStyle(color: AppColors.fgSubtle, fontSize: 12)),
          ]);
        },
      ),
    );
  }
}

class _PermissionExplainer extends StatelessWidget {
  const _PermissionExplainer();

  @override
  Widget build(BuildContext context) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            const Icon(Icons.location_on_outlined, size: 40, color: AppColors.accent),
            const SizedBox(height: 10),
            Text('Why location is needed', style: Theme.of(context).textTheme.titleLarge, textAlign: TextAlign.center),
            const SizedBox(height: 12),
            const Text(
              '• While tracking is on, your location is recorded at the interval you choose and sent to the Wellawaya ERP.\n'
              '• It is used for route records and to stamp invoices with where they were made.\n'
              '• Tracking starts only when you press Start and stops when you press Stop.\n'
              '• A notification is shown the whole time tracking is on.\n'
              '• Android will ask for permission "While using the app". Background permission is not requested.',
              style: TextStyle(height: 1.5),
            ),
            const SizedBox(height: 16),
            FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Continue')),
            TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Not now')),
          ]),
        ),
      );
}
