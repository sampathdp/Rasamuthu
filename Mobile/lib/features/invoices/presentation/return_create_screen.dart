import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../../core/widgets/state_views.dart';
import '../data/invoice_models.dart';
import '../data/invoice_outbox.dart';
import '../data/invoice_repository.dart';

/// Records goods a customer gave back against a posted invoice. The return is saved on the
/// phone first and sent through mobile sync (`sales_return`), so a lost connection never loses
/// it and a retry never posts it twice. The server prices and credits it from the invoice.
class ReturnCreateScreen extends ConsumerStatefulWidget {
  const ReturnCreateScreen({super.key, required this.invoiceId});

  final String invoiceId;

  @override
  ConsumerState<ReturnCreateScreen> createState() => _ReturnCreateScreenState();
}

class _ReturnCreateScreenState extends ConsumerState<ReturnCreateScreen> {
  static const _conditions = {'expired': 'Expired', 'damaged': 'Damaged', 'sellable': 'Resaleable'};

  final Map<int, TextEditingController> _quantities = {};
  final Map<int, String> _condition = {};
  final _reason = TextEditingController();
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    for (final c in _quantities.values) {
      c.dispose();
    }
    _reason.dispose();
    super.dispose();
  }

  TextEditingController _controller(int line) => _quantities.putIfAbsent(line, TextEditingController.new);

  Future<void> _submit(SalesInvoice invoice) async {
    final items = <Map<String, dynamic>>[];
    var estimate = Dec.zero;
    for (final l in invoice.items) {
      final text = _controller(l.lineNumber).text.trim();
      if (text.isEmpty) continue;
      final q = Dec.tryParse(text);
      final invoiced = Dec.parse(l.quantity);
      if (q == null || q.compareTo(Dec.zero) <= 0) {
        setState(() => _error = 'Enter a valid quantity for ${l.productName ?? l.productCode}.');
        return;
      }
      if (q.compareTo(invoiced) > 0) {
        setState(() => _error = '${l.productName ?? l.productCode}: only ${quantity(l.quantity)} was invoiced.');
        return;
      }
      items.add({'line_number': l.lineNumber, 'quantity': q.toFixed(4), 'stock_condition': _condition[l.lineNumber] ?? 'expired'});
      // Display only: the server computes the credit from the invoice line.
      estimate = estimate + (Dec.tryParse((double.parse(l.lineTotal ?? "0") * double.parse(q.toFixed(4)) / double.parse(invoiced.toFixed(4))).toStringAsFixed(2)) ?? Dec.zero);
    }
    if (items.isEmpty) {
      setState(() => _error = 'Enter the returned quantity for at least one item.');
      return;
    }

    setState(() {
      _busy = true;
      _error = null;
    });
    final outbox = ref.read(returnOutboxProvider);
    try {
      final entry = await outbox.enqueue(
        payload: {
          'invoice': invoice.id,
          'return_date': todayColombo(),
          if (_reason.text.trim().isNotEmpty) 'reason': _reason.text.trim(),
          'items': items,
        },
        summary: {'customer_name': invoice.customer?.name ?? 'Customer', 'invoice_number': invoice.invoiceNumber, 'item_count': items.length},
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
      ref.invalidate(invoiceProvider(invoice.id));
      final messenger = ScaffoldMessenger.of(context);
      messenger.showSnackBar(SnackBar(
        content: Text(outcome.confirmed
            ? 'Return ${outcome.entry.serverReference ?? ''} recorded: ${moneyDec(estimate)}'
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
    final invoice = ref.watch(invoiceProvider(widget.invoiceId));
    return Scaffold(
      appBar: AppBar(title: const Text('Return goods')),
      body: invoice.when(
        loading: () => const LoadingView(),
        error: (e, _) => ErrorView(error: e, onRetry: () => ref.invalidate(invoiceProvider(widget.invoiceId))),
        data: (inv) => ListView(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
          children: [
            Text(inv.invoiceNumber, style: Theme.of(context).textTheme.titleMedium),
            Text(inv.customer?.label ?? '', style: const TextStyle(color: AppColors.fgMuted)),
            const SizedBox(height: 12),
            const Text('Enter the quantity the customer returned. Resaleable goods go back into your stock; expired or damaged goods go to the Returns & Damages store.',
                style: TextStyle(color: AppColors.fgMuted, fontSize: 13)),
            const SizedBox(height: 12),
            for (final l in inv.items)
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(l.productName ?? l.productCode ?? 'Item', style: const TextStyle(fontWeight: FontWeight.w600)),
                    Text('${l.productCode ?? ''} · invoiced ${quantity(l.quantity)}', style: const TextStyle(color: AppColors.fgMuted, fontSize: 12.5)),
                    const SizedBox(height: 8),
                    Row(children: [
                      Expanded(
                        child: TextField(
                          controller: _controller(l.lineNumber),
                          enabled: !_busy,
                          keyboardType: const TextInputType.numberWithOptions(decimal: true),
                          decoration: const InputDecoration(labelText: 'Returned qty', isDense: true),
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: DropdownButtonFormField<String>(
                          initialValue: _condition[l.lineNumber] ?? 'expired',
                          decoration: const InputDecoration(labelText: 'Condition', isDense: true),
                          items: [for (final e in _conditions.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
                          onChanged: _busy ? null : (v) => setState(() => _condition[l.lineNumber] = v ?? 'expired'),
                        ),
                      ),
                    ]),
                  ]),
                ),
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
              onPressed: _busy ? null : () => _submit(inv),
              icon: _busy ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2)) : const Icon(Icons.assignment_return_rounded),
              label: const Text('Record return'),
            ),
          ],
        ),
      ),
    );
  }
}
