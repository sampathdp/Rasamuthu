import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../customers/data/customer_repository.dart';
import '../../invoices/data/invoice_models.dart';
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

/// Balance due on the representative's own posted, unpaid or part-paid invoices.
class Outstanding {
  const Outstanding({required this.total, required this.invoiceCount});

  final Dec total;
  final int invoiceCount;
}

final outstandingProvider = FutureProvider.autoDispose<Outstanding>((ref) async {
  if (!ref.watch(sessionProvider).can(Perm.invoicesView)) throw const _Unavailable();
  final repo = ref.watch(invoiceRepositoryProvider);
  final unpaid = await repo.all(const InvoiceQuery(status: 'posted', paymentStatus: 'unpaid'));
  final partial = await repo.all(const InvoiceQuery(status: 'posted', paymentStatus: 'partial'));
  var total = Dec.zero;
  for (final inv in [...unpaid.items, ...partial.items]) {
    total = total + Dec.parse(inv.balanceDue);
  }
  return Outstanding(total: total, invoiceCount: unpaid.total + partial.total);
});

class _Unavailable implements Exception {
  const _Unavailable();

  @override
  String toString() => 'Not available for your role.';
}
