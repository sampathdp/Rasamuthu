import 'dart:async';
import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart' hide Ref;
import 'package:go_router/go_router.dart';
import 'package:ulid/ulid.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/offline/snapshot_controller.dart';
import '../../../core/providers.dart';
import '../../../core/sync/sync_client.dart';
import '../../../core/sync/sync_coordinator.dart';
import '../../../core/utils/format.dart';
import '../../../core/utils/json.dart';
import '../../../core/widgets/state_views.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../invoices/data/invoice_outbox.dart';
import '../data/customer_models.dart';
import '../data/customer_repository.dart';

/// Adds a customer, or edits one when [customerId] is given. An approved phone can add a customer
/// without a connection; editing needs one, except to correct a customer the server refused.
class CustomerFormScreen extends ConsumerWidget {
  const CustomerFormScreen({super.key, this.customerId});

  final String? customerId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final id = customerId;
    return Scaffold(
      appBar: AppBar(title: Text(id == null ? 'New customer' : 'Edit customer')),
      body: id == null
          ? const _CustomerForm()
          : ref.watch(customerProvider(id)).when(
                loading: () => const LoadingView(),
                error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(customerProvider(id))),
                data: (c) => _CustomerForm(customer: c),
              ),
    );
  }
}

class _CustomerForm extends ConsumerStatefulWidget {
  const _CustomerForm({this.customer});

  final Customer? customer;

  @override
  ConsumerState<_CustomerForm> createState() => _CustomerFormState();
}

class _CustomerFormState extends ConsumerState<_CustomerForm> {
  final _form = GlobalKey<FormState>();

  /// One key per form, so sending the same new customer again after a lost reply does not
  /// create it twice.
  final _requestId = Ulid().toString();

  /// The public id of a customer added through the outbox, chosen here so it can be billed
  /// before the server has it.
  final _newId = SyncClient.newId();

  /// Form values as they were opened, keyed by API field name.
  late final Map<String, String> _initial = {
    'name': widget.customer?.name ?? '',
    'business_name': widget.customer?.businessName ?? '',
    'phone': widget.customer?.phone ?? '',
    'email': widget.customer?.email ?? '',
    'vat_registration_number': widget.customer?.vatNumber ?? '',
    'notes': widget.customer?.notes ?? '',
    'line1': widget.customer?.primaryAddress?.line1 ?? '',
    'city': widget.customer?.primaryAddress?.city ?? '',
  };
  late final Map<String, TextEditingController> _fields = {
    for (final e in _initial.entries) e.key: TextEditingController(text: e.value),
  };

  late String? _branchId = widget.customer?.branch?.id;
  late String? _routeId = widget.customer?.salesRoute?.id;

  late bool _creditAllowed = widget.customer?.isCreditAllowed ?? false;
  late final _creditLimit = TextEditingController(text: widget.customer?.creditLimit ?? '');
  late final _creditDays = TextEditingController(text: widget.customer?.creditDays?.toString() ?? '');

  final _openingAmount = TextEditingController();
  bool _weOweCustomer = false;

  /// The signed opening balance the customer already has, once it is filled into the fields.
  double? _currentOpening;

  /// The date (YYYY-MM-DD) the opening balance is outstanding since; null means today for a new one.
  String? _openingDate;
  String? _currentOpeningDate;
  final _openingRequestId = Ulid().toString();

  /// Set once a new customer exists, so saving again after a later step failed does not add it twice.
  Customer? _created;
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    for (final c in _fields.values) {
      c.dispose();
    }
    _creditLimit.dispose();
    _creditDays.dispose();
    _openingAmount.dispose();
    super.dispose();
  }

  String _text(String key) => _fields[key]!.text.trim();

  bool _changed(String key) => _text(key) != _initial[key]!.trim();

  /// Only what changed is sent, so fields the app does not show are left as they are.
  Map<String, dynamic> _payload() {
    final customer = widget.customer;
    final body = <String, dynamic>{
      for (final key in const ['name', 'business_name', 'phone', 'email', 'vat_registration_number', 'notes'])
        if (customer == null ? _text(key).isNotEmpty : _changed(key)) key: _text(key).isEmpty ? null : _text(key),
      if (_branchId != customer?.branch?.id) 'branch_id': _branchId,
      if (_routeId != customer?.salesRoute?.id) 'sales_route_id': _routeId,
    };
    if (_changed('line1') || _changed('city')) body['addresses'] = _addresses();
    return body;
  }

  /// The server replaces the whole address list, so every other address is sent back unchanged.
  List<Map<String, dynamic>> _addresses() {
    final all = widget.customer?.addresses ?? const <CustomerAddress>[];
    final primary = widget.customer?.primaryAddress;
    Map<String, dynamic> json(CustomerAddress a) => {
          'address_type': a.type ?? 'billing',
          'line1': a.line1,
          'line2': a.line2,
          'city': a.city,
          'district': a.district,
          'province': a.province,
          'postal_code': a.postalCode,
          'is_default': a.isDefault,
        };
    final line1 = _text('line1');
    final city = _text('city').isEmpty ? null : _text('city');
    return [
      for (final a in all)
        if (!identical(a, primary))
          json(a)
        else if (line1.isNotEmpty)
          {...json(a), 'line1': line1, 'city': city},
      if (primary == null && line1.isNotEmpty) {'address_type': 'billing', 'line1': line1, 'city': city, 'is_default': true},
    ];
  }

  bool get _creditChanged {
    final c = widget.customer;
    if (!ref.read(sessionProvider).can('master_data.customers.manage_credit')) return false;
    if (_creditAllowed != (c?.isCreditAllowed ?? false)) return true;
    return _creditAllowed &&
        (_creditLimit.text.trim() != (c?.creditLimit ?? '') || _creditDays.text.trim() != (c?.creditDays?.toString() ?? ''));
  }

  /// The signed opening balance to send, or null when there is nothing to change. Zero is sent
  /// only to cancel an existing balance.
  String? get _opening {
    final amount = double.tryParse(_openingAmount.text.trim());
    if (amount == null || amount < 0) return null;
    final signed = _weOweCustomer && amount > 0 ? -amount : amount;
    if (signed == (_currentOpening ?? 0) && (signed == 0 || !_openingDateChanged)) return null;
    return signed.toStringAsFixed(2);
  }

  bool get _openingDateChanged => _openingDate != _currentOpeningDate;

  Future<void> _pickOpeningDate() async {
    final today = DateTime.parse(todayColombo());
    final current = DateTime.tryParse(_openingDate ?? '') ?? today;
    final picked = await showDatePicker(
      context: context,
      initialDate: current.isAfter(today) ? today : current,
      firstDate: DateTime(2000),
      lastDate: today,
    );
    if (picked != null && mounted) setState(() => _openingDate = picked.toIso8601String().substring(0, 10));
  }

  /// Everything entered, for a customer the server does not have yet. [refused] is the entry
  /// being corrected.
  Map<String, dynamic> _outboxPayload(String id, OutboxEntry? refused) {
    final session = ref.read(sessionProvider);
    final line1 = _text('line1');
    final amount = double.tryParse(_openingAmount.text.trim()) ?? 0;
    // While the refused opening balance is not on screen, it was not changed either.
    final kept = refused == null || _currentOpening != null || amount != 0 ? null : asMap(asMap(jsonDecode(refused.payloadJson))?['opening_balance']);
    final opening = amount == 0
        ? kept
        : {'amount': (_weOweCustomer ? -amount : amount).toStringAsFixed(2), 'date': _openingDate ?? todayColombo()};
    return {
      'id': id,
      for (final key in const ['name', 'business_name', 'phone', 'email', 'vat_registration_number', 'notes'])
        if (_text(key).isNotEmpty) key: _text(key),
      'branch_id': _branchId,
      'sales_route_id': ?_routeId,
      if (line1.isNotEmpty)
        'addresses': [
          {'address_type': 'billing', 'line1': line1, 'city': _text('city').isEmpty ? null : _text('city'), 'is_default': true},
        ],
      if (_creditAllowed && session.can('master_data.customers.manage_credit'))
        'credit': {
          'credit_limit': double.parse(_creditLimit.text.trim()).toStringAsFixed(2),
          'credit_days': int.parse(_creditDays.text.trim()),
        },
      if (session.can('master_data.customers.manage_opening_balance')) 'opening_balance': ?opening,
    };
  }

  /// [payload] in the shape of the server's customer, for the lists and invoices on this phone.
  Map<String, dynamic> _savedCopy(Map<String, dynamic> payload) {
    Map<String, dynamic>? named(List<Ref>? options, Ref? current, String? id) =>
        [...?options, ?current].where((r) => r.id == id).firstOrNull?.toJson();
    final credit = asMap(payload['credit']);
    return {
      ...payload,
      // The server assigns the real code.
      'code': 'NEW',
      'status': 'active',
      'unsent': true,
      'branch': named(ref.read(customerBranchesProvider).valueOrNull, widget.customer?.branch, _branchId),
      'sales_route': named(ref.read(customerRoutesProvider).valueOrNull, widget.customer?.salesRoute, _routeId),
      'credit': {'is_credit_allowed': credit != null, 'credit_limit': credit?['credit_limit'] ?? '0.00', 'credit_days': credit?['credit_days'] ?? 0},
    };
  }

  /// Saves the customer on the phone and sends it when there is a connection. A customer the
  /// server refused keeps its id, so the documents already made for it still fit.
  Future<void> _saveToOutbox(OutboxEntry? refused) async {
    if (refused != null && refused.status != OutboxStatus.rejected) {
      setState(() => _error = 'This customer is still being sent. It can be changed once the server has it.');
      return;
    }
    if (_branchId == null) {
      setState(() => _error = 'Choose a branch.');
      return;
    }
    final outbox = ref.read(customerOutboxProvider);
    final store = ref.read(snapshotStoreProvider);
    final sync = ref.read(syncCoordinatorProvider.notifier);
    final id = refused?.serverId ?? _newId;
    final payload = _outboxPayload(id, refused);
    final copy = _savedCopy(payload);
    final entry = await outbox.enqueue(payload: payload, summary: {'customer_name': payload['name'], 'customer': copy}, serverId: id);
    if (refused != null) await outbox.discardRejected(refused.clientTransactionId);
    // With no network the customer simply stays saved; the coordinator sends it later.
    final outcome = !mounted || ref.read(syncCoordinatorProvider).offline
        ? SubmitOutcome(entry: entry)
        : await outbox.send(entry.clientTransactionId);
    if (outcome.rejected && refused == null) {
      // Nothing was recorded: drop the entry so the corrected customer is sent fresh.
      await outbox.discardRejected(entry.clientTransactionId);
    } else if (!outcome.confirmed) {
      await store.putCustomer(copy, opening: openingAmountOf(entry), previousOpening: refused == null ? null : openingAmountOf(refused));
    }
    if (!mounted) return;
    ref.read(customerRevisionProvider.notifier).state++;
    if (outcome.rejected) {
      setState(() => _error = friendlyMessageFor(outcome.entry.errorCode, outcome.entry.errorMessage ?? 'The customer was not accepted.'));
      return;
    }
    if (outcome.confirmed) {
      unawaited(ref.read(snapshotControllerProvider.notifier).refresh(force: true));
      // The documents that waited for the corrected customer.
      if (refused != null) unawaited(sync.syncNow());
    }
    _finish(id, outcome.confirmed ? '${payload['name']} saved' : 'Saved on this phone. It will be sent when the connection is back.');
  }

  void _finish(String id, String message) {
    ref.invalidate(customerProvider(id));
    ref.invalidate(customerSummaryProvider(id));
    ref.invalidate(customerCreditProvider(id));
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(message)));
    if (widget.customer == null) {
      context.pushReplacement('/customers/$id');
    } else {
      context.pop();
    }
  }

  Future<void> _submit() async {
    if (_busy || !(_form.currentState?.validate() ?? false)) return;
    FocusScope.of(context).unfocus();
    final customer = widget.customer;
    final session = ref.read(sessionProvider);
    if (customer == null ? session.deviceActive && session.can(Perm.mobileSync) : customer.unsent) {
      setState(() {
        _busy = true;
        _error = null;
      });
      try {
        final refused = customer == null ? null : await ref.read(customerOutboxProvider).unconfirmedCustomer(customer.id);
        if (!mounted) return;
        if (customer == null || refused != null) {
          await _saveToOutbox(refused);
          return;
        }
        // The server has it meanwhile: this is an ordinary edit.
      } catch (e) {
        if (mounted) setState(() => _error = 'Could not save the customer: $e');
        return;
      } finally {
        if (mounted) setState(() => _busy = false);
      }
    }
    final body = _payload();
    final creditChanged = _creditChanged;
    final opening = _opening;
    if (customer != null && body.isEmpty && !creditChanged && opening == null) {
      context.pop();
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final repo = ref.read(customerRepositoryProvider);
      final existing = customer ?? _created;
      final saved = existing == null
          ? await repo.create(body, requestId: _requestId)
          : body.isEmpty
              ? existing
              : await repo.update(existing.id, body);
      if (customer == null) _created = saved;
      if (creditChanged) {
        await repo.updateCredit(saved.id,
            allowed: _creditAllowed,
            limit: _creditAllowed ? _creditLimit.text.trim() : null,
            days: _creditAllowed ? int.tryParse(_creditDays.text.trim()) : null);
      }
      // Last, because it may be possible to post it only once.
      if (opening != null) {
        await repo.postOpeningBalance(saved.id, opening, date: _openingDateChanged ? _openingDate : null, requestId: _openingRequestId);
      }
      if (!mounted) return;
      ref.read(customerRevisionProvider.notifier).state++;
      // So the customer can be billed offline without waiting for tomorrow's download.
      unawaited(ref.read(snapshotControllerProvider.notifier).refresh(force: true));
      _finish(saved.id, '${saved.name} saved');
    } on ApiException catch (e) {
      if (mounted) {
        setState(() => _error = e.code == 'VALIDATION_FAILED' && e.validationMessages.isNotEmpty ? e.validationMessages.join('\n') : e.userMessage);
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Widget _field(
    String key,
    String label, {
    int maxLength = 200,
    int maxLines = 1,
    TextInputType? keyboard,
    TextCapitalization capitalization = TextCapitalization.none,
    String? Function(String)? validator,
  }) =>
      Padding(
        padding: const EdgeInsets.only(bottom: 14),
        child: TextFormField(
          key: Key('customer-$key-field'),
          controller: _fields[key],
          maxLength: maxLength,
          maxLines: maxLines,
          keyboardType: keyboard,
          textCapitalization: capitalization,
          textInputAction: maxLines == 1 ? TextInputAction.next : null,
          decoration: InputDecoration(labelText: label, counterText: ''),
          validator: validator == null ? null : (v) => validator((v ?? '').trim()),
        ),
      );

  Widget _branchField() {
    final branches = ref.watch(customerBranchesProvider);
    return branches.when(
      loading: () => const Padding(padding: EdgeInsets.only(bottom: 14), child: LinearProgressIndicator()),
      error: (e, _) => ErrorView(error: e, compact: true, onRetry: () => ref.invalidate(customerBranchesProvider)),
      data: (items) {
        // The customer's own branch stays selectable even when it is no longer active.
        final current = widget.customer?.branch;
        final options = <Ref>[...items, if (current != null && !items.any((b) => b.id == current.id)) current];
        if (_branchId == null && options.length == 1) _branchId = options.single.id;
        return Padding(
          padding: const EdgeInsets.only(bottom: 14),
          child: DropdownButtonFormField<String>(
            key: const Key('customer-branch-field'),
            initialValue: _branchId,
            isExpanded: true,
            decoration: const InputDecoration(labelText: 'Branch *'),
            items: [for (final b in options) DropdownMenuItem(value: b.id, child: Text(b.name ?? b.label))],
            onChanged: (v) => _branchId = v,
            validator: (v) => v == null && widget.customer == null ? 'Choose a branch' : null,
          ),
        );
      },
    );
  }

  Widget _routeField() => ref.watch(customerRoutesProvider).when(
        loading: () => const Padding(padding: EdgeInsets.only(bottom: 14), child: LinearProgressIndicator()),
        error: (e, _) => ErrorView(error: e, compact: true, onRetry: () => ref.invalidate(customerRoutesProvider)),
        data: (items) {
          // The customer's own route stays selectable even when it is no longer active.
          final current = widget.customer?.salesRoute;
          final options = <Ref>[...items, if (current != null && !items.any((r) => r.id == current.id)) current];
          return Padding(
            padding: const EdgeInsets.only(bottom: 14),
            child: DropdownButtonFormField<String?>(
              key: const Key('customer-route-field'),
              initialValue: _routeId,
              isExpanded: true,
              decoration: const InputDecoration(labelText: 'Route'),
              items: [
                const DropdownMenuItem(value: null, child: Text('Not assigned')),
                for (final r in options) DropdownMenuItem(value: r.id, child: Text(r.name ?? r.label)),
              ],
              onChanged: (v) => _routeId = v,
            ),
          );
        },
      );

  Widget _numberField(TextEditingController controller, String key, String label, {bool whole = false, String? Function(String)? validator}) =>
      Padding(
        padding: const EdgeInsets.only(bottom: 14),
        child: TextFormField(
          key: Key(key),
          controller: controller,
          keyboardType: TextInputType.numberWithOptions(decimal: !whole),
          decoration: InputDecoration(labelText: label),
          validator: validator == null ? null : (v) => validator((v ?? '').trim()),
        ),
      );

  List<Widget> _creditFields() => [
        Padding(
          padding: const EdgeInsets.only(bottom: 14),
          child: SegmentedButton<bool>(
            key: const Key('customer-type-field'),
            segments: const [
              ButtonSegment(value: false, label: Text('Cash customer'), icon: Icon(Icons.payments_outlined)),
              ButtonSegment(value: true, label: Text('Credit customer'), icon: Icon(Icons.schedule_rounded)),
            ],
            selected: {_creditAllowed},
            onSelectionChanged: (v) => setState(() => _creditAllowed = v.single),
          ),
        ),
        if (_creditAllowed) ...[
          _numberField(_creditLimit, 'customer-credit-limit-field', 'Credit limit (LKR) *',
              validator: (v) => (double.tryParse(v) ?? -1) < 0 ? 'Enter a credit limit (0 or more)' : null),
          _numberField(_creditDays, 'customer-credit-days-field', 'Credit days *',
              whole: true, validator: (v) => (int.tryParse(v) ?? -1) < 0 ? 'Enter whole days (0 or more)' : null),
        ],
      ];

  List<Widget> _openingFields() {
    final id = widget.customer?.id;
    var editing = false;
    // On edit the fields appear only after the server has said what the opening balance is.
    if (id != null) {
      final summary = ref.watch(customerSummaryProvider(id)).valueOrNull;
      if (summary == null) return const [];
      final existing = summary.openingBalance;
      if (existing != null) {
        if (!summary.openingBalanceEditable) {
          return [Padding(padding: const EdgeInsets.only(bottom: 14), child: Text('Opening balance: ${money(existing)} · ${businessDate(summary.openingDate)}'))];
        }
        editing = true;
        // Filled in once, so a later refresh does not overwrite what is being typed.
        if (_currentOpening == null) {
          final value = double.tryParse(existing) ?? 0;
          _currentOpening = value;
          _openingDate = _currentOpeningDate = summary.openingDate;
          _weOweCustomer = value < 0;
          _openingAmount.text = value.abs().toStringAsFixed(2);
        }
      }
    }
    return [
      _numberField(_openingAmount, 'customer-opening-field', editing ? 'Opening balance (LKR)' : 'Opening balance (LKR, optional)',
          validator: (v) => v.isNotEmpty && (double.tryParse(v) ?? -1) < 0 ? 'Enter the amount without a minus sign' : null),
      Padding(
        padding: const EdgeInsets.only(bottom: 14),
        child: InkWell(
          key: const Key('customer-opening-date-field'),
          onTap: _busy ? null : _pickOpeningDate,
          child: InputDecorator(
            decoration: const InputDecoration(
              labelText: 'Opening balance date',
              helperText: 'Choose a past date for an old outstanding balance',
              suffixIcon: Icon(Icons.calendar_today_rounded),
            ),
            child: Text(businessDate(_openingDate ?? todayColombo())),
          ),
        ),
      ),
      SwitchListTile(
        key: const Key('customer-opening-credit-switch'),
        contentPadding: EdgeInsets.zero,
        title: const Text('We owe the customer this amount'),
        value: _weOweCustomer,
        onChanged: (v) => setState(() => _weOweCustomer = v),
      ),
    ];
  }

  @override
  Widget build(BuildContext context) => Form(
        key: _form,
        child: SingleChildScrollView(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 32),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            if (_error != null) ...[Notice(tone: NoticeTone.danger, message: _error!), const SizedBox(height: 14)],
            _field('name', 'Customer name *', capitalization: TextCapitalization.words, validator: (v) => v.isEmpty ? 'Enter the customer name' : null),
            _field('business_name', 'Business name', capitalization: TextCapitalization.words),
            _branchField(),
            _routeField(),
            if (ref.watch(sessionProvider).can('master_data.customers.manage_credit')) ..._creditFields(),
            if (ref.watch(sessionProvider).can('master_data.customers.manage_opening_balance')) ..._openingFields(),
            _field('phone', 'Phone', maxLength: 30, keyboard: TextInputType.phone),
            _field('email', 'Email', maxLength: 150, keyboard: TextInputType.emailAddress,
                validator: (v) => v.isEmpty || RegExp(r'^[^@\s]+@[^@\s]+$').hasMatch(v) ? null : 'Enter a valid email address'),
            _field('line1', 'Address', capitalization: TextCapitalization.words,
                validator: (v) => v.isEmpty && _text('city').isNotEmpty ? 'Enter the address for this city' : null),
            _field('city', 'City', maxLength: 100, capitalization: TextCapitalization.words),
            _field('vat_registration_number', 'VAT registration number', maxLength: 50),
            _field('notes', 'Notes', maxLength: 2000, maxLines: 3, capitalization: TextCapitalization.sentences),
            FilledButton.icon(
              key: const Key('customer-save-button'),
              onPressed: _busy ? null : _submit,
              icon: _busy
                  ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                  : const Icon(Icons.check_rounded),
              label: const Text('Save customer'),
            ),
          ]),
        ),
      );
}
