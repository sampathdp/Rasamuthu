import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/state_views.dart';
import '../../customers/data/customer_models.dart';
import '../../products/data/product_models.dart';
import '../../products/data/product_repository.dart';
import '../data/invoice_outbox.dart';

class _Line {
  _Line(this.product);

  final Product product;
  final quantity = TextEditingController();
  final price = TextEditingController();
  String condition = 'expired';

  void dispose() {
    quantity.dispose();
    price.dispose();
  }
}

/// A return for goods with no invoice in the system (sold before it went live). Saved on the
/// phone first and sent through mobile sync (`sales_return`), like a return against an invoice.
class UnlinkedReturnScreen extends ConsumerStatefulWidget {
  const UnlinkedReturnScreen({super.key, this.initialCustomer});

  final Customer? initialCustomer;

  @override
  ConsumerState<UnlinkedReturnScreen> createState() => _UnlinkedReturnScreenState();
}

class _UnlinkedReturnScreenState extends ConsumerState<UnlinkedReturnScreen> {
  static const _conditions = {'expired': 'Expired', 'damaged': 'Damaged', 'sellable': 'Resaleable'};

  late Customer? _customer = widget.initialCustomer;
  String? _warehouseId;
  final List<_Line> _lines = [];
  final _reason = TextEditingController();
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    for (final l in _lines) {
      l.dispose();
    }
    _reason.dispose();
    super.dispose();
  }

  Future<void> _pickCustomer() async {
    final c = await context.push<Customer>('/pick/customer');
    if (c != null && mounted) setState(() => _customer = c);
  }

  Future<void> _addProduct() async {
    final p = await context.push<Product>('/pick/product');
    if (p != null && mounted) setState(() => _lines.add(_Line(p)));
  }

  Future<void> _submit(String? warehouseId) async {
    final customer = _customer;
    if (customer == null || warehouseId == null || _lines.isEmpty) {
      setState(() => _error = 'Select the customer, the warehouse and at least one product.');
      return;
    }
    final items = <Map<String, dynamic>>[];
    for (final l in _lines) {
      final q = Dec.tryParse(l.quantity.text.trim());
      if (q == null || q.compareTo(Dec.zero) <= 0) {
        setState(() => _error = 'Enter a valid quantity for ${l.product.name}.');
        return;
      }
      final priceText = l.price.text.trim();
      final price = priceText.isEmpty ? null : Dec.tryParse(priceText);
      if (priceText.isNotEmpty && (price == null || price.compareTo(Dec.zero) <= 0)) {
        setState(() => _error = 'Enter a valid price for ${l.product.name}, or leave it empty.');
        return;
      }
      items.add({
        'product_id': l.product.id,
        'unit_code': l.product.invoiceUnit?.code,
        'quantity': q.toFixed(4),
        if (price != null) 'unit_price': price.toFixed(4),
        'stock_condition': l.condition,
      });
    }

    setState(() {
      _busy = true;
      _error = null;
    });
    final outbox = ref.read(returnOutboxProvider);
    try {
      final entry = await outbox.enqueue(
        payload: {
          'customer': customer.id,
          'warehouse_id': warehouseId,
          'return_date': todayColombo(),
          if (_reason.text.trim().isNotEmpty) 'reason': _reason.text.trim(),
          'items': items,
        },
        summary: {'customer_name': customer.name, 'item_count': items.length},
      );
      final outcome = await outbox.send(entry.clientTransactionId);
      ref.invalidate(unconfirmedReturnsProvider);
      if (!mounted) return;
      if (outcome.rejected) {
        // Nothing was recorded: drop the entry so the corrected return is sent fresh.
        await outbox.discardRejected(entry.clientTransactionId);
        ref.invalidate(unconfirmedReturnsProvider);
        setState(() => _error = friendlyMessageFor(outcome.entry.errorCode, outcome.entry.errorMessage ?? 'The return was not accepted.'));
        return;
      }
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(
        content: Text(outcome.confirmed
            ? 'Return ${outcome.entry.serverReference ?? ''} recorded.'
            : 'Saved on this phone. It will be sent when the connection is back.'),
      ));
      context.pop(true);
    } catch (e) {
      if (mounted) setState(() => _error = e is ApiException ? e.userMessage : e.toString());
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final warehouses = ref.watch(sellableWarehousesProvider);
    final list = warehouses.valueOrNull ?? const <Warehouse>[];
    // A representative has their own stock only: use it without asking.
    final warehouseId = _warehouseId ?? (list.length == 1 ? list.first.id : null);
    return Scaffold(
      appBar: AppBar(title: const Text('Return without invoice')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
        children: [
          const Text(
            'For goods sold before this system. The value is credited to the customer. Resaleable goods go back into stock; expired or damaged goods go to the Returns & Damages store.',
            style: TextStyle(color: AppColors.fgMuted, fontSize: 13),
          ),
          const SizedBox(height: 12),
          OutlinedButton.icon(
            onPressed: _busy ? null : _pickCustomer,
            icon: const Icon(Icons.storefront_rounded),
            label: Text(_customer?.name ?? 'Select customer'),
          ),
          const SizedBox(height: 8),
          warehouses.when(
            loading: () => const LinearProgressIndicator(),
            error: (e, _) => ErrorView(error: e, compact: true, onRetry: () => ref.invalidate(sellableWarehousesProvider)),
            data: (items) => DropdownButtonFormField<String>(
              key: ValueKey(warehouseId),
              initialValue: warehouseId,
              isExpanded: true,
              decoration: const InputDecoration(labelText: 'Return into warehouse'),
              items: [for (final w in items) DropdownMenuItem(value: w.id, child: Text(w.name, overflow: TextOverflow.ellipsis))],
              onChanged: _busy ? null : (id) => setState(() => _warehouseId = id),
            ),
          ),
          const SizedBox(height: 12),
          for (final l in _lines)
            Card(
              key: ObjectKey(l),
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Row(children: [
                    Expanded(child: Text(l.product.name, style: const TextStyle(fontWeight: FontWeight.w600))),
                    IconButton(
                      tooltip: 'Remove',
                      onPressed: _busy
                          ? null
                          : () {
                              setState(() => _lines.remove(l));
                              WidgetsBinding.instance.addPostFrameCallback((_) => l.dispose());
                            },
                      icon: const Icon(Icons.delete_outline_rounded, color: AppColors.danger),
                    ),
                  ]),
                  Text('${l.product.code} · ${l.product.invoiceUnit?.code ?? ''}', style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5)),
                  const SizedBox(height: 8),
                  Row(children: [
                    Expanded(
                      child: TextField(
                        controller: l.quantity,
                        enabled: !_busy,
                        keyboardType: const TextInputType.numberWithOptions(decimal: true),
                        decoration: const InputDecoration(labelText: 'Returned qty', isDense: true),
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: DropdownButtonFormField<String>(
                        initialValue: l.condition,
                        decoration: const InputDecoration(labelText: 'Condition', isDense: true),
                        items: [for (final e in _conditions.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
                        onChanged: _busy ? null : (v) => setState(() => l.condition = v ?? 'expired'),
                      ),
                    ),
                  ]),
                  const SizedBox(height: 8),
                  TextField(
                    controller: l.price,
                    enabled: !_busy,
                    keyboardType: const TextInputType.numberWithOptions(decimal: true),
                    decoration: const InputDecoration(labelText: 'Credit price (empty = current price)', prefixText: 'LKR ', isDense: true),
                  ),
                ]),
              ),
            ),
          OutlinedButton.icon(
            onPressed: _busy ? null : _addProduct,
            icon: const Icon(Icons.add_rounded),
            label: const Text('Add product'),
          ),
          const SizedBox(height: 8),
          TextField(
            controller: _reason,
            enabled: !_busy,
            maxLength: 500,
            decoration: const InputDecoration(labelText: 'Reason (optional)'),
          ),
          if (_error != null) Padding(padding: const EdgeInsets.only(top: 8), child: Text(_error!, style: const TextStyle(color: AppColors.danger))),
          const SizedBox(height: 12),
          FilledButton.icon(
            onPressed: _busy ? null : () => _submit(warehouseId),
            icon: _busy ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2)) : const Icon(Icons.assignment_return_rounded),
            label: const Text('Record return'),
          ),
        ],
      ),
    );
  }
}
