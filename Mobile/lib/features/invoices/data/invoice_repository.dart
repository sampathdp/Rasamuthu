import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/paginated.dart';
import '../../../core/providers.dart';
import '../../../core/utils/json.dart';
import 'invoice_models.dart';

/// Read access to sales invoices. Representatives only see invoices of their own
/// representative (enforced by the backend list endpoint).
class InvoiceRepository {
  InvoiceRepository(this._api);

  final ApiClient _api;

  Future<Paginated<SalesInvoice>> list({
    int page = 1,
    int perPage = 25,
    String search = '',
    InvoiceQuery query = const InvoiceQuery(),
  }) =>
      _api.getPage('sales/invoices', SalesInvoice.fromJson, query: {
        'page': page,
        'per_page': perPage,
        'search': search,
        'sort': '-invoice_date',
        ...query.toQuery(),
      });

  Future<SalesInvoice> get(String id) async =>
      SalesInvoice.fromJson(asMap(await _api.getData('sales/invoices/$id')) ?? const {});

  /// Finds one of the representative's invoices by its exact invoice number. Used when the
  /// sync acknowledgement carries only the number (a `duplicate` answer has no server id).
  Future<SalesInvoice?> findByNumber(String invoiceNumber) async {
    final page = await list(perPage: 10, search: invoiceNumber);
    return page.items.where((i) => i.invoiceNumber == invoiceNumber).firstOrNull;
  }

  /// Every page of a filtered list (bounded), for dashboard figures and outstanding lists.
  Future<({List<SalesInvoice> items, int total})> all(InvoiceQuery query, {int maxPages = 10}) async {
    final items = <SalesInvoice>[];
    var page = 1;
    var total = 0;
    while (true) {
      final result = await list(page: page, perPage: 100, query: query);
      items.addAll(result.items);
      total = result.total;
      if (!result.hasMore || page >= maxPages) break;
      page++;
    }
    return (items: items, total: total);
  }
}

final invoiceRepositoryProvider = Provider<InvoiceRepository>((ref) => InvoiceRepository(ref.watch(apiClientProvider)));

final invoiceProvider =
    FutureProvider.autoDispose.family<SalesInvoice, String>((ref, id) => ref.watch(invoiceRepositoryProvider).get(id));

final invoiceByNumberProvider = FutureProvider.autoDispose
    .family<SalesInvoice?, String>((ref, number) => ref.watch(invoiceRepositoryProvider).findByNumber(number));

/// Outstanding (posted, unpaid or partly paid) invoices of one customer.
final customerOutstandingInvoicesProvider =
    FutureProvider.autoDispose.family<List<SalesInvoice>, String>((ref, customerId) async {
  final repo = ref.watch(invoiceRepositoryProvider);
  final unpaid = await repo.all(InvoiceQuery(customerId: customerId, status: 'posted', paymentStatus: 'unpaid'), maxPages: 3);
  final partial = await repo.all(InvoiceQuery(customerId: customerId, status: 'posted', paymentStatus: 'partial'), maxPages: 3);
  final list = [...unpaid.items, ...partial.items];
  list.sort((a, b) => (a.dueDate ?? '').compareTo(b.dueDate ?? ''));
  return list;
});

/// The latest invoices of one customer.
final customerRecentInvoicesProvider =
    FutureProvider.autoDispose.family<List<SalesInvoice>, String>((ref, customerId) async {
  final page = await ref.watch(invoiceRepositoryProvider).list(perPage: 10, query: InvoiceQuery(customerId: customerId));
  return page.items;
});
