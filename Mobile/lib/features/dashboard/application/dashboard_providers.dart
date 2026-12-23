import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../customers/data/customer_models.dart';
import '../../customers/data/customer_repository.dart';
import '../../invoices/data/invoice_models.dart';
import '../../invoices/data/invoice_outbox.dart';
import '../../invoices/data/invoice_repository.dart';

/// Today's figures, built only from server responses.
class TodaySales {
  const TodaySales({required this.invoiceCount, required this.postedTotal, required this.recent});

  /// `meta.total` of today's invoices.
  final int invoiceCount;

  /// Sum of `grand_total` of today's **posted** invoices returned by the server.
  final Dec postedTotal;
  final List<SalesInvoice> recent;
}

final todaySalesProvider = FutureProvider.autoDispose<TodaySales>((ref) async {
  final session = ref.watch(sessionProvider);
  if (!session.can(Perm.invoicesView)) throw const _Unavailable();
  ref.watch(documentsRevisionProvider);
  final today = todayColombo();
  final result = await ref.watch(invoiceRepositoryProvider).all(InvoiceQuery(dateFrom: today, dateTo: today));
  var total = Dec.zero;
  for (final inv in result.items.where((i) => i.status == 'posted')) {
    total = total + Dec.parse(inv.grandTotal);
  }
  return TodaySales(invoiceCount: result.total, postedTotal: total, recent: result.items.take(5).toList());
});

final assignedCustomerCountProvider = FutureProvider.autoDispose<int>((ref) async {
  if (!ref.watch(sessionProvider).can(Perm.customersView)) throw const _Unavailable();
  return ref.watch(customerRepositoryProvider).count();
});

/// The ledger balance of the user's customers: invoices and opening balances less collections
/// and returns. Loads again after a document is confirmed or a customer is saved.
final outstandingProvider = FutureProvider.autoDispose<OutstandingSummary>((ref) async {
  if (!ref.watch(sessionProvider).can(Perm.customersView)) throw const _Unavailable();
  ref.watch(documentsRevisionProvider);
  ref.watch(customerRevisionProvider);
  return ref.watch(customerRepositoryProvider).outstandingSummary();
});

class _Unavailable implements Exception {
  const _Unavailable();

  @override
  String toString() => 'Not available for your role.';
}
