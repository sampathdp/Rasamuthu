import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart' hide Ref;
import 'package:go_router/go_router.dart';
import 'package:ulid/ulid.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/offline/snapshot_controller.dart';
import '../../../core/utils/json.dart';
import '../../../core/widgets/state_views.dart';
import '../data/customer_models.dart';
import '../data/customer_repository.dart';

/// Adds a customer, or edits one when [customerId] is given. Needs a connection.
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
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    for (final c in _fields.values) {
      c.dispose();
    }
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

  Future<void> _submit() async {
    if (_busy || !(_form.currentState?.validate() ?? false)) return;
    FocusScope.of(context).unfocus();
    final customer = widget.customer;
    final body = _payload();
    if (customer != null && body.isEmpty) {
      context.pop();
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final repo = ref.read(customerRepositoryProvider);
      final saved = customer == null ? await repo.create(body, requestId: _requestId) : await repo.update(customer.id, body);
      if (!mounted) return;
      ref.invalidate(customerProvider(saved.id));
      ref.read(customerRevisionProvider.notifier).state++;
      // So the customer can be billed offline without waiting for tomorrow's download.
      unawaited(ref.read(snapshotControllerProvider.notifier).refresh(force: true));
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('${saved.name} saved')));
      if (customer == null) {
        context.pushReplacement('/customers/${saved.id}');
      } else {
        context.pop();
      }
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
