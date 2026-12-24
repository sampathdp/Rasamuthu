import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../customers/data/customer_models.dart';
import '../../customers/presentation/customer_location_dialog.dart';
import '../../products/data/product_models.dart';
import '../../products/data/product_repository.dart';
import '../../products/presentation/stock_quantity.dart';
import '../application/invoice_draft_controller.dart';
import '../data/invoice_outbox.dart';
import 'payment_sheet.dart';

class InvoiceCreateScreen extends ConsumerStatefulWidget {
  const InvoiceCreateScreen({super.key, this.initialCustomer});

  final Customer? initialCustomer;

  @override
  ConsumerState<InvoiceCreateScreen> createState() => _InvoiceCreateScreenState();
}

class _InvoiceCreateScreenState extends ConsumerState<InvoiceCreateScreen> {
  @override
  void initState() {
    super.initState();
    if (widget.initialCustomer != null) {
      Future.microtask(() => _setCustomer(widget.initialCustomer!));
    }
  }

  Future<void> _pickCustomer() async {
    final c = await context.push<Customer>('/pick/customer?route=today');
    if (c != null && mounted) await _setCustomer(c);
  }

  Future<void> _setCustomer(Customer customer) async {
    ref.read(invoiceDraftProvider.notifier).setCustomer(customer);
    await askForCustomerLocation(context, ref, customer);
  }

  Future<void> _addProduct() async {
    final p = await context.push<Product>('/pick/product');
    if (p != null) ref.read(invoiceDraftProvider.notifier).addProduct(p);
  }

  Future<void> _addReturn() async {
    final p = await context.push<Product>('/pick/product');
    if (p != null) ref.read(invoiceDraftProvider.notifier).addReturn(p);
  }

  Future<void> _addPayment() async {
    final payment = await showPaymentSheet(context, outstanding: ref.read(invoiceDraftProvider).balancePreview);
    if (payment != null) ref.read(invoiceDraftProvider.notifier).addPayment(payment);
  }

  Future<void> _review() async {
    final draft = ref.read(invoiceDraftProvider);
    final ok = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (_) => _ReviewSheet(draft: draft),
    );
    if (ok != true || !mounted) return;
    await _submit();
  }

  Future<void> _submit({bool allowDuplicate = false}) async {
    try {
      final outcome = await ref.read(invoiceDraftProvider.notifier).submit(allowDuplicate: allowDuplicate);
      if (outcome == null || !mounted) return;
      ref.invalidate(unconfirmedInvoicesProvider);
      context.pushReplacement('/invoices/outbox/${outcome.entry.clientTransactionId}');
    } on DuplicateInvoiceException catch (d) {
      if (!mounted) return;
      final waiting = d.entry.status == OutboxStatus.pending;
      final createAnother = await showDialog<bool>(
        context: context,
        barrierDismissible: false,
        builder: (c) => AlertDialog(
          title: const Text('This invoice is already saved'),
          content: Text(
            waiting
                ? 'An identical invoice for ${d.entry.customerName} is saved on this phone and waiting for the server. '
                    'It is sent automatically. Creating it again would bill the customer twice.'
                : 'An identical invoice for ${d.entry.customerName} was posted a few minutes ago${d.entry.serverReference == null ? '' : ' (${d.entry.serverReference})'}. '
                    'It may not show in the list yet. Creating it again would bill the customer twice.',
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(c, true), child: const Text('Create another')),
            FilledButton(onPressed: () => Navigator.pop(c, false), child: const Text('Open saved invoice')),
          ],
        ),
      );
      if (!mounted) return;
      if (createAnother == true) {
        await _submit(allowDuplicate: true);
      } else {
        context.push('/invoices/outbox/${d.entry.clientTransactionId}');
      }
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('Could not save the invoice: $e')));
    }
  }

  @override
  Widget build(BuildContext context) {
    final draft = ref.watch(invoiceDraftProvider);
    final ctrl = ref.read(invoiceDraftProvider.notifier);
    final session = ref.watch(sessionProvider);
    final warehouses = ref.watch(sellableWarehousesProvider);

    return PopScope(
      canPop: draft.lines.isEmpty && !draft.submitting,
      onPopInvokedWithResult: (didPop, _) async {
        if (didPop || draft.submitting) return;
        final leave = await showDialog<bool>(
          context: context,
          builder: (c) => AlertDialog(
            title: const Text('Discard this invoice?'),
            content: const Text('The items you added will be lost. Nothing has been sent to the server.'),
            actions: [
              TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Keep editing')),
              FilledButton(onPressed: () => Navigator.pop(c, true), child: const Text('Discard')),
            ],
          ),
        );
        if (leave == true && context.mounted) Navigator.of(context).pop();
      },
      child: Scaffold(
        appBar: AppBar(title: const Text('New invoice')),
        bottomNavigationBar: _SubmitBar(draft: draft, deviceActive: session.deviceActive, onReview: _review),
        body: ListView(
          padding: const EdgeInsets.fromLTRB(16, 4, 16, 24),
          children: [
            if (!session.deviceActive)
              const Padding(
                padding: EdgeInsets.only(bottom: 12),
                child: Notice(
                  tone: NoticeTone.warning,
                  title: 'Device not approved',
                  message: 'You can prepare the invoice, but it can only be submitted after an administrator approves this device.',
                ),
              ),
            _StepCard(
              step: 1,
              title: 'Customer',
              child: draft.customer == null
                  ? OutlinedButton.icon(onPressed: _pickCustomer, icon: const Icon(Icons.storefront_outlined), label: const Text('Select customer'))
                  : ListTile(
                      contentPadding: EdgeInsets.zero,
                      leading: InitialsAvatar(InitialsAvatar.initialsOf(draft.customer!.name)),
                      title: Text(draft.customer!.name, style: const TextStyle(fontWeight: FontWeight.w600)),
                      subtitle: Text('${draft.customer!.code} · credit ${draft.customer!.isCreditAllowed ? 'allowed' : 'not allowed'}'),
                      trailing: TextButton(onPressed: _pickCustomer, child: const Text('Change')),
                    ),
            ),
            const SizedBox(height: 12),
            _StepCard(
              step: 2,
              title: 'Warehouse',
              child: warehouses.when(
                loading: () => const LinearProgressIndicator(),
                error: (e, _) => ErrorView(error: e, compact: true, onRetry: () => ref.invalidate(sellableWarehousesProvider)),
                data: (list) {
                  // A representative bills from their own stock only: select it without asking.
                  if (list.length == 1 && draft.warehouse == null) {
                    WidgetsBinding.instance.addPostFrameCallback((_) => ctrl.setWarehouse(list.first));
                  }
                  return list.isEmpty
                    ? const Notice(tone: NoticeTone.warning, message: 'No stock is available to you. Ask the warehouse to load your stock.')
                    : DropdownButtonFormField<String>(
                        initialValue: draft.warehouse?.id,
                        isExpanded: true,
                        decoration: const InputDecoration(hintText: 'Select warehouse'),
                        items: [
                          for (final w in list)
                            DropdownMenuItem(
                              value: w.id,
                              child: Text(
                                w.name,
                                overflow: TextOverflow.ellipsis,
                              ),
                            ),
                        ],
                        onChanged: (id) => ctrl.setWarehouse(list.firstWhere((w) => w.id == id)),
                      );
                },
              ),
            ),
            const SizedBox(height: 12),
            _StepCard(
              step: 3,
              title: 'Payment type',
              child: SegmentedButton<SaleType>(
                segments: [
                  const ButtonSegment(value: SaleType.cash, label: Text('Cash'), icon: Icon(Icons.payments_outlined)),
                  ButtonSegment(
                    value: SaleType.credit,
                    label: const Text('Credit'),
                    icon: const Icon(Icons.schedule_rounded),
                    enabled: draft.customer?.isCreditAllowed ?? false,
                  ),
                ],
                selected: {draft.saleType},
                onSelectionChanged: (s) => ctrl.setSaleType(s.first),
              ),
            ),
            if (draft.saleType == SaleType.credit) ...[const SizedBox(height: 8), _CreditStatus(draft: draft)],
            const SizedBox(height: 12),
            _StepCard(
              step: 4,
              title: 'Items',
              trailing: draft.lines.isEmpty ? null : Text('${draft.lines.length}', style: const TextStyle(color: AppColors.fgMuted)),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  for (final l in draft.lines) ...[_LineEditor(line: l), const SizedBox(height: 10)],
                  for (final f in draft.freeIssues) ...[_FreeIssueCard(free: f), const SizedBox(height: 10)],
                  OutlinedButton.icon(
                    onPressed: draft.customer == null ? null : _addProduct,
                    icon: const Icon(Icons.add_rounded),
                    label: Text(draft.customer == null ? 'Select a customer first' : 'Add product'),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 12),
            if (session.can(Perm.returnsCreate)) ...[
              SectionCard(
                title: 'Sales return',
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    for (final r in draft.returns) ...[_ReturnEditor(key: ValueKey(r.key), line: r), const SizedBox(height: 10)],
                    OutlinedButton.icon(
                      onPressed: draft.customer == null ? null : _addReturn,
                      icon: const Icon(Icons.assignment_return_rounded),
                      label: Text(draft.customer == null ? 'Select a customer first' : 'Add returned product'),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 12),
            ],
            _Totals(draft: draft, canPreviewTax: session.can(Perm.taxView)),
            const SizedBox(height: 12),
            if (draft.saleType == SaleType.credit && session.can(Perm.receiptsCreate)) ...[
              SectionCard(
                title: 'Payment received now',
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    for (final p in draft.payments)
                      ListTile(
                        contentPadding: EdgeInsets.zero,
                        title: Text('${p.method.name} · ${moneyDec(p.amount)}'),
                        subtitle: p.reference.isEmpty && p.chequeDate == null
                            ? null
                            : Text([if (p.reference.isNotEmpty) p.reference, if (p.chequeDate != null) businessDate(p.chequeDate)].join(' · ')),
                        trailing: IconButton(
                          tooltip: 'Remove payment',
                          onPressed: () => ctrl.removePayment(p.key),
                          icon: const Icon(Icons.delete_outline_rounded, color: AppColors.danger),
                        ),
                      ),
                    if (draft.excessPreview != null)
                      Padding(
                        padding: const EdgeInsets.only(bottom: 8),
                        child: Notice(
                          tone: NoticeTone.warning,
                          message: '${draft.returns.isEmpty ? 'The payments are more than the invoice total.' : 'The returns lowered the invoice total below the payments.'} '
                              'The extra ${moneyDec(draft.excessPreview!)} is kept as credit for ${draft.customer?.name ?? 'the customer'}.',
                        ),
                      ),
                    if (draft.payments.isNotEmpty && draft.balancePreview != null) ...[
                      InfoRow('Paid now', moneyDec(draft.paidPreview)),
                      InfoRow('Balance on credit', moneyDec(draft.balancePreview!), emphasize: true),
                      if (draft.excessPreview != null) InfoRow('Kept as customer credit', moneyDec(draft.excessPreview!)),
                      const SizedBox(height: 8),
                    ],
                    OutlinedButton.icon(
                      onPressed: draft.lines.isEmpty ? null : _addPayment,
                      icon: const Icon(Icons.payments_outlined),
                      label: Text(draft.lines.isEmpty ? 'Add products first' : 'Add payment (cash, cheque, bank)'),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 12),
            ],
            TextFormField(
              initialValue: draft.notes,
              maxLength: 1000,
              maxLines: 2,
              decoration: const InputDecoration(labelText: 'Notes (optional)'),
              onChanged: ctrl.setNotes,
            ),
          ],
        ),
      ),
    );
  }
}

class _StepCard extends StatelessWidget {
  const _StepCard({required this.step, required this.title, required this.child, this.trailing});

  final int step;
  final String title;
  final Widget child;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) => SectionCard(
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            CircleAvatar(
              radius: 12,
              backgroundColor: AppColors.accentSoft,
              child: Text(
                '$step',
                style: const TextStyle(color: AppColors.accent, fontSize: 12, fontWeight: FontWeight.w700),
              ),
            ),
            const SizedBox(width: 10),
            Expanded(child: Text(title, style: Theme.of(context).textTheme.titleSmall)),
            if (trailing != null) trailing!,
          ],
        ),
        const SizedBox(height: 12),
        child,
      ],
    ),
  );
}

class _CreditStatus extends StatelessWidget {
  const _CreditStatus({required this.draft});

  final InvoiceDraft draft;

  @override
  Widget build(BuildContext context) {
    final c = draft.credit;
    if (c.isLoading) return const LinearProgressIndicator();
    if (c.error != null)
      return Notice(tone: NoticeTone.danger, message: (c.error is ApiException) ? (c.error as ApiException).userMessage : '${c.error}');
    final v = c.value;
    if (v == null) return const SizedBox.shrink();
    final tone = switch (v.decision) {
      'allowed' => NoticeTone.success,
      'requires_override' => NoticeTone.warning,
      _ => NoticeTone.danger,
    };
    return Notice(
      tone: tone,
      title: 'Credit check: ${titleCase(v.decision)}',
      message:
          'Limit ${money(v.creditLimit)} · outstanding ${money(v.outstandingBalance)} · available ${money(v.availableCredit)}'
          '${v.warnings.isEmpty ? '' : '\n${v.warnings.join('\n')}'}',
    );
  }
}

class _LineEditor extends ConsumerWidget {
  const _LineEditor({required this.line});

  final DraftLine line;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final ctrl = ref.read(invoiceDraftProvider.notifier);
    final p = line.price.value;
    final canEditPrice = ref.watch(sessionProvider.select((s) => s.can(Perm.pricesOverride)));
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(color: AppColors.surface2, borderRadius: BorderRadius.circular(12)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(line.product.name, style: const TextStyle(fontWeight: FontWeight.w600)),
                    Text(
                      '${line.product.code} · ${line.product.invoiceUnit?.code ?? ''}',
                      style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5),
                    ),
                  ],
                ),
              ),
              IconButton(
                tooltip: 'Remove',
                onPressed: () => ctrl.removeLine(line.key),
                icon: const Icon(Icons.delete_outline_rounded, color: AppColors.danger),
              ),
            ],
          ),
          if (line.stock.hasValue && line.product.isStockTracked) ...[
            const SizedBox(height: 6),
            Align(
              alignment: Alignment.centerRight,
              child: StockQuantity(label: 'Available', value: line.stock.value?.quantity, unit: line.stock.value?.unit ?? line.product.baseUnit?.code),
            ),
          ],
          const SizedBox(height: 8),
          Row(
            children: [
              Expanded(
                child: TextFormField(
                  key: ValueKey('q${line.key}'),
                  initialValue: line.quantityText,
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  decoration: InputDecoration(labelText: 'Quantity', suffixText: line.product.invoiceUnit?.code),
                  onChanged: (v) => ctrl.updateQuantity(line.key, v),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: TextFormField(
                  key: ValueKey('d${line.key}'),
                  initialValue: line.discountPercentText,
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  decoration: const InputDecoration(labelText: 'Discount', suffixText: '%'),
                  onChanged: (v) => ctrl.updateDiscount(line.key, v),
                ),
              ),
            ],
          ),
          if (canEditPrice) ...[
            const SizedBox(height: 8),
            TextFormField(
              key: ValueKey('p${line.key}'),
              initialValue: line.priceText,
              keyboardType: const TextInputType.numberWithOptions(decimal: true),
              decoration: InputDecoration(
                labelText: 'Unit price',
                hintText: p != null && p.found ? money(p.price, withCurrency: false) : null,
                helperText: p != null && p.found
                    ? 'Leave empty to use ${money(p.price)}'
                        '${Dec.tryParse(p.minimumPrice)?.isZero == false ? ' · minimum ${money(p.minimumPrice)}' : ''}'
                    : null,
                prefixText: 'LKR ',
              ),
              onChanged: (v) => ctrl.updatePrice(line.key, v),
            ),
          ],
          const SizedBox(height: 8),
          if (line.price.isLoading && !line.hasPriceOverride)
            const Text('Getting price from server…', style: TextStyle(color: AppColors.fgMuted, fontSize: 12.5))
          else if (line.unitPrice != null)
            Row(
              children: [
                Expanded(
                  child: Text(
                    '${moneyDec(line.unitPrice!)} / ${p?.unit?.code ?? line.product.invoiceUnit?.code ?? 'unit'}'
                    '${p?.pricesIncludeTax == true ? ' (incl. tax)' : ''}${line.hasPriceOverride ? ' · edited' : ''}',
                    style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5),
                  ),
                ),
                if (line.netPreview != null) Text(moneyDec(line.netPreview!), style: const TextStyle(fontWeight: FontWeight.w700)),
              ],
            ),
          if (line.batchTiers.length > 1)
            Text(
              line.batchTiers.map((t) => '${quantity2(t.quantity.toFixed(4))} × ${moneyDec(t.price)}').join(' + '),
              style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5),
            ),
          if (line.discount.isLoading) const Text('Checking discount limit…', style: TextStyle(color: AppColors.fgMuted, fontSize: 12.5)),
          if (line.discount.value != null && line.hasDiscount)
            Text(
              'Discount ${money(line.discount.value!.discountAmount)}'
              '${line.discount.value!.limitsConfigured ? (line.discount.value!.withinLimits ? ' · within limit' : ' · over limit') : ' · no limit configured'}',
              style: TextStyle(
                fontSize: 12.5,
                color: line.discount.value!.withinLimits || !line.discount.value!.limitsConfigured ? AppColors.success : AppColors.danger,
              ),
            ),
          if (line.tax.value != null)
            Text(
              'Tax preview: ${line.tax.value!.components.map((c) => '${c.label} ${quantity(c.rate)}% ${money(c.amount, withCurrency: false)}').join(', ')}',
              style: const TextStyle(fontSize: 12.5, color: AppColors.fgMuted),
            ),
          for (final w in line.warningsWith(ref.watch(invoiceDraftProvider.select((d) => d.freeQuantityOf(line.product.id)))))
            Padding(
              padding: const EdgeInsets.only(top: 6),
              child: Notice(tone: NoticeTone.warning, message: w),
            ),
          for (final e in line.problems.where((e) => !e.startsWith('Enter a quantity') || line.quantityText.isNotEmpty))
            Padding(
              padding: const EdgeInsets.only(top: 6),
              child: Notice(tone: NoticeTone.danger, message: e),
            ),
        ],
      ),
    );
  }
}

/// A free line from a product's rule: shown, not editable.
class _FreeIssueCard extends ConsumerWidget {
  const _FreeIssueCard({required this.free});

  final DraftFreeIssue free;

  /// A free product that is not on a line has no stock warning of its own, so check it here.
  String? _shortage(WidgetRef ref) {
    final productId = free.rule.freeProduct.id;
    final warehouseId = ref.watch(invoiceDraftProvider.select((d) => d.warehouse?.id));
    final onALine = ref.watch(invoiceDraftProvider.select((d) => d.lines.any((l) => l.product.id == productId)));
    if (onALine || warehouseId == null || !ref.watch(sessionProvider.select((s) => s.can(Perm.inventoryView)))) return null;
    final stock = ref.watch(productAvailabilityProvider(warehouseId)).valueOrNull;
    if (stock == null) return null;
    final available = Dec.tryParse(stock[productId]?.quantity) ?? Dec.zero;
    final needed = ref.watch(invoiceDraftProvider.select((d) => d.freeQuantityOf(productId)));
    return needed > available ? 'Only ${quantity(available.toFixed(4))} ${free.rule.freeUnitCode} in stock for the free issue.' : null;
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final shortage = _shortage(ref);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        _card(),
        if (shortage != null) Padding(padding: const EdgeInsets.only(top: 6), child: Notice(tone: NoticeTone.warning, message: shortage)),
      ],
    );
  }

  Widget _card() => Container(
    padding: const EdgeInsets.all(12),
    decoration: BoxDecoration(color: AppColors.surface2, borderRadius: BorderRadius.circular(12)),
    child: Row(
      children: [
        const Icon(Icons.card_giftcard_rounded, color: AppColors.success),
        const SizedBox(width: 10),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(free.rule.freeProduct.name ?? free.rule.freeProduct.code ?? 'Item', style: const TextStyle(fontWeight: FontWeight.w600)),
              const Text('Free issue', style: TextStyle(color: AppColors.success, fontSize: 12.5)),
            ],
          ),
        ),
        Text('${quantity(free.quantity.toFixed(4))} ${free.rule.freeUnitCode}', style: const TextStyle(fontWeight: FontWeight.w700)),
      ],
    ),
  );
}

class _ReturnEditor extends ConsumerWidget {
  const _ReturnEditor({super.key, required this.line});

  final DraftReturn line;

  static const _conditions = {'expired': 'Expired', 'damaged': 'Damaged', 'sellable': 'Resaleable'};

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final ctrl = ref.read(invoiceDraftProvider.notifier);
    final canEditPrice = ref.watch(sessionProvider.select((s) => s.can(Perm.pricesOverride)));
    final value = line.valuePreview;
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(color: AppColors.surface2, borderRadius: BorderRadius.circular(12)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Expanded(child: Text(line.product.name, style: const TextStyle(fontWeight: FontWeight.w600))),
              IconButton(
                tooltip: 'Remove return',
                onPressed: () => ctrl.removeReturn(line.key),
                icon: const Icon(Icons.delete_outline_rounded, color: AppColors.danger),
              ),
            ],
          ),
          Row(
            children: [
              Expanded(
                child: TextFormField(
                  initialValue: line.quantityText,
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  decoration: InputDecoration(labelText: 'Returned qty', suffixText: line.product.invoiceUnit?.code),
                  onChanged: (v) => ctrl.updateReturn(line.key, quantityText: v),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: DropdownButtonFormField<String>(
                  initialValue: line.condition,
                  decoration: const InputDecoration(labelText: 'Condition'),
                  items: [for (final e in _conditions.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
                  onChanged: (v) => ctrl.updateReturn(line.key, condition: v),
                ),
              ),
            ],
          ),
          if (canEditPrice) ...[
            const SizedBox(height: 8),
            TextFormField(
              initialValue: line.priceText,
              keyboardType: const TextInputType.numberWithOptions(decimal: true),
              decoration: const InputDecoration(labelText: 'Credit price (empty = current price)', prefixText: 'LKR '),
              onChanged: (v) => ctrl.updateReturn(line.key, priceText: v),
            ),
          ],
          const SizedBox(height: 8),
          Text(
            value == null ? 'The server prices this return.' : 'Return value ${moneyDec(value)}',
            style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5),
          ),
        ],
      ),
    );
  }
}

class _Totals extends StatelessWidget {
  const _Totals({required this.draft, required this.canPreviewTax});

  final InvoiceDraft draft;
  final bool canPreviewTax;

  @override
  Widget build(BuildContext context) {
    final tax = draft.taxPreview;
    return SectionCard(
      title: 'Summary (preview)',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          InfoRow('Subtotal', draft.grossPreview == null ? '—' : moneyDec(draft.grossPreview!)),
          InfoRow('Discounts', draft.discountPreview == null ? '—' : moneyDec(draft.discountPreview!)),
          InfoRow('Net', draft.netPreview == null ? '—' : moneyDec(draft.netPreview!), emphasize: draft.returns.isEmpty),
          if (draft.returns.isNotEmpty) ...[
            InfoRow('Sales return', '- ${moneyDec(draft.returnPreview)}'),
            InfoRow('To pay', draft.netPreview == null ? '—' : moneyDec(draft.lessReturns(draft.netPreview!)), emphasize: true),
          ],
          if (canPreviewTax && tax != null) InfoRow('Tax (server preview)', moneyDec(tax)),
          const SizedBox(height: 8),
          Notice(
            message: canPreviewTax
                ? 'Tax figures are previews from the ERP tax service. The final total, tax breakdown and invoice number are issued by the server when the invoice is posted.'
                : 'Tax is calculated by the server when the invoice is posted. The final total, tax breakdown and invoice number are shown after submission.'
                      '${draft.pricesIncludeTax ? ' Prices on this invoice include tax.' : ''}',
          ),
        ],
      ),
    );
  }
}

class _SubmitBar extends StatelessWidget {
  const _SubmitBar({required this.draft, required this.deviceActive, required this.onReview});

  final InvoiceDraft draft;
  final bool deviceActive;
  final VoidCallback onReview;

  @override
  Widget build(BuildContext context) {
    final problems = draft.problems;
    final enabled = draft.canSubmit && deviceActive;
    // Always say why the button is locked, so the representative is never left guessing.
    final String? reason = enabled || draft.submitting
        ? null
        : problems.isNotEmpty
            ? problems.first
            : draft.anyLoading
                ? 'Checking prices, discounts and credit with the server…'
                : !deviceActive
                    ? 'This device is not approved yet. Ask an administrator to approve it.'
                    : null;
    return SafeArea(
      child: Container(
        padding: const EdgeInsets.fromLTRB(16, 10, 16, 10),
        decoration: const BoxDecoration(
          color: AppColors.surface,
          border: Border(top: BorderSide(color: AppColors.border)),
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (reason != null)
              Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: Text(
                  reason,
                  maxLines: 3,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(color: AppColors.danger, fontSize: 12.5),
                ),
              ),
            FilledButton.icon(
              onPressed: enabled ? onReview : null,
              icon: draft.submitting
                  ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                  : const Icon(Icons.fact_check_outlined),
              label: Text(draft.submitting ? 'Submitting…' : 'Review invoice'),
            ),
          ],
        ),
      ),
    );
  }
}

class _ReviewSheet extends StatelessWidget {
  const _ReviewSheet({required this.draft});

  final InvoiceDraft draft;

  @override
  Widget build(BuildContext context) => SafeArea(
    child: Padding(
      padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text('Review invoice', style: Theme.of(context).textTheme.titleLarge),
          const SizedBox(height: 12),
          InfoRow('Customer', draft.customer?.name),
          InfoRow('Warehouse', draft.warehouse?.name),
          InfoRow('Payment type', titleCase(draft.saleType.name)),
          InfoRow('Items', '${draft.lines.length}'),
          ConstrainedBox(
            constraints: const BoxConstraints(maxHeight: 220),
            child: ListView(
              shrinkWrap: true,
              children: [
                for (final l in draft.lines)
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: 4),
                    child: Row(
                      children: [
                        Expanded(child: Text('${l.product.name}  ×${quantity(l.quantity?.toFixed(4))}', overflow: TextOverflow.ellipsis)),
                        Text(l.netPreview == null ? '—' : moneyDec(l.netPreview!, withCurrency: false)),
                      ],
                    ),
                  ),
                for (final f in draft.freeIssues)
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: 4),
                    child: Row(
                      children: [
                        Expanded(
                          child: Text(
                            '${f.rule.freeProduct.name ?? f.rule.freeProduct.code}  ×${quantity(f.quantity.toFixed(4))}',
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                        const Text('Free'),
                      ],
                    ),
                  ),
              ],
            ),
          ),
          const Divider(),
          InfoRow('Net before tax (preview)', draft.netPreview == null ? '—' : moneyDec(draft.netPreview!), emphasize: draft.returns.isEmpty),
          if (draft.returns.isNotEmpty) ...[
            InfoRow('Sales return', '- ${moneyDec(draft.returnPreview)}'),
            InfoRow('To pay (preview)', draft.netPreview == null ? '—' : moneyDec(draft.lessReturns(draft.netPreview!)), emphasize: true),
          ],
          if (draft.creditPayments.isNotEmpty) ...[
            for (final p in draft.creditPayments) InfoRow('Paid by ${p.method.name}', moneyDec(p.amount)),
            InfoRow('Balance on credit (preview)', draft.balancePreview == null ? '—' : moneyDec(draft.balancePreview!), emphasize: true),
            if (draft.excessPreview != null) InfoRow('Kept as customer credit (preview)', moneyDec(draft.excessPreview!)),
          ],
          const SizedBox(height: 8),
          const Notice(
            message:
                'Submitting posts the invoice in the ERP. The server checks stock, prices, discount limits, credit and tax, '
                'and issues the invoice number. If the connection drops, the invoice stays on this phone and is re-sent safely.',
          ),
          const SizedBox(height: 14),
          FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Submit invoice')),
          const SizedBox(height: 6),
          TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Back to edit')),
        ],
      ),
    ),
  );
}
