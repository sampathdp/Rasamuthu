import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/providers.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../invoices/data/invoice_outbox.dart';
import '../../invoices/data/invoice_repository.dart';
import '../../invoices/presentation/invoice_list_screen.dart';
import '../data/customer_models.dart';
import '../data/customer_repository.dart';
import 'customer_map_screen.dart';

class CustomerDetailScreen extends ConsumerWidget {
  const CustomerDetailScreen({super.key, required this.customerId});

  final String customerId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final customer = ref.watch(customerProvider(customerId));
    final session = ref.watch(sessionProvider);
    final unsent = ref.watch(unsentCustomerProvider(customerId)).valueOrNull;
    // Sent while this screen is open: show the server's copy, with its code.
    ref.listen(unsentCustomerProvider(customerId), (prev, next) {
      if (prev?.valueOrNull == null || !next.hasValue || next.value != null) return;
      ref.invalidate(customerProvider(customerId));
      ref.invalidate(customerSummaryProvider(customerId));
      ref.invalidate(customerCreditProvider(customerId));
    });
    return Scaffold(
      appBar: AppBar(title: const Text('Customer'), actions: [
        if (unsent == null && customer.valueOrNull != null && session.can(Perm.customersUpdate))
          IconButton(
            tooltip: 'Edit customer',
            icon: const Icon(Icons.edit_outlined),
            onPressed: () => context.push('/customers/$customerId/edit'),
          ),
      ]),
      floatingActionButton: customer.valueOrNull?.isActive == true && unsent?.status != OutboxStatus.rejected && session.can(Perm.invoicesCreate)
          ? FloatingActionButton.extended(
              onPressed: () => context.push('/invoices/new', extra: customer.value),
              icon: const Icon(Icons.receipt_long_rounded),
              label: const Text('New invoice'),
            )
          : null,
      body: customer.when(
        loading: () => const LoadingView(),
        error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(customerProvider(customerId))),
        data: (c) => RefreshIndicator(
          onRefresh: () async {
            ref.invalidate(customerProvider(customerId));
            ref.invalidate(customerSummaryProvider(customerId));
            ref.invalidate(customerCreditProvider(customerId));
            ref.invalidate(customerOutstandingInvoicesProvider(customerId));
            ref.invalidate(customerRecentInvoicesProvider(customerId));
          },
          child: ListView(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 96),
            children: [
              if (unsent != null) ...[
                _UnsentNotice(entry: unsent),
                const SizedBox(height: 12),
              ],
              _Header(customer: c),
              const SizedBox(height: 12),
              _BalanceCard(customerId: c.id),
              if (unsent == null && session.can(Perm.receiptsCreate)) ...[
                const SizedBox(height: 8),
                OutlinedButton.icon(
                  onPressed: () => context.push('/collections/new', extra: c),
                  icon: const Icon(Icons.payments_outlined),
                  label: const Text('Record collection'),
                ),
              ],
              if (unsent == null && session.can(Perm.returnsCreate)) ...[
                const SizedBox(height: 8),
                OutlinedButton.icon(
                  onPressed: () => context.push('/returns/new', extra: c),
                  icon: const Icon(Icons.assignment_return_rounded),
                  label: const Text('Return without invoice'),
                ),
              ],
              const SizedBox(height: 12),
              if (unsent == null)
                _CreditCard(customer: c)
              else
                SectionCard(
                  title: 'Credit',
                  child: Column(children: [
                    InfoRow('Credit allowed', c.isCreditAllowed ? 'Yes' : 'No'),
                    if (c.isCreditAllowed) InfoRow('Credit limit', money(c.creditLimit)),
                    if (c.isCreditAllowed) InfoRow('Credit days', c.creditDays?.toString()),
                  ]),
                ),
              const SizedBox(height: 12),
              _ContactCard(customer: c),
              if (unsent == null) ...[
                const SizedBox(height: 12),
                _OutstandingCard(customerId: c.id),
                const SizedBox(height: 12),
                _RecentInvoicesCard(customerId: c.id),
              ],
            ],
          ),
        ),
      ),
    );
  }
}

/// Tells that the customer is only on this phone, and lets a refused one be corrected or removed.
class _UnsentNotice extends ConsumerWidget {
  const _UnsentNotice({required this.entry});

  final OutboxEntry entry;

  Future<void> _remove(BuildContext context, WidgetRef ref) async {
    final outbox = ref.read(customerOutboxProvider);
    final waiting = await outbox.documentsWaitingFor(entry.serverId!);
    if (!context.mounted) return;
    if (waiting > 0) {
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(
        content: Text('$waiting saved document${waiting == 1 ? ' needs' : 's need'} this customer. Correct the customer instead.'),
      ));
      return;
    }
    await outbox.discardRejected(entry.clientTransactionId);
    await ref.read(snapshotStoreProvider).removeCustomer(entry.serverId!);
    if (!context.mounted) return;
    ref.read(customerRevisionProvider.notifier).state++;
    context.pop();
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (entry.status != OutboxStatus.rejected) {
      return const Notice(
        tone: NoticeTone.warning,
        title: 'Not sent yet',
        message: 'This customer is saved on this phone and is sent automatically when the connection is back. You can already make invoices.',
      );
    }
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Notice(
        tone: NoticeTone.danger,
        title: 'Refused by the server',
        message: friendlyMessageFor(entry.errorCode, entry.errorMessage ?? 'The customer was not accepted.'),
      ),
      const SizedBox(height: 8),
      FilledButton.icon(
        onPressed: () => context.push('/customers/${entry.serverId}/edit'),
        icon: const Icon(Icons.edit_outlined),
        label: const Text('Correct and send again'),
      ),
      TextButton.icon(
        onPressed: () => _remove(context, ref),
        icon: const Icon(Icons.delete_outline_rounded),
        label: const Text('Remove from this phone'),
      ),
    ]);
  }
}

class _Header extends StatelessWidget {
  const _Header({required this.customer});

  final Customer customer;

  @override
  Widget build(BuildContext context) {
    final c = customer;
    return SectionCard(
      child: Row(children: [
        InitialsAvatar(InitialsAvatar.initialsOf(c.name), size: 54),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(c.name, style: Theme.of(context).textTheme.titleLarge),
            if (c.businessName != null && c.businessName != c.name)
              Text(c.businessName!, style: const TextStyle(color: AppColors.fgMuted)),
            const SizedBox(height: 6),
            Wrap(spacing: 8, runSpacing: 6, crossAxisAlignment: WrapCrossAlignment.center, children: [
              Text(c.code, style: const TextStyle(fontWeight: FontWeight.w600, color: AppColors.fgMuted)),
              StatusChip(c.status),
              if (c.category?.name != null) StatusChip(c.category!.name!, tone: AppColors.info),
            ]),
          ]),
        ),
      ]),
    );
  }
}

class _BalanceCard extends ConsumerWidget {
  const _BalanceCard({required this.customerId});

  final String customerId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final summary = ref.watch(customerSummaryProvider(customerId));
    return SectionCard(
      title: 'Account',
      child: summary.when(
        loading: () => const Padding(padding: EdgeInsets.all(12), child: LinearProgressIndicator()),
        error: (e, _) => ErrorView(error: e, compact: true, onRetry: () => ref.invalidate(customerSummaryProvider(customerId))),
        data: (s) => Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          const Text('Outstanding balance', style: TextStyle(color: AppColors.fgMuted)),
          const SizedBox(height: 4),
          Text(money(s.outstandingBalance), style: Theme.of(context).textTheme.headlineSmall),
          const SizedBox(height: 10),
          if (s.openingBalance != null) ...[
            InfoRow('Opening balance', money(s.openingBalance)),
            InfoRow('Opening balance date', businessDate(s.openingDate)),
            if (s.openingOutstanding != null) InfoRow('Opening balance still open', money(s.openingOutstanding)),
          ],
          InfoRow('Invoices', '${s.invoiceCount}'),
          InfoRow('Open invoices', '${s.openInvoiceCount}'),
          InfoRow('Receipts', '${s.receiptCount}'),
          if (s.lastInvoiceNumber != null) InfoRow('Last invoice', '${s.lastInvoiceNumber} · ${businessDate(s.lastInvoiceDate)}'),
          if (s.lastReceiptNumber != null)
            InfoRow('Last receipt', '${s.lastReceiptNumber} · ${money(s.lastReceiptAmount)}'),
        ]),
      ),
    );
  }
}

class _CreditCard extends ConsumerWidget {
  const _CreditCard({required this.customer});

  final Customer customer;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final credit = ref.watch(customerCreditProvider(customer.id));
    return SectionCard(
      title: 'Credit',
      trailing: credit.valueOrNull == null ? null : StatusChip(credit.value!.decision),
      child: Column(children: [
        InfoRow('Credit allowed', customer.isCreditAllowed ? 'Yes' : 'No'),
        InfoRow('Credit limit', money(customer.creditLimit)),
        InfoRow('Credit days', customer.creditDays?.toString()),
        if (customer.paymentTerm != null) InfoRow('Payment term', customer.paymentTerm!.label),
        ...credit.when(
          loading: () => [const Padding(padding: EdgeInsets.only(top: 8), child: LinearProgressIndicator())],
          error: (e, _) => [Padding(padding: const EdgeInsets.only(top: 8), child: ErrorView(error: e, compact: true))],
          data: (cc) => [
            InfoRow('Available credit', money(cc.availableCredit), emphasize: true),
            for (final w in cc.warnings)
              Padding(padding: const EdgeInsets.only(top: 8), child: Notice(message: w, tone: NoticeTone.warning)),
          ],
        ),
      ]),
    );
  }
}

class _ContactCard extends StatelessWidget {
  const _ContactCard({required this.customer});

  final Customer customer;

  @override
  Widget build(BuildContext context) {
    final c = customer;
    return SectionCard(
      title: 'Contact & location',
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        InfoRow('Phone', c.displayPhone),
        InfoRow('Email', c.email),
        InfoRow('Route', c.salesRoute?.label),
        InfoRow('Branch', c.branch?.label),
        if (c.vatNumber != null) InfoRow('VAT no.', c.vatNumber),
        for (final a in c.addresses)
          InfoRow(titleCase(a.type ?? 'Address'), a.formatted),
        for (final p in c.contacts)
          InfoRow(p.isPrimary ? 'Primary contact' : 'Contact',
              [p.name, p.designation, p.mobile ?? p.phone].where((e) => e != null && e.isNotEmpty).join(' · ')),
        const SizedBox(height: 6),
        if (c.hasCoordinates) ...[
          InfoRow('Coordinates', '${c.latitude}, ${c.longitude}'),
          if (customerPosition(c) != null)
            OutlinedButton.icon(
              onPressed: () => context.push('/customers/map?id=${c.id}'),
              icon: const Icon(Icons.map_outlined),
              label: const Text('Show on map'),
            ),
        ] else
          const Notice(message: 'No location is stored for this customer in the ERP.', tone: NoticeTone.info),
      ]),
    );
  }
}

class _OutstandingCard extends ConsumerWidget {
  const _OutstandingCard({required this.customerId});

  final String customerId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final list = ref.watch(customerOutstandingInvoicesProvider(customerId));
    return SectionCard(
      title: 'Outstanding invoices',
      padding: const EdgeInsets.fromLTRB(16, 16, 16, 8),
      child: list.when(
        loading: () => const Padding(padding: EdgeInsets.all(12), child: LinearProgressIndicator()),
        error: (e, _) => ErrorView(error: e, compact: true),
        data: (items) => items.isEmpty
            ? const Padding(
                padding: EdgeInsets.symmetric(vertical: 8),
                child: Text('No outstanding invoices of yours for this customer.', style: TextStyle(color: AppColors.fgMuted)),
              )
            : Column(children: [
                for (final inv in items) InvoiceRow(invoice: inv, showBalance: true),
                const Padding(
                  padding: EdgeInsets.only(top: 6),
                  child: Text(
                    'Only invoices raised under your representative are listed. The balance above includes all invoices.',
                    style: TextStyle(color: AppColors.fgSubtle, fontSize: 12),
                  ),
                ),
              ]),
      ),
    );
  }
}

class _RecentInvoicesCard extends ConsumerWidget {
  const _RecentInvoicesCard({required this.customerId});

  final String customerId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final list = ref.watch(customerRecentInvoicesProvider(customerId));
    return SectionCard(
      title: 'Previous invoices',
      padding: const EdgeInsets.fromLTRB(16, 16, 16, 8),
      child: list.when(
        loading: () => const Padding(padding: EdgeInsets.all(12), child: LinearProgressIndicator()),
        error: (e, _) => ErrorView(error: e, compact: true),
        data: (items) => items.isEmpty
            ? const Padding(
                padding: EdgeInsets.symmetric(vertical: 8),
                child: Text('No invoices yet.', style: TextStyle(color: AppColors.fgMuted)),
              )
            : Column(children: [for (final inv in items) InvoiceRow(invoice: inv)]),
      ),
    );
  }
}
