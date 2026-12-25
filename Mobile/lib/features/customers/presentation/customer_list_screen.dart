import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/paged_list.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../invoices/data/invoice_outbox.dart';
import '../../routes/today_route.dart';
import '../data/customer_models.dart';
import '../data/customer_repository.dart';

class CustomerListScreen extends ConsumerStatefulWidget {
  const CustomerListScreen({super.key, this.pickMode = false, this.todayRouteOnly = false});

  /// When true, tapping a customer returns it (used by invoice creation).
  final bool pickMode;

  /// Lists only the customers of the route chosen for today (used while billing).
  final bool todayRouteOnly;

  @override
  ConsumerState<CustomerListScreen> createState() => _CustomerListScreenState();
}

class _CustomerListScreenState extends ConsumerState<CustomerListScreen> {
  String? _status = 'active';

  @override
  void initState() {
    super.initState();
    if (widget.todayRouteOnly) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) askTodayRoute(context, ref);
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final repo = ref.watch(customerRepositoryProvider);
    final revision = ref.watch(customerRevisionProvider);
    final canAdd = !widget.pickMode && ref.watch(sessionProvider).can(Perm.customersCreate);
    final saved = widget.todayRouteOnly ? ref.watch(todayRouteProvider) : null;
    final route = (saved?.valueOrNull?.isToday ?? false) ? saved!.valueOrNull : null;
    return Scaffold(
      appBar: AppBar(
        title: Text(widget.pickMode ? 'Select customer' : 'Customers'),
        actions: [
          if (!widget.pickMode)
            IconButton(
              tooltip: 'Customer map',
              icon: const Icon(Icons.map_outlined),
              onPressed: () => context.push('/customers/map'),
            ),
          if (widget.todayRouteOnly)
            TextButton.icon(
              onPressed: () => askTodayRoute(context, ref, change: true),
              icon: const Icon(Icons.alt_route_rounded),
              label: Text(route?.label ?? 'All routes'),
            ),
        ],
      ),
      floatingActionButton: canAdd
          ? FloatingActionButton.extended(
              onPressed: () => context.push('/customers/new'),
              icon: const Icon(Icons.add_business_rounded),
              label: const Text('Add customer'),
            )
          : null,
      // Wait for the saved choice, so the unfiltered list never shows first.
      body: (saved?.isLoading ?? false) && !saved!.hasValue
          ? const LoadingView()
          : PagedList<Customer>(
        reloadToken: (_status, revision, route?.id),
        searchHint: 'Search name, code or phone',
        emptyTitle: route?.id == null ? 'No customers assigned' : 'No customers on this route',
        emptyMessage: route?.id == null ? 'Customers assigned to you in the ERP appear here.' : 'Change the route at the top to see other customers.',
        emptyIcon: Icons.storefront_outlined,
        fetch: (page, search) => repo.list(page: page, search: search, status: _status, salesRouteId: route?.id),
        header: widget.pickMode
            ? null
            : Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              const _UnsentCustomers(),
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 0, 16, 4),
                child: Wrap(spacing: 8, children: [
                  for (final (value, label) in const [('active', 'Active'), (null, 'All'), ('inactive', 'Inactive')])
                    ChoiceChip(
                      label: Text(label),
                      selected: _status == value,
                      onSelected: (_) => setState(() => _status = value),
                    ),
                ]),
              ),
            ]),
        itemBuilder: (context, c) => CustomerTile(
          customer: c,
          onTap: () {
            if (widget.pickMode) {
              context.pop(c);
            } else {
              context.push('/customers/${c.id}');
            }
          },
        ),
      ),
    );
  }
}

/// Customers added on this phone that the server has not confirmed.
class _UnsentCustomers extends ConsumerWidget {
  const _UnsentCustomers();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final items = ref.watch(unsentCustomersProvider).valueOrNull ?? const [];
    if (items.isEmpty) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
      child: SectionCard(
        title: 'New customers not sent yet',
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 8),
        child: Column(children: [
          for (final e in items)
            ListTile(
              contentPadding: EdgeInsets.zero,
              onTap: () => context.push('/customers/${e.serverId}'),
              leading: Icon(
                e.status == OutboxStatus.rejected ? Icons.error_outline_rounded : Icons.cloud_upload_outlined,
                color: e.status == OutboxStatus.rejected ? AppColors.danger : AppColors.warning,
              ),
              title: Text(e.customerName),
              subtitle: Text(
                e.status == OutboxStatus.rejected ? (e.errorMessage ?? 'Refused by the server') : 'Sent when the connection is back',
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
              ),
              trailing: StatusChip(e.status == OutboxStatus.rejected ? 'rejected' : 'pending'),
            ),
        ]),
      ),
    );
  }
}

class CustomerTile extends StatelessWidget {
  const CustomerTile({super.key, required this.customer, this.onTap});

  final Customer customer;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final c = customer;
    final address = c.primaryAddress;
    return Card(
      child: InkWell(
        borderRadius: BorderRadius.circular(14),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Row(children: [
            InitialsAvatar(InitialsAvatar.initialsOf(c.name)),
            const SizedBox(width: 12),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Row(children: [
                  Expanded(
                    child: Text(c.name,
                        maxLines: 1, overflow: TextOverflow.ellipsis, style: Theme.of(context).textTheme.titleSmall),
                  ),
                  if (!c.isActive) StatusChip(c.status),
                ]),
                const SizedBox(height: 3),
                Text(
                  [c.code, if (c.displayPhone != null) c.displayPhone!].join('  ·  '),
                  style: const TextStyle(color: AppColors.fgMuted, fontSize: 13),
                ),
                if (address != null && (address.city ?? '').isNotEmpty || c.salesRoute != null) ...[
                  const SizedBox(height: 3),
                  Text(
                    [if (address?.city != null) address!.city!, if (c.salesRoute?.name != null) c.salesRoute!.name!].join('  ·  '),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(color: AppColors.fgSubtle, fontSize: 12.5),
                  ),
                ],
              ]),
            ),
            const Icon(Icons.chevron_right_rounded, color: AppColors.fgSubtle),
          ]),
        ),
      ),
    );
  }
}
