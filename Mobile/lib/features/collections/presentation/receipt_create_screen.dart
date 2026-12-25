import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../customers/data/customer_models.dart';
import '../../customers/data/customer_repository.dart';
import '../../invoices/data/invoice_models.dart';
import '../../invoices/data/invoice_repository.dart';
import '../data/collection_models.dart';
import '../data/collection_repository.dart';

/// Records money collected from a customer. The collection is saved on the phone first and
/// sent through mobile sync (`customer_receipt`), so a lost connection never loses it and a
/// retry never records it twice. It settles the customer's open invoices oldest first, or only
/// [invoice] when opened from one.
class ReceiptCreateScreen extends ConsumerStatefulWidget {
  const ReceiptCreateScreen({super.key, this.initialCustomer, this.invoice});

  final Customer? initialCustomer;

  /// The invoice being paid, in full or in part.
  final SalesInvoice? invoice;

  @override
  ConsumerState<ReceiptCreateScreen> createState() => _ReceiptCreateScreenState();
}

class _ReceiptCreateScreenState extends ConsumerState<ReceiptCreateScreen> {
  static final _amountPattern = RegExp(r'^\d{1,13}(\.\d{0,2})?$');

  Customer? _customer;
  DateTime? _chequeDate;
  String? _methodCode;
  String? _accountId;
  final _amount = TextEditingController();
  final _reference = TextEditingController();
  final _notes = TextEditingController();
  bool _busy = false;
  String? _error;
  final _fieldErrors = <String, String>{};

  @override
  void initState() {
    super.initState();
    _customer = widget.initialCustomer;
    final invoice = widget.invoice;
    final owner = invoice?.customer;
    if (invoice != null && owner != null) {
      _customer = Customer(id: owner.id, code: owner.code ?? '', name: owner.name ?? '');
      _amount.text = Dec.parse(invoice.balanceDue).toFixed(2);
    }
    _amount.addListener(() => setState(() {}));
  }

  @override
  void dispose() {
    _amount.dispose();
    _reference.dispose();
    _notes.dispose();
    super.dispose();
  }

  Dec? get _amountValue {
    final text = _amount.text.trim();
    if (!_amountPattern.hasMatch(text)) return null;
    final value = Dec.tryParse(text);
    return value == null || value <= Dec.zero ? null : value;
  }

  static String _isoDate(DateTime d) =>
      '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

  Future<void> _pickChequeDate() async {
    final now = DateTime.now();
    final picked = await showDatePicker(
      context: context,
      initialDate: _chequeDate ?? now,
      firstDate: now.subtract(const Duration(days: 180)),
      lastDate: now.add(const Duration(days: 365)),
    );
    if (picked != null && mounted) setState(() => _chequeDate = picked);
  }

  Future<void> _pickCustomer() async {
    final c = await context.push<Customer>('/pick/customer');
    if (c != null) setState(() => _customer = c);
  }

  void _chooseMethod(PaymentMethod method, CollectionSetup setup) {
    final allowed = accountsFor(method, setup.accounts);
    setState(() {
      _methodCode = method.code;
      _accountId = allowed.length == 1 ? allowed.first.id : (allowed.any((a) => a.id == _accountId) ? _accountId : null);
      _fieldErrors.remove('method');
    });
  }

  Future<void> _submit(CollectionSetup setup, List<SalesInvoice> openInvoices) async {
    if (_busy) return;
    final method = setup.methods.where((m) => m.code == _methodCode).firstOrNull;
    final account = setup.accounts.where((a) => a.id == _accountId).firstOrNull;
    final amount = _amountValue;
    final errors = <String, String>{
      if (_customer == null) 'customer': 'Choose the customer who paid.',
      if (method == null) 'method': 'Choose how the customer paid.',
      if (method != null && account == null) 'account': 'Choose the account the money goes into.',
      if (amount == null) 'amount': 'Enter the amount received, for example 2500 or 2500.50.',
      if (method != null && method.requiresReference && _reference.text.trim().isEmpty)
        'reference': method.methodType == 'cheque' ? 'Enter the cheque number.' : 'Enter the reference.',
      if (widget.invoice != null && amount != null && amount > Dec.parse(widget.invoice!.balanceDue))
        'amount': 'The balance due is ${money(widget.invoice!.balanceDue)}.',
    };
    setState(() {
      _fieldErrors
        ..clear()
        ..addAll(errors);
      _error = null;
    });
    if (errors.isNotEmpty) return;

    setState(() => _busy = true);
    final openingShare = _openingShare(amount!);
    final allocations = allocateOldestFirst(amount - openingShare, openInvoices);
    final outbox = ref.read(receiptOutboxProvider);
    try {
      final entry = await outbox.enqueue(
        payload: buildReceiptPayload(
          customerId: _customer!.id,
          receiptDate: todayColombo(),
          method: method!,
          account: account!,
          amount: amount,
          reference: _reference.text,
          chequeDate: method.methodType == 'cheque' && _chequeDate != null ? _isoDate(_chequeDate!) : null,
          notes: _notes.text,
          allocations: allocations,
          openingAmount: openingShare,
        ),
        summary: {
          'customer_name': _customer!.name,
          'customer_code': _customer!.code,
          'method': method.name,
          'amount': amount.toFixed(2),
          'invoice_count': allocations.length,
        },
      );
      final outcome = await outbox.send(entry.clientTransactionId);
      _invalidate();
      if (!mounted) return;
      if (outcome.rejected) {
        // Nothing was recorded: drop the entry so the corrected collection is sent fresh.
        await outbox.discardRejected(entry.clientTransactionId);
        ref.invalidate(unconfirmedReceiptsProvider);
        setState(() => _error = friendlyMessageFor(outcome.entry.errorCode, outcome.entry.errorMessage ?? 'The collection was not accepted.'));
        return;
      }
      final messenger = ScaffoldMessenger.of(context);
      messenger.showSnackBar(SnackBar(
        content: Text(outcome.confirmed
            ? 'Collection ${outcome.entry.serverReference ?? ''} recorded: ${moneyDec(amount)}'
            : 'Saved on this phone. It will be sent when the connection is back.'),
      ));
      context.pop(true);
    } catch (e) {
      if (mounted) setState(() => _error = e is ApiException ? e.userMessage : e.toString());
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  /// What is still open of the customer's old (opening) balance. A payment opened from one invoice never touches it.
  Dec get _openingOutstanding {
    final id = _customer?.id;
    if (id == null || widget.invoice != null) return Dec.zero;
    return Dec.tryParse(ref.read(customerSummaryProvider(id)).valueOrNull?.openingOutstanding ?? '') ?? Dec.zero;
  }

  /// The old balance is the oldest debt, so it is paid first; the rest goes to the invoices.
  Dec _openingShare(Dec amount) {
    final open = _openingOutstanding;
    if (open <= Dec.zero) return Dec.zero;
    return amount < open ? amount : open;
  }

  void _invalidate() {
    ref.invalidate(unconfirmedReceiptsProvider);
    ref.invalidate(todayCollectionsProvider);
    final invoiceId = widget.invoice?.id;
    if (invoiceId != null) ref.invalidate(invoiceProvider(invoiceId));
    final id = _customer?.id;
    if (id != null) {
      ref.invalidate(customerOutstandingInvoicesProvider(id));
      ref.invalidate(customerSummaryProvider(id));
    }
  }

  @override
  Widget build(BuildContext context) {
    final setup = ref.watch(collectionSetupProvider);
    return Scaffold(
      appBar: AppBar(title: const Text('Record collection')),
      body: setup.when(
        loading: () => const LoadingView(label: 'Loading payment methods…'),
        error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(collectionSetupProvider)),
        data: (s) => _form(context, s),
      ),
    );
  }

  Widget _form(BuildContext context, CollectionSetup setup) {
    final customer = _customer;
    final open = customer == null || widget.invoice != null ? null : ref.watch(customerOutstandingInvoicesProvider(customer.id));
    final invoice = widget.invoice;
    final summary = customer == null ? null : ref.watch(customerSummaryProvider(customer.id));
    final openInvoices = invoice != null ? [invoice] : open?.valueOrNull ?? const <SalesInvoice>[];
    final method = setup.methods.where((m) => m.code == _methodCode).firstOrNull;
    final allowed = method == null ? const <CollectionAccount>[] : accountsFor(method, setup.accounts);
    final amount = _amountValue;
    final openingOutstanding = _openingOutstanding;
    final openingShare = amount == null ? Dec.zero : _openingShare(amount);
    final allocations = amount == null ? const <Allocation>[] : allocateOldestFirst(amount - openingShare, openInvoices);
    var allocated = Dec.zero;
    for (final a in allocations) {
      allocated = allocated + a.amount;
    }
    allocated = allocated + openingShare;
    // Without a connection the old balance is unknown and the invoices are only a saved copy,
    // so no preview is shown: the server settles the oldest debts when the collection arrives.
    bool noConnection(Object? e) => e is ApiException && e.kind == ApiFailureKind.network;
    final offline = noConnection(summary?.error) || noConnection(open?.error);

    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 4, 16, 32),
      children: [
        if (!setup.hasOwnFloat) ...[
          const Notice(
            tone: NoticeTone.warning,
            title: 'No cash float',
            message: 'Cash and cheques are recorded into your own cash float, and this login has none. Only a sales representative login has a float. If you are a representative, ask the office to add one under Cash & Bank Accounts. Bank transfers and cards still work.',
          ),
          const SizedBox(height: 12),
        ],
        if (_error != null) ...[
          Notice(tone: NoticeTone.danger, title: 'Not recorded', message: _error!),
          const SizedBox(height: 12),
        ],
        SectionCard(
          title: 'Customer',
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              ListTile(
                contentPadding: EdgeInsets.zero,
                leading: const Icon(Icons.storefront_outlined),
                title: Text(customer?.name ?? 'Choose customer'),
                subtitle: customer != null
                    ? Text(customer.code)
                    : (_fieldErrors['customer'] != null ? Text(_fieldErrors['customer']!, style: const TextStyle(color: AppColors.danger)) : null),
                trailing: const Icon(Icons.chevron_right_rounded),
                onTap: _busy || invoice != null ? null : _pickCustomer,
              ),
              if (summary != null) ...[
                const Divider(height: 16),
                summary.when(
                  loading: () => const LinearProgressIndicator(),
                  error: (e, _) => InkWell(
                    onTap: () => ref.invalidate(customerSummaryProvider(customer!.id)),
                    child: const Text('Could not load the outstanding balance. Tap to retry.', style: TextStyle(color: AppColors.fgMuted)),
                  ),
                  data: (s) => InfoRow('Current outstanding', money(s.outstandingBalance), emphasize: true),
                ),
              ],
            ],
          ),
        ),
        const SizedBox(height: 12),
        SectionCard(
          title: 'Payment',
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final m in setup.methods)
                    ChoiceChip(
                      label: Text(m.name),
                      selected: _methodCode == m.code,
                      onSelected: accountsFor(m, setup.accounts).isEmpty || _busy ? null : (_) => _chooseMethod(m, setup),
                    ),
                ],
              ),
              if (_fieldErrors['method'] != null)
                Padding(
                  padding: const EdgeInsets.only(top: 6),
                  child: Text(_fieldErrors['method']!, style: const TextStyle(color: AppColors.danger, fontSize: 12)),
                ),
              if (method != null) ...[
                const SizedBox(height: 12),
                if (allowed.length > 1)
                  DropdownButtonFormField<String>(
                    initialValue: _accountId,
                    decoration: InputDecoration(labelText: 'Into account', errorText: _fieldErrors['account']),
                    items: [for (final a in allowed) DropdownMenuItem(value: a.id, child: Text(a.name))],
                    onChanged: _busy ? null : (v) => setState(() => _accountId = v),
                  )
                else if (allowed.length == 1)
                  InfoRow('Into account', allowed.first.name),
              ],
              const SizedBox(height: 12),
              TextField(
                controller: _amount,
                enabled: !_busy,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                inputFormatters: [FilteringTextInputFormatter.allow(RegExp(r'[0-9.]'))],
                decoration: InputDecoration(labelText: 'Amount received (LKR)', errorText: _fieldErrors['amount']),
              ),
              if (method != null && (method.requiresReference || method.methodType != 'cash')) ...[
                const SizedBox(height: 12),
                TextField(
                  controller: _reference,
                  enabled: !_busy,
                  maxLength: 100,
                  decoration: InputDecoration(
                    labelText: method.methodType == 'cheque' ? 'Cheque number' : 'Reference',
                    errorText: _fieldErrors['reference'],
                  ),
                ),
              ],
              if (method?.methodType == 'cheque')
                ListTile(
                  contentPadding: EdgeInsets.zero,
                  leading: const Icon(Icons.event_outlined),
                  title: const Text('Cheque date'),
                  subtitle: Text(_chequeDate == null ? 'Today' : businessDate(_isoDate(_chequeDate!))),
                  onTap: _busy ? null : _pickChequeDate,
                ),
              const SizedBox(height: 4),
              TextField(
                controller: _notes,
                enabled: !_busy,
                maxLength: 1000,
                maxLines: 2,
                minLines: 1,
                decoration: const InputDecoration(labelText: 'Notes (optional)'),
              ),
            ],
          ),
        ),
        if (customer != null && openingOutstanding > Dec.zero) ...[
          const SizedBox(height: 12),
          SectionCard(
            title: 'Old balance',
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const Text('Brought forward from before the app. It is paid first.', style: TextStyle(color: AppColors.fgMuted, fontSize: 13)),
                const SizedBox(height: 8),
                InfoRow('Still open', moneyDec(openingOutstanding)),
                if (openingShare > Dec.zero) ...[
                  InfoRow('Paid by this collection', moneyDec(openingShare), emphasize: true),
                  InfoRow('Left after this payment', moneyDec(openingOutstanding - openingShare)),
                ],
              ],
            ),
          ),
        ],
        if (customer != null) ...[
          const SizedBox(height: 12),
          SectionCard(
            title: 'Settles',
            child: invoice != null
                ? Column(
                    children: [
                      InfoRow(invoice.invoiceNumber, 'Due ${money(invoice.balanceDue)}'),
                      if (amount != null && amount <= Dec.parse(invoice.balanceDue))
                        InfoRow('Left after this payment', moneyDec(Dec.parse(invoice.balanceDue) - amount), emphasize: true),
                    ],
                  )
                : offline
                ? const Text('No connection. The money will be applied to the oldest debts when this collection reaches the server.', style: TextStyle(color: AppColors.fgMuted))
                : open == null || open.isLoading
                ? const LinearProgressIndicator()
                : open.hasError
                ? ErrorView(error: open.error!, compact: true, onRetry: () => ref.invalidate(customerOutstandingInvoicesProvider(customer.id)))
                : openInvoices.isEmpty
                ? const Text('No open invoices. Anything not owed stays as a credit on the customer\'s account.', style: TextStyle(color: AppColors.fgMuted))
                : Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      const Text('Applied to the oldest invoices first.', style: TextStyle(color: AppColors.fgMuted, fontSize: 13)),
                      const SizedBox(height: 8),
                      for (final inv in openInvoices)
                        InfoRow(
                          '${inv.invoiceNumber} · ${businessDate(inv.invoiceDate)}',
                          () {
                            final share = allocations.where((a) => a.invoice.id == inv.id).firstOrNull;
                            return share == null ? 'Due ${money(inv.balanceDue)}' : '${moneyDec(share.amount)} of ${money(inv.balanceDue)}';
                          }(),
                        ),
                      if (amount != null && amount > allocated) ...[
                        const Divider(),
                        InfoRow('Left as credit', moneyDec(amount - allocated), emphasize: true),
                      ],
                    ],
                  ),
          ),
        ],
        const SizedBox(height: 16),
        FilledButton.icon(
          onPressed: _busy || (customer != null && open != null && open.isLoading) ? null : () => _submit(setup, openInvoices),
          icon: _busy
              ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
              : const Icon(Icons.check_rounded),
          label: Text(_busy ? 'Sending…' : amount == null ? 'Record collection' : 'Record ${moneyDec(amount)}'),
        ),
      ],
    );
  }
}
