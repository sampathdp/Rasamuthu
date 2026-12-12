import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../invoices/data/invoice_outbox.dart';
import '../../invoices/presentation/invoice_list_screen.dart';
import '../../location/application/tracking_controller.dart';
import '../application/dashboard_providers.dart';

class DashboardScreen extends ConsumerWidget {
  const DashboardScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final session = ref.watch(sessionProvider);
    final user = session.user;
    return Scaffold(
      body: RefreshIndicator(
        onRefresh: () async {
          ref.invalidate(todaySalesProvider);
          ref.invalidate(assignedCustomerCountProvider);
          ref.invalidate(outstandingProvider);
          ref.invalidate(unconfirmedInvoicesProvider);
          await ref.read(sessionProvider.notifier).refreshDevice();
        },
        child: CustomScrollView(slivers: [
          SliverToBoxAdapter(child: _Header(name: user?.name ?? '', initials: user?.initials ?? '?')),
          SliverPadding(
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 32),
            sliver: SliverList.list(children: [
              if (!session.deviceActive) ...[
                Notice(
                  tone: NoticeTone.warning,
                  title: 'Device awaiting approval',
                  message: 'Invoices and location cannot be sent until an administrator approves this device. '
                      'Device id: ${session.deviceId ?? 'unknown'}',
                  action: TextButton(
                    onPressed: () => ref.read(sessionProvider.notifier).refreshDevice(),
                    child: const Text('Check again'),
                  ),
                ),
                const SizedBox(height: 12),
              ],
              const _UnconfirmedBanner(),
              const _KpiGrid(),
              const SizedBox(height: 16),
              Text('Quick actions', style: Theme.of(context).textTheme.titleSmall),
              const SizedBox(height: 10),
              _QuickActions(session: session),
              const SizedBox(height: 16),
              const _TrackingTile(),
              const SizedBox(height: 16),
              const _RecentInvoices(),
            ]),
          ),
        ]),
      ),
    );
  }
}

class _Header extends StatelessWidget {
  const _Header({required this.name, required this.initials});

  final String name;
  final String initials;

  @override
  Widget build(BuildContext context) {
    final hour = DateTime.now().hour;
    final greet = hour < 12 ? 'Good morning' : (hour < 17 ? 'Good afternoon' : 'Good evening');
    return Container(
      padding: EdgeInsets.fromLTRB(20, MediaQuery.paddingOf(context).top + 18, 20, 22),
      decoration: const BoxDecoration(
        color: AppColors.navy,
        borderRadius: BorderRadius.vertical(bottom: Radius.circular(22)),
      ),
      child: Row(children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(greet, style: const TextStyle(color: Color(0xFFAEB7CC), fontSize: 14)),
            const SizedBox(height: 4),
            Text(name, style: const TextStyle(color: Colors.white, fontSize: 22, fontWeight: FontWeight.w700, letterSpacing: -0.3)),
            const SizedBox(height: 4),
            Text(businessDate(todayColombo()), style: const TextStyle(color: Color(0xFFAEB7CC), fontSize: 13)),
          ]),
        ),
        InitialsAvatar(initials, size: 48, color: const Color(0xFF8FB0FF)),
      ]),
    );
  }
}

class _UnconfirmedBanner extends ConsumerWidget {
  const _UnconfirmedBanner();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final items = ref.watch(unconfirmedInvoicesProvider).valueOrNull ?? const [];
    if (items.isEmpty) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: Notice(
        tone: NoticeTone.warning,
        title: '${items.length} invoice${items.length == 1 ? '' : 's'} not confirmed',
        message: 'Saved on this phone but not confirmed by the server.',
        action: TextButton(onPressed: () => context.go('/invoices'), child: const Text('Review')),
      ),
    );
  }
}

class _KpiGrid extends ConsumerWidget {
  const _KpiGrid();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final sales = ref.watch(todaySalesProvider);
    final customers = ref.watch(assignedCustomerCountProvider);
    final outstanding = ref.watch(outstandingProvider);
    final width = MediaQuery.sizeOf(context).width;
    final columns = width > 600 ? 4 : 2;
    return GridView.count(
      crossAxisCount: columns,
      shrinkWrap: true,
      physics: const NeverScrollableScrollPhysics(),
      mainAxisSpacing: 10,
      crossAxisSpacing: 10,
      childAspectRatio: 1.45,
      children: [
        _Kpi(
          label: "Today's sales",
          icon: Icons.trending_up_rounded,
          value: sales.whenData((s) => moneyDec(s.postedTotal)),
          caption: 'Posted invoices',
        ),
        _Kpi(
          label: "Today's invoices",
          icon: Icons.receipt_long_outlined,
          value: sales.whenData((s) => '${s.invoiceCount}'),
        ),
        _Kpi(
          label: 'Customers',
          icon: Icons.storefront_outlined,
          value: customers.whenData((c) => '$c'),
          caption: 'Assigned to you',
        ),
        _Kpi(
          label: 'Outstanding',
          icon: Icons.account_balance_wallet_outlined,
          value: outstanding.whenData((o) => moneyDec(o.total)),
          caption: outstanding.valueOrNull == null ? 'Your invoices' : '${outstanding.value!.invoiceCount} open invoices',
        ),
        const _Kpi(
          label: "Today's collections",
          icon: Icons.payments_outlined,
          value: AsyncValue.data('—'),
          caption: 'Not available from the ERP yet',
          muted: true,
        ),
      ],
    );
  }
}

class _Kpi extends StatelessWidget {
  const _Kpi({required this.label, required this.icon, required this.value, this.caption, this.muted = false});

  final String label;
  final IconData icon;
  final AsyncValue<String> value;
  final String? caption;
  final bool muted;

  @override
  Widget build(BuildContext context) => Card(
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
            Row(children: [
              Icon(icon, size: 18, color: muted ? AppColors.fgSubtle : AppColors.accent),
              const SizedBox(width: 6),
              Expanded(child: Text(label, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5))),
            ]),
            value.when(
              loading: () => const SizedBox(height: 22, width: 22, child: CircularProgressIndicator(strokeWidth: 2)),
              error: (e, _) => const Text('Unavailable', style: TextStyle(color: AppColors.fgSubtle, fontWeight: FontWeight.w600)),
              data: (v) => FittedBox(
                fit: BoxFit.scaleDown,
                alignment: Alignment.centerLeft,
                child: Text(v,
                    style: TextStyle(
                        fontSize: 20,
                        fontWeight: FontWeight.w700,
                        color: muted ? AppColors.fgSubtle : AppColors.fg,
                        fontFeatures: const [FontFeature.tabularFigures()])),
              ),
            ),
            Text(caption ?? '', maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(color: AppColors.fgSubtle, fontSize: 11.5)),
          ]),
        ),
      );
}

class _QuickActions extends StatelessWidget {
  const _QuickActions({required this.session});

  final SessionState session;

  @override
  Widget build(BuildContext context) {
    final actions = <(IconData, String, VoidCallback?)>[
      (Icons.add_card_rounded, 'Create invoice', session.can(Perm.invoicesCreate) ? () => context.push('/invoices/new') : null),
      (Icons.storefront_outlined, 'Customers', () => context.go('/customers')),
      (Icons.inventory_2_outlined, 'Products', () => context.push('/products')),
      (Icons.my_location_rounded, 'Tracking', () => context.go('/location')),
      (Icons.payments_outlined, 'Collection', () => context.push('/collections')),
    ];
    return Wrap(spacing: 10, runSpacing: 10, children: [
      for (final (icon, label, onTap) in actions)
        SizedBox(
          width: (MediaQuery.sizeOf(context).width - 32 - 20) / 3,
          child: Card(
            child: InkWell(
              borderRadius: BorderRadius.circular(14),
              onTap: onTap,
              child: Padding(
                padding: const EdgeInsets.symmetric(vertical: 14, horizontal: 6),
                child: Column(children: [
                  Container(
                    padding: const EdgeInsets.all(10),
                    decoration: BoxDecoration(color: onTap == null ? AppColors.surface3 : AppColors.accentSoft, borderRadius: BorderRadius.circular(12)),
                    child: Icon(icon, color: onTap == null ? AppColors.fgSubtle : AppColors.accent),
                  ),
                  const SizedBox(height: 8),
                  Text(label, textAlign: TextAlign.center, style: const TextStyle(fontSize: 12.5, fontWeight: FontWeight.w600)),
                ]),
              ),
            ),
          ),
        ),
    ]);
  }
}

class _TrackingTile extends ConsumerWidget {
  const _TrackingTile();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final t = ref.watch(trackingProvider);
    return Card(
      child: ListTile(
        onTap: () => context.go('/location'),
        leading: Icon(t.isTracking ? Icons.gps_fixed_rounded : Icons.gps_off_rounded, color: t.isTracking ? AppColors.success : AppColors.fgMuted),
        title: Text(t.isTracking ? 'Location tracking on' : 'Location tracking off', style: const TextStyle(fontWeight: FontWeight.w600)),
        subtitle: Text(t.lastUploadAt == null
            ? '${t.pendingCount} point${t.pendingCount == 1 ? '' : 's'} waiting to upload'
            : 'Last upload ${timeOfDay(t.lastUploadAt)} · ${t.pendingCount} waiting'),
        trailing: const Icon(Icons.chevron_right_rounded),
      ),
    );
  }
}

class _RecentInvoices extends ConsumerWidget {
  const _RecentInvoices();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final sales = ref.watch(todaySalesProvider);
    return SectionCard(
      title: "Today's invoices",
      trailing: TextButton(onPressed: () => context.go('/invoices'), child: const Text('View all')),
      padding: const EdgeInsets.fromLTRB(16, 12, 16, 8),
      child: sales.when(
        loading: () => const Padding(padding: EdgeInsets.all(12), child: LinearProgressIndicator()),
        error: (e, _) => ErrorView(error: e, compact: true, onRetry: () => ref.invalidate(todaySalesProvider)),
        data: (s) => s.recent.isEmpty
            ? const Padding(
                padding: EdgeInsets.symmetric(vertical: 10),
                child: Text('No invoices today yet.', style: TextStyle(color: AppColors.fgMuted)),
              )
            : Column(children: [for (final inv in s.recent) InvoiceRow(invoice: inv, showCustomer: true)]),
      ),
    );
  }
}
