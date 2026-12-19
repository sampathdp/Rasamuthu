import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/paged_list.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../data/customer_models.dart';
import '../data/customer_repository.dart';

class CustomerListScreen extends ConsumerStatefulWidget {
  const CustomerListScreen({super.key, this.pickMode = false});

  /// When true, tapping a customer returns it (used by invoice creation).
  final bool pickMode;

  @override
  ConsumerState<CustomerListScreen> createState() => _CustomerListScreenState();
}

class _CustomerListScreenState extends ConsumerState<CustomerListScreen> {
  String? _status = 'active';

  @override
  Widget build(BuildContext context) {
    final repo = ref.watch(customerRepositoryProvider);
    final revision = ref.watch(customerRevisionProvider);
    final canAdd = !widget.pickMode && ref.watch(sessionProvider).can(Perm.customersCreate);
    return Scaffold(
      appBar: AppBar(title: Text(widget.pickMode ? 'Select customer' : 'Customers')),
      floatingActionButton: canAdd
          ? FloatingActionButton.extended(
              onPressed: () => context.push('/customers/new'),
              icon: const Icon(Icons.add_business_rounded),
              label: const Text('Add customer'),
            )
          : null,
      body: PagedList<Customer>(
        reloadToken: (_status, revision),
        searchHint: 'Search name, code or phone',
        emptyTitle: 'No customers assigned',
        emptyMessage: 'Customers assigned to you in the ERP appear here.',
        emptyIcon: Icons.storefront_outlined,
        fetch: (page, search) => repo.list(page: page, search: search, status: _status),
        header: widget.pickMode
            ? null
            : Padding(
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
