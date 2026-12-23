import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../collections/data/collection_repository.dart';
import '../../invoices/data/invoice_outbox.dart';
import '../../invoices/presentation/invoice_list_screen.dart';
import '../../location/application/tracking_controller.dart';
import '../../reports/data/daily_summary.dart';
import '../../reports/data/period_summary.dart';
import '../application/dashboard_providers.dart';

class DashboardScreen extends ConsumerWidget {
  const DashboardScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final session = ref.watch(sessionProvider);
    final user = session.user;
    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light.copyWith(statusBarColor: Colors.transparent),
      child: Scaffold(
        body: RefreshIndicator(
          onRefresh: () async {
            ref.invalidate(todaySalesProvider);
            ref.invalidate(assignedCustomerCountProvider);
            ref.invalidate(outstandingProvider);
            ref.invalidate(todayCollectionsProvider);
            ref.invalidate(periodSummaryProvider);
            ref.invalidate(dailySummaryProvider);
            ref.invalidate(unconfirmedReceiptsProvider);
            ref.invalidate(unconfirmedInvoicesProvider);
            await ref.read(sessionProvider.notifier).refreshDevice();
          },
          child: CustomScrollView(
            slivers: [
              SliverToBoxAdapter(
                child: _Header(name: user?.name ?? '', initials: user?.initials ?? '?'),
              ),
              SliverPadding(
                padding: const EdgeInsets.fromLTRB(16, 16, 16, 32),
                sliver: SliverList.list(
                  children: [
                    if (!session.deviceActive) ...[
                      Notice(
                        tone: NoticeTone.warning,
                        title: 'Device awaiting approval',
                        message:
                            'Invoices and location cannot be sent until an administrator approves this device. '
                            'Device id: ${session.deviceId ?? 'unknown'}',
                        action: TextButton(
                          onPressed: () => ref.read(sessionProvider.notifier).refreshDevice(),
                          child: const Text('Check again'),
                        ),
                      ),
                      const SizedBox(height: 12),
                    ],
                    const _UnconfirmedBanner(),
                    _QuickActions(session: session),
                    const SizedBox(height: 16),
                    const _TrackingTile(),
                    const SizedBox(height: 16),
                    if (session.can(Perm.salesReportsView)) ...[
                      const _SectionTitle('Sales & collections'),
                      const _PeriodCards(),
                      const SizedBox(height: 10),
                      const TodayCashCard(),
                      const SizedBox(height: 16),
                    ],
                    const _SectionTitle('Overview'),
                    const _StatsRow(),
                    const SizedBox(height: 16),
                    const _RecentInvoices(),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _SectionTitle extends StatelessWidget {
  const _SectionTitle(this.text);

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(left: 2, bottom: 10),
    child: Text(text, style: Theme.of(context).textTheme.titleMedium),
  );
}

/// Navy header: greeting, date and today's sales summary.
class _Header extends ConsumerWidget {
  const _Header({required this.name, required this.initials});

  final String name;
  final String initials;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final hour = DateTime.now().hour;
    final greet = hour < 12 ? 'Good morning' : (hour < 17 ? 'Good afternoon' : 'Good evening');
    final firstName = name.trim().split(RegExp(r'\s+')).first;
    final sales = ref.watch(todaySalesProvider);
    final outstanding = ref.watch(outstandingProvider);

    return Container(
      decoration: const BoxDecoration(
        borderRadius: BorderRadius.vertical(bottom: Radius.circular(28)),
        gradient: LinearGradient(
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
          colors: [Color(0xFF0E1426), AppColors.navy, Color(0xFF22306A)],
        ),
      ),
      child: ClipRRect(
        borderRadius: const BorderRadius.vertical(bottom: Radius.circular(28)),
        child: Stack(
          children: [
            Positioned(
              top: -80,
              right: -60,
              child: Container(
                width: 240,
                height: 240,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  gradient: RadialGradient(colors: [AppColors.accent.withValues(alpha: 0.4), AppColors.accent.withValues(alpha: 0)]),
                ),
              ),
            ),
            Padding(
              padding: EdgeInsets.fromLTRB(20, MediaQuery.paddingOf(context).top + 16, 20, 20),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              businessDate(todayColombo()).toUpperCase(),
                              style: TextStyle(
                                color: Colors.white.withValues(alpha: 0.55),
                                fontSize: 11.5,
                                fontWeight: FontWeight.w600,
                                letterSpacing: 1.2,
                              ),
                            ),
                            const SizedBox(height: 6),
                            Text('$greet,', style: TextStyle(color: Colors.white.withValues(alpha: 0.75), fontSize: 15)),
                            Text(
                              firstName.isEmpty ? 'Welcome' : firstName,
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: const TextStyle(color: Colors.white, fontSize: 26, fontWeight: FontWeight.w800, letterSpacing: -0.5),
                            ),
                          ],
                        ),
                      ),
                      GestureDetector(
                        onTap: () => context.go('/more'),
                        child: Container(
                          padding: const EdgeInsets.all(2.5),
                          decoration: BoxDecoration(
                            shape: BoxShape.circle,
                            border: Border.all(color: Colors.white.withValues(alpha: 0.25), width: 1.5),
                          ),
                          child: InitialsAvatar(initials, size: 46, color: const Color(0xFF8FB0FF)),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 20),
                  // Today's sales summary
                  Container(
                    padding: const EdgeInsets.all(18),
                    decoration: BoxDecoration(
                      color: Colors.white.withValues(alpha: 0.07),
                      borderRadius: BorderRadius.circular(20),
                      border: Border.all(color: Colors.white.withValues(alpha: 0.1)),
                    ),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          children: [
                            Icon(Icons.trending_up_rounded, size: 16, color: Colors.white.withValues(alpha: 0.65)),
                            const SizedBox(width: 6),
                            Text("Today's sales", style: TextStyle(color: Colors.white.withValues(alpha: 0.7), fontSize: 13)),
                            const Spacer(),
                            Text('Posted invoices', style: TextStyle(color: Colors.white.withValues(alpha: 0.45), fontSize: 11.5)),
                          ],
                        ),
                        const SizedBox(height: 8),
                        SizedBox(
                          height: 38,
                          child: sales.when(
                            loading: () => const Align(
                              alignment: Alignment.centerLeft,
                              child: SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white)),
                            ),
                            error: (_, _) => Align(
                              alignment: Alignment.centerLeft,
                              child: Text('Unavailable', style: TextStyle(color: Colors.white.withValues(alpha: 0.6), fontSize: 18)),
                            ),
                            data: (s) => FittedBox(
                              fit: BoxFit.scaleDown,
                              alignment: Alignment.centerLeft,
                              child: Text(
                                moneyDec(s.postedTotal),
                                style: const TextStyle(
                                  color: Colors.white,
                                  fontSize: 32,
                                  fontWeight: FontWeight.w800,
                                  letterSpacing: -0.6,
                                  fontFeatures: [FontFeature.tabularFigures()],
                                ),
                              ),
                            ),
                          ),
                        ),
                        const SizedBox(height: 14),
                        Container(height: 1, color: Colors.white.withValues(alpha: 0.1)),
                        const SizedBox(height: 14),
                        Row(
                          children: [
                            Expanded(
                              child: _HeaderStat(label: 'Invoices today', value: sales.whenData((s) => '${s.invoiceCount}')),
                            ),
                            Container(width: 1, height: 34, color: Colors.white.withValues(alpha: 0.1)),
                            const SizedBox(width: 16),
                            Expanded(
                              flex: 2,
                              child: _HeaderStat(
                                label: outstanding.valueOrNull == null
                                    ? 'Outstanding'
                                    : 'Outstanding · ${outstanding.value!.customerCount} customer${outstanding.value!.customerCount == 1 ? '' : 's'}',
                                value: outstanding.whenData((o) => moneyDec(o.total)),
                                highlight: true,
                              ),
                            ),
                          ],
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _HeaderStat extends StatelessWidget {
  const _HeaderStat({required this.label, required this.value, this.highlight = false});

  final String label;
  final AsyncValue<String> value;
  final bool highlight;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Text(
        label,
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
        style: TextStyle(color: Colors.white.withValues(alpha: 0.55), fontSize: 12),
      ),
      const SizedBox(height: 3),
      FittedBox(
        fit: BoxFit.scaleDown,
        alignment: Alignment.centerLeft,
        child: Text(
          value.when(data: (v) => v, loading: () => '…', error: (_, _) => '—'),
          style: TextStyle(
            color: highlight ? const Color(0xFFFFC978) : Colors.white,
            fontSize: 17,
            fontWeight: FontWeight.w700,
            fontFeatures: const [FontFeature.tabularFigures()],
          ),
        ),
      ),
    ],
  );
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

/// Primary "new invoice" action plus a row of shortcuts.
class _QuickActions extends StatelessWidget {
  const _QuickActions({required this.session});

  final SessionState session;

  @override
  Widget build(BuildContext context) {
    final canCreate = session.can(Perm.invoicesCreate);
    final shortcuts = <(IconData, String, Color, VoidCallback)>[
      (Icons.storefront_rounded, 'Customers', const Color(0xFF7C4DDB), () => context.go('/customers')),
      (Icons.inventory_2_rounded, 'Products', const Color(0xFFD9822B), () => context.push('/products')),
      if (session.can(Perm.inventoryView)) (Icons.local_shipping_rounded, 'My stock', AppColors.accent, () => context.push('/stock')),
      (Icons.payments_rounded, 'Collection', AppColors.success, () => context.push('/collections')),
      (Icons.my_location_rounded, 'Tracking', AppColors.info, () => context.go('/location')),
      if (session.can(Perm.salesReportsView)) (Icons.assessment_rounded, 'Reports', AppColors.danger, () => context.push('/reports')),
    ];
    // Six do not fit across a phone with readable labels, so they wrap into rows of three.
    final perRow = shortcuts.length > 5 ? 3 : shortcuts.length;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        // Shadow outside the Material so it is not clipped to a rectangle.
        DecoratedBox(
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(18),
            boxShadow: canCreate
                ? [BoxShadow(color: AppColors.accent.withValues(alpha: 0.3), blurRadius: 16, offset: const Offset(0, 6))]
                : null,
          ),
          child: Material(
            type: MaterialType.transparency,
            borderRadius: BorderRadius.circular(18),
            clipBehavior: Clip.antiAlias,
            child: Ink(
              decoration: BoxDecoration(
                gradient: canCreate ? const LinearGradient(colors: [Color(0xFF3D6CF0), AppColors.accent, AppColors.accentHover]) : null,
                color: canCreate ? null : AppColors.surface3,
              ),
              child: InkWell(
                borderRadius: BorderRadius.circular(18),
                onTap: canCreate ? () => context.push('/invoices/new') : null,
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Row(
                    children: [
                      Container(
                        width: 46,
                        height: 46,
                        decoration: BoxDecoration(
                          color: Colors.white.withValues(alpha: canCreate ? 0.18 : 0.6),
                          borderRadius: BorderRadius.circular(14),
                        ),
                        child: Icon(Icons.add_rounded, color: canCreate ? Colors.white : AppColors.fgSubtle, size: 28),
                      ),
                      const SizedBox(width: 14),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              'New invoice',
                              style: TextStyle(
                                color: canCreate ? Colors.white : AppColors.fgSubtle,
                                fontSize: 17,
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                            const SizedBox(height: 2),
                            Text(
                              canCreate ? 'Bill a customer on your route' : 'Your role cannot create invoices',
                              style: TextStyle(color: canCreate ? Colors.white.withValues(alpha: 0.75) : AppColors.fgSubtle, fontSize: 13),
                            ),
                          ],
                        ),
                      ),
                      Icon(Icons.arrow_forward_rounded, color: canCreate ? Colors.white : AppColors.fgSubtle),
                    ],
                  ),
                ),
              ),
            ),
          ),
        ),
        const SizedBox(height: 14),
        for (var start = 0; start < shortcuts.length; start += perRow)
          Row(
            children: [
              for (final (icon, label, color, onTap) in shortcuts.skip(start).take(perRow))
                Expanded(
                  child: InkWell(
                    borderRadius: BorderRadius.circular(14),
                    onTap: onTap,
                    child: Padding(
                      padding: const EdgeInsets.symmetric(vertical: 6),
                      child: Column(
                        children: [
                          Container(
                            width: 54,
                            height: 54,
                            decoration: BoxDecoration(
                              color: AppColors.surface,
                              borderRadius: BorderRadius.circular(16),
                              border: Border.all(color: AppColors.border),
                            ),
                            child: Center(
                              child: Container(
                                width: 36,
                                height: 36,
                                decoration: BoxDecoration(color: color.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(10)),
                                child: Icon(icon, color: color, size: 20),
                              ),
                            ),
                          ),
                          const SizedBox(height: 7),
                          Text(
                            label,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(fontSize: 12.5, fontWeight: FontWeight.w600),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),
            ],
          ),
      ],
    );
  }
}

class _TrackingTile extends ConsumerWidget {
  const _TrackingTile();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final t = ref.watch(trackingProvider);
    final color = t.isTracking ? AppColors.success : AppColors.fgMuted;
    return Card(
      child: InkWell(
        borderRadius: BorderRadius.circular(14),
        onTap: () => context.go('/location'),
        child: Padding(
          padding: const EdgeInsets.fromLTRB(14, 12, 10, 12),
          child: Row(
            children: [
              Container(
                width: 40,
                height: 40,
                decoration: BoxDecoration(color: color.withValues(alpha: 0.12), shape: BoxShape.circle),
                child: Icon(t.isTracking ? Icons.gps_fixed_rounded : Icons.gps_off_rounded, color: color, size: 20),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      t.isTracking ? 'Location tracking on' : 'Location tracking off',
                      style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 14.5),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      t.lastUploadAt == null
                          ? '${t.pendingCount} point${t.pendingCount == 1 ? '' : 's'} waiting to upload'
                          : 'Last upload ${timeOfDay(t.lastUploadAt)} · ${t.pendingCount} waiting',
                      style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5),
                    ),
                  ],
                ),
              ),
              StatusChip(t.isTracking ? 'Live' : 'Off', tone: color),
              const Icon(Icons.chevron_right_rounded, color: AppColors.fgSubtle),
            ],
          ),
        ),
      ),
    );
  }
}

/// Daily sale (today) and monthly sale (month to date), each with its collections and returns.
class _PeriodCards extends ConsumerWidget {
  const _PeriodCards();

  @override
  Widget build(BuildContext context, WidgetRef ref) => Row(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Expanded(
        child: _PeriodCard(
          title: 'Daily sale',
          caption: businessDate(todayColombo()),
          line: ref.watch(todayPeriodProvider),
          onTap: () => context.push('/reports/daily'),
        ),
      ),
      const SizedBox(width: 10),
      Expanded(
        child: _PeriodCard(
          title: 'Monthly sale',
          caption: DateFormat('MMMM yyyy').format(DateTime.parse(todayColombo())),
          line: ref.watch(monthPeriodProvider),
          onTap: () => context.push('/reports/monthly'),
        ),
      ),
    ],
  );
}

class _PeriodCard extends ConsumerWidget {
  const _PeriodCard({required this.title, required this.caption, required this.line, required this.onTap});

  final String title;
  final String caption;
  final AsyncValue<PeriodLine> line;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Card(
    child: InkWell(
      borderRadius: BorderRadius.circular(14),
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: line.when(
          loading: () => const SizedBox(height: 96, child: Center(child: CircularProgressIndicator(strokeWidth: 2))),
          error: (e, _) => SizedBox(
            height: 96,
            child: Center(child: Text('Unavailable', style: TextStyle(color: AppColors.fgSubtle.withValues(alpha: 0.9), fontWeight: FontWeight.w600))),
          ),
          data: (l) => Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Expanded(child: Text(title, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13.5))),
                  const Icon(Icons.chevron_right_rounded, size: 18, color: AppColors.fgSubtle),
                ],
              ),
              Text(caption, style: const TextStyle(color: AppColors.fgSubtle, fontSize: 11.5)),
              const SizedBox(height: 10),
              FittedBox(
                fit: BoxFit.scaleDown,
                alignment: Alignment.centerLeft,
                child: Text(
                  moneyDec(l.sales),
                  style: const TextStyle(fontSize: 21, fontWeight: FontWeight.w800, fontFeatures: [FontFeature.tabularFigures()]),
                ),
              ),
              Text('${l.invoices} invoice${l.invoices == 1 ? '' : 's'}', style: const TextStyle(color: AppColors.fgMuted, fontSize: 12)),
              const SizedBox(height: 8),
              _MiniFigure(label: 'Collected', value: moneyDec(l.collections), color: AppColors.success),
              const SizedBox(height: 3),
              _MiniFigure(label: 'Returns', value: moneyDec(l.returnsTotal), color: AppColors.danger),
            ],
          ),
        ),
      ),
    ),
  );
}

/// Cash collected today: from today's sales and from old bills. Opens the daily summary.
class TodayCashCard extends ConsumerWidget {
  const TodayCashCard({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final summary = ref.watch(dailySummaryProvider(todayColombo()));
    return Card(
      child: InkWell(
        borderRadius: BorderRadius.circular(14),
        onTap: () => context.push('/reports/daily-summary'),
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Row(
                children: [
                  Icon(Icons.payments_rounded, size: 18, color: AppColors.success),
                  SizedBox(width: 8),
                  Expanded(child: Text('Cash collected today', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 13.5))),
                  Icon(Icons.chevron_right_rounded, size: 18, color: AppColors.fgSubtle),
                ],
              ),
              const SizedBox(height: 8),
              ...summary.when(
                loading: () => const [LinearProgressIndicator()],
                error: (_, _) => const [_CashUnavailable()],
                data: (s) => switch (s.cash) {
                  null => const [_CashUnavailable()],
                  final cash => [
                    FittedBox(
                      fit: BoxFit.scaleDown,
                      alignment: Alignment.centerLeft,
                      child: Text(
                        moneyDec(cash.total),
                        style: const TextStyle(fontSize: 21, fontWeight: FontWeight.w800, fontFeatures: [FontFeature.tabularFigures()]),
                      ),
                    ),
                    const SizedBox(height: 8),
                    _MiniFigure(label: "From today's sales", value: moneyDec(cash.todaySales), color: AppColors.success),
                    const SizedBox(height: 3),
                    _MiniFigure(label: 'From old bills', value: moneyDec(cash.oldBills), color: AppColors.info),
                    if (!cash.advance.isZero) ...[
                      const SizedBox(height: 3),
                      _MiniFigure(label: 'Advance (no bill)', value: moneyDec(cash.advance), color: AppColors.fgMuted),
                    ],
                  ],
                },
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _CashUnavailable extends StatelessWidget {
  const _CashUnavailable();

  @override
  Widget build(BuildContext context) => const Text(
    'Unavailable',
    style: TextStyle(color: AppColors.fgSubtle, fontWeight: FontWeight.w600),
  );
}

class _MiniFigure extends StatelessWidget {
  const _MiniFigure({required this.label, required this.value, required this.color});

  final String label;
  final String value;
  final Color color;

  @override
  Widget build(BuildContext context) => Row(
    children: [
      Container(width: 6, height: 6, decoration: BoxDecoration(color: color, shape: BoxShape.circle)),
      const SizedBox(width: 6),
      Text(label, style: const TextStyle(color: AppColors.fgMuted, fontSize: 12)),
      const SizedBox(width: 6),
      Expanded(
        child: FittedBox(
          fit: BoxFit.scaleDown,
          alignment: Alignment.centerRight,
          child: Text(value, style: const TextStyle(fontSize: 12.5, fontWeight: FontWeight.w600, fontFeatures: [FontFeature.tabularFigures()])),
        ),
      ),
    ],
  );
}

/// Customers and collections tiles.
class _StatsRow extends ConsumerWidget {
  const _StatsRow();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final customers = ref.watch(assignedCustomerCountProvider);
    final collections = ref.watch(todayCollectionsProvider);
    return Row(
      children: [
        Expanded(
          child: _StatTile(
            icon: Icons.storefront_rounded,
            color: const Color(0xFF7C4DDB),
            label: 'Customers',
            value: customers.whenData((c) => '$c'),
            caption: 'Assigned to you',
            onTap: () => context.go('/customers'),
          ),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: _StatTile(
            icon: Icons.payments_rounded,
            color: AppColors.success,
            label: "Today's collections",
            value: collections.whenData((t) => moneyDec(t.total)),
            caption: collections.valueOrNull == null ? 'Posted receipts' : '${collections.value!.count} posted receipt${collections.value!.count == 1 ? '' : 's'}',
            onTap: () => context.push('/collections'),
          ),
        ),
      ],
    );
  }
}

class _StatTile extends StatelessWidget {
  const _StatTile({required this.icon, required this.color, required this.label, required this.value, this.caption, this.onTap});

  final IconData icon;
  final Color color;
  final String label;
  final AsyncValue<String> value;
  final String? caption;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) => Card(
    child: InkWell(
      borderRadius: BorderRadius.circular(14),
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Container(
              width: 34,
              height: 34,
              decoration: BoxDecoration(color: color.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(10)),
              child: Icon(icon, color: color, size: 18),
            ),
            const SizedBox(height: 12),
            SizedBox(
              height: 28,
              child: value.when(
                loading: () => const Align(
                  alignment: Alignment.centerLeft,
                  child: SizedBox(height: 18, width: 18, child: CircularProgressIndicator(strokeWidth: 2)),
                ),
                error: (_, _) => const Text(
                  'Unavailable',
                  style: TextStyle(color: AppColors.fgSubtle, fontWeight: FontWeight.w600),
                ),
                data: (v) => FittedBox(
                  fit: BoxFit.scaleDown,
                  alignment: Alignment.centerLeft,
                  child: Text(
                    v,
                    style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800, fontFeatures: [FontFeature.tabularFigures()]),
                  ),
                ),
              ),
            ),
            Text(
              label,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 13),
            ),
            const SizedBox(height: 2),
            Text(
              caption ?? '',
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(color: AppColors.fgSubtle, fontSize: 11.5),
            ),
          ],
        ),
      ),
    ),
  );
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
