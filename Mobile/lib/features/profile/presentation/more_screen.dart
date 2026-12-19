import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/config/app_config.dart';
import '../../../core/offline/invoice_numbers.dart';
import '../../../core/offline/snapshot_controller.dart';
import '../../../core/providers.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../location/application/tracking_controller.dart';
import '../../location/data/location_platform.dart';

final _deviceFactsProvider = FutureProvider.autoDispose((ref) => ref.watch(deviceIdentityProvider).facts());

/// `GET auth/me` round trip, used as the server connection check.
final _serverCheckProvider = FutureProvider.autoDispose<Duration>((ref) async {
  final sw = Stopwatch()..start();
  await ref.watch(authRepositoryProvider).me();
  return sw.elapsed;
});

class MoreScreen extends ConsumerWidget {
  const MoreScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final session = ref.watch(sessionProvider);
    final user = session.user;
    final facts = ref.watch(_deviceFactsProvider);
    final server = ref.watch(_serverCheckProvider);
    final tracking = ref.watch(trackingProvider);
    final offlineData = ref.watch(snapshotControllerProvider);
    final numbersLeft = ref.watch(invoiceNumbersLeftProvider);

    return Scaffold(
      appBar: AppBar(title: const Text('More')),
      body: ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 32), children: [
        SectionCard(
          child: Row(children: [
            InitialsAvatar(user?.initials ?? '?', size: 54),
            const SizedBox(width: 14),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(user?.name ?? '', style: Theme.of(context).textTheme.titleMedium),
                Text('@${user?.username ?? ''}', style: const TextStyle(color: AppColors.fgMuted)),
                const SizedBox(height: 6),
                Wrap(spacing: 6, children: [for (final r in user?.roles ?? const <String>[]) StatusChip(r, tone: AppColors.info)]),
              ]),
            ),
          ]),
        ),
        const SizedBox(height: 12),
        SectionCard(
          title: 'Representative',
          child: Column(children: [
            InfoRow('Email', user?.email),
            InfoRow('Phone', user?.phone),
            InfoRow('Last sign-in', timestamp(user?.lastLoginAt)),
            const SizedBox(height: 6),
            const Notice(
              message: 'Representative code, route and stock account are not provided by the ERP API to the mobile app yet.',
            ),
          ]),
        ),
        const SizedBox(height: 12),
        SectionCard(
          title: 'Device',
          trailing: StatusChip(session.device.name),
          child: Column(children: [
            ...facts.when(
              loading: () => [const LinearProgressIndicator()],
              error: (e, _) => [Text('$e')],
              data: (f) => [
                InfoRow('Model', f.model),
                InfoRow('Android', f.osVersion),
                InfoRow('Device identifier', f.identifier),
              ],
            ),
            InfoRow('Server device id', session.deviceId),
            if (session.deviceError != null) Notice(tone: NoticeTone.danger, message: session.deviceError!),
            Align(
              alignment: Alignment.centerRight,
              child: TextButton.icon(
                onPressed: () => ref.read(sessionProvider.notifier).refreshDevice(),
                icon: const Icon(Icons.refresh_rounded),
                label: const Text('Check approval'),
              ),
            ),
          ]),
        ),
        const SizedBox(height: 12),
        SectionCard(
          title: 'Server connection',
          trailing: server.isLoading
              ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2))
              : StatusChip(server.hasError ? 'offline' : 'online',
                  tone: server.hasError ? AppColors.danger : AppColors.success),
          child: Column(children: [
            InfoRow('API', AppConfig.apiBaseUrl.isEmpty ? 'Not configured' : AppConfig.apiBaseUrl),
            if (server.valueOrNull != null) InfoRow('Response time', '${server.value!.inMilliseconds} ms'),
            if (server.hasError) ErrorView(error: server.error!, compact: true),
            if (!AppConfig.usesHttps && AppConfig.isConfigured)
              const Notice(tone: NoticeTone.warning, message: 'This build uses plain HTTP. Use HTTPS for staging and production.'),
            Align(
              alignment: Alignment.centerRight,
              child: TextButton.icon(
                onPressed: () => ref.invalidate(_serverCheckProvider),
                icon: const Icon(Icons.network_check_rounded),
                label: const Text('Test connection'),
              ),
            ),
          ]),
        ),
        const SizedBox(height: 12),
        SectionCard(
          title: 'Offline data',
          trailing: offlineData.downloading
              ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2))
              : StatusChip(!offlineData.hasCopy ? 'none' : (offlineData.isStale ? 'old' : 'today'),
                  tone: !offlineData.hasCopy || offlineData.isStale ? AppColors.warning : AppColors.success),
          child: Column(children: [
            InfoRow('Saved on this phone', offlineData.downloadedAt == null ? 'Nothing yet' : timestamp(offlineData.downloadedAt!.toIso8601String())),
            InfoRow('Invoice numbers left', numbersLeft.valueOrNull?.toString() ?? '—'),
            const Text(
              'Customers, products, prices and stock are saved every morning so you can bill with no connection. '
              'Refresh after stock is loaded or prices change.',
              style: TextStyle(color: AppColors.fgMuted, fontSize: 12.5),
            ),
            if (offlineData.error != null) Notice(tone: NoticeTone.danger, message: offlineData.error!),
            Align(
              alignment: Alignment.centerRight,
              child: TextButton.icon(
                onPressed: offlineData.downloading ? null : () => ref.read(snapshotControllerProvider.notifier).refresh(force: true),
                icon: const Icon(Icons.download_rounded),
                label: const Text('Refresh now'),
              ),
            ),
          ]),
        ),
        const SizedBox(height: 12),
        SectionCard(
          title: 'Permissions',
          child: Column(children: [
            InfoRow('Location', switch (tracking.access) {
              LocationAccess.whileInUse => 'While using the app',
              LocationAccess.always => 'Always',
              LocationAccess.denied => 'Not granted',
              LocationAccess.deniedForever => 'Denied permanently',
              LocationAccess.servicesDisabled => 'Location services off',
              LocationAccess.unknown => 'Unknown',
            }),
            InfoRow('Tracking', tracking.isTracking ? 'On' : 'Off'),
            InfoRow('Send invoices / GPS', session.can(Perm.mobileSync) ? 'Allowed' : 'Not allowed'),
            InfoRow('Tax preview', session.can(Perm.taxView) ? 'Allowed' : 'Server calculates on posting'),
          ]),
        ),
        const SizedBox(height: 12),
        Card(
          child: Column(children: [
            ListTile(
              leading: const Icon(Icons.inventory_2_outlined),
              title: const Text('Product catalogue'),
              trailing: const Icon(Icons.chevron_right_rounded),
              onTap: () => context.push('/products'),
            ),
            const Divider(),
            ListTile(
              leading: const Icon(Icons.payments_outlined),
              title: const Text('Collections'),
              trailing: const Icon(Icons.chevron_right_rounded),
              onTap: () => context.push('/collections'),
            ),
            if (session.can(Perm.salesReportsView)) ...[
              const Divider(),
              ListTile(
                leading: const Icon(Icons.today_rounded),
                title: const Text('Daily summary'),
                trailing: const Icon(Icons.chevron_right_rounded),
                onTap: () => context.push('/reports/daily-summary'),
              ),
              const Divider(),
              ListTile(
                leading: const Icon(Icons.bar_chart_rounded),
                title: const Text('Sales summary'),
                trailing: const Icon(Icons.chevron_right_rounded),
                onTap: () => context.push('/reports/sales-summary'),
              ),
            ],
          ]),
        ),
        const SizedBox(height: 12),
        FutureBuilder(
          future: ref.read(deviceIdentityProvider).facts(),
          builder: (_, snap) => Center(
            child: Text('Rasamuthu ERP Mobile ${snap.data?.appVersion ?? ''}',
                style: const TextStyle(color: AppColors.fgSubtle, fontSize: 12)),
          ),
        ),
        const SizedBox(height: 12),
        OutlinedButton.icon(
          style: OutlinedButton.styleFrom(foregroundColor: AppColors.danger),
          onPressed: () async {
            final ok = await showDialog<bool>(
              context: context,
              builder: (c) => AlertDialog(
                title: const Text('Sign out?'),
                content: Text(tracking.isTracking
                    ? 'Location tracking will stop. Invoices not yet confirmed stay on this phone and are sent after you sign in again.'
                    : 'Invoices not yet confirmed stay on this phone and are sent after you sign in again.'),
                actions: [
                  TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Cancel')),
                  FilledButton(onPressed: () => Navigator.pop(c, true), child: const Text('Sign out')),
                ],
              ),
            );
            if (ok == true) {
              await ref.read(trackingProvider.notifier).stop();
              await ref.read(sessionProvider.notifier).logout();
            }
          },
          icon: const Icon(Icons.logout_rounded),
          label: const Text('Sign out'),
        ),
      ]),
    );
  }
}
