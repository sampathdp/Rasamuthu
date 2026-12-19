import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/common.dart';
import '../../../core/widgets/state_views.dart';
import '../../collections/data/collection_models.dart';
import '../../collections/data/collection_repository.dart';
import '../application/invoice_draft_controller.dart';

/// Asks for one payment taken with a credit sale: how, how much and into which account.
/// Returns the payment, or null when the sheet is closed.
Future<DraftPayment?> showPaymentSheet(BuildContext context, {Dec? outstanding}) => showModalBottomSheet<DraftPayment>(
  context: context,
  isScrollControlled: true,
  showDragHandle: true,
  builder: (_) => _PaymentSheet(outstanding: outstanding),
);

class _PaymentSheet extends ConsumerStatefulWidget {
  const _PaymentSheet({this.outstanding});

  final Dec? outstanding;

  @override
  ConsumerState<_PaymentSheet> createState() => _PaymentSheetState();
}

class _PaymentSheetState extends ConsumerState<_PaymentSheet> {
  static final _amountPattern = RegExp(r'^\d{1,13}(\.\d{0,2})?$');

  String? _methodCode;
  String? _accountId;
  DateTime? _chequeDate;
  final _amount = TextEditingController();
  final _reference = TextEditingController();
  final _errors = <String, String>{};

  @override
  void dispose() {
    _amount.dispose();
    _reference.dispose();
    super.dispose();
  }

  static String _isoDate(DateTime d) => '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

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

  void _add(CollectionSetup setup) {
    final method = setup.methods.where((m) => m.code == _methodCode).firstOrNull;
    final account = setup.accounts.where((a) => a.id == _accountId).firstOrNull;
    final text = _amount.text.trim();
    final parsed = _amountPattern.hasMatch(text) ? Dec.tryParse(text) : null;
    final amount = parsed == null || parsed <= Dec.zero ? null : parsed;
    final reference = _reference.text.trim();
    setState(() {
      _errors
        ..clear()
        ..addAll({
          if (method == null) 'method': 'Choose how the customer paid.',
          if (method != null && account == null) 'account': 'Choose the account the money goes into.',
          if (amount == null) 'amount': 'Enter the amount received, for example 2500 or 2500.50.',
          if (method != null && method.requiresReference && reference.isEmpty)
            'reference': method.methodType == 'cheque' ? 'Enter the cheque number.' : 'Enter the reference.',
        });
    });
    if (_errors.isNotEmpty) return;
    Navigator.pop(
      context,
      DraftPayment(
        method: method!,
        account: account!,
        amount: amount!,
        reference: reference,
        chequeDate: method.methodType == 'cheque' ? _isoDate(_chequeDate ?? DateTime.now()) : null,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final setup = ref.watch(collectionSetupProvider);
    return SafeArea(
      child: Padding(
        padding: EdgeInsets.fromLTRB(20, 0, 20, 16 + MediaQuery.viewInsetsOf(context).bottom),
        child: setup.when(
          loading: () => const LoadingView(label: 'Loading payment methods…'),
          error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(collectionSetupProvider)),
          data: (s) => SingleChildScrollView(child: _form(s)),
        ),
      ),
    );
  }

  Widget _form(CollectionSetup setup) {
    final method = setup.methods.where((m) => m.code == _methodCode).firstOrNull;
    final allowed = method == null ? const <CollectionAccount>[] : accountsFor(method, setup.accounts);
    final outstanding = widget.outstanding;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text('Add payment', style: Theme.of(context).textTheme.titleLarge),
        if (outstanding != null) Text('Still to pay: ${moneyDec(outstanding)}', style: const TextStyle(color: AppColors.fgMuted)),
        const SizedBox(height: 12),
        if (setup.methods.isEmpty)
          const Notice(tone: NoticeTone.warning, message: 'No payment methods on this phone. Connect to the internet and sync once.'),
        Wrap(
          spacing: 8,
          runSpacing: 8,
          children: [
            for (final m in setup.methods)
              ChoiceChip(
                label: Text(m.name),
                selected: _methodCode == m.code,
                onSelected: accountsFor(m, setup.accounts).isEmpty
                    ? null
                    : (_) => setState(() {
                        final accounts = accountsFor(m, setup.accounts);
                        _methodCode = m.code;
                        _accountId = accounts.length == 1 ? accounts.first.id : null;
                        _errors.remove('method');
                      }),
              ),
          ],
        ),
        if (_errors['method'] != null) Text(_errors['method']!, style: const TextStyle(color: AppColors.danger, fontSize: 12)),
        if (allowed.length > 1) ...[
          const SizedBox(height: 12),
          DropdownButtonFormField<String>(
            key: ValueKey(_methodCode),
            initialValue: _accountId,
            isExpanded: true,
            decoration: InputDecoration(labelText: 'Into account', errorText: _errors['account']),
            items: [for (final a in allowed) DropdownMenuItem(value: a.id, child: Text(a.name))],
            onChanged: (v) => setState(() => _accountId = v),
          ),
        ] else if (allowed.length == 1)
          InfoRow('Into account', allowed.first.name),
        const SizedBox(height: 12),
        TextField(
          controller: _amount,
          keyboardType: const TextInputType.numberWithOptions(decimal: true),
          inputFormatters: [FilteringTextInputFormatter.allow(RegExp(r'[0-9.]'))],
          decoration: InputDecoration(labelText: 'Amount (LKR)', errorText: _errors['amount']),
        ),
        if (method != null && (method.requiresReference || method.methodType != 'cash')) ...[
          const SizedBox(height: 12),
          TextField(
            controller: _reference,
            maxLength: 100,
            decoration: InputDecoration(
              labelText: method.methodType == 'cheque' ? 'Cheque number' : 'Reference',
              errorText: _errors['reference'],
            ),
          ),
        ],
        if (method?.methodType == 'cheque')
          ListTile(
            contentPadding: EdgeInsets.zero,
            leading: const Icon(Icons.event_outlined),
            title: const Text('Cheque date'),
            subtitle: Text(_chequeDate == null ? 'Today' : businessDate(_isoDate(_chequeDate!))),
            onTap: _pickChequeDate,
          ),
        const SizedBox(height: 16),
        FilledButton(onPressed: () => _add(setup), child: const Text('Add payment')),
      ],
    );
  }
}
