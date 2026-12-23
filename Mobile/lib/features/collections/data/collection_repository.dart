import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/paginated.dart';
import '../../../core/providers.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../../core/utils/json.dart';
import '../../authentication/application/session_controller.dart';
import '../../authentication/data/auth_models.dart';
import '../../invoices/data/invoice_outbox.dart';
import 'collection_models.dart';

/// Read access for collections. The receipt list is limited by the backend to the
/// representative's own receipts (`ReceiptVisibility`).
class CollectionRepository {
  CollectionRepository(this._api);

  final ApiClient _api;

  Future<List<PaymentMethod>> paymentMethods() async =>
      asMapList(await _api.getData('collections/payment-methods')).map(PaymentMethod.fromJson).toList();

  Future<List<CollectionAccount>> accounts() async =>
      asMapList(await _api.getData('collections/cash-bank-accounts')).map(CollectionAccount.fromJson).toList();

  Future<Paginated<ReceiptSummary>> receipts({int page = 1, int perPage = 25, String search = '', String? dateFrom, String? dateTo, String? status}) =>
      _api.getPage('collections/receipts', ReceiptSummary.fromJson, query: {
        'page': page,
        'per_page': perPage,
        'search': search,
        'date_from': dateFrom,
        'date_to': dateTo,
        'status': status,
        'sort': '-receipt_date',
      });

  Future<CustomerReceipt> get(String id) async => CustomerReceipt.fromJson(asMap(await _api.getData('collections/receipts/$id')) ?? const {});

  /// The posted receipt that paid [invoiceId], such as the one the server records when a cash
  /// sale is posted. Null when the invoice has no posted receipt.
  Future<CustomerReceipt?> paidReceiptFor(String invoiceId) async {
    final page = await _api.getPage(
      'collections/receipts',
      ReceiptSummary.fromJson,
      query: {'sales_invoice_id': invoiceId, 'status': 'posted', 'per_page': 5, 'sort': '-receipt_date'},
    );
    final first = page.items.firstOrNull;
    return first == null ? null : get(first.id);
  }
}

final collectionRepositoryProvider = Provider<CollectionRepository>((ref) => CollectionRepository(ref.watch(apiClientProvider)));

/// What the collection form chooses from.
class CollectionSetup {
  const CollectionSetup({required this.methods, required this.accounts});

  final List<PaymentMethod> methods;
  final List<CollectionAccount> accounts;

  /// The representative has a float, so cash and cheques can be collected.
  bool get hasOwnFloat => accounts.any((a) => a.isOwnFloat);
}

final collectionSetupProvider = FutureProvider.autoDispose<CollectionSetup>((ref) async {
  final repo = ref.watch(collectionRepositoryProvider);
  final results = await Future.wait([repo.paymentMethods(), repo.accounts()]);
  return CollectionSetup(methods: results[0] as List<PaymentMethod>, accounts: results[1] as List<CollectionAccount>);
});

/// Today's collections confirmed by the server: posted receipts dated today.
class TodayCollections {
  const TodayCollections({required this.total, required this.count});

  final Dec total;
  final int count;
}

final todayCollectionsProvider = FutureProvider.autoDispose<TodayCollections>((ref) async {
  if (!ref.watch(sessionProvider).can(Perm.receiptsView)) throw const CollectionsUnavailable();
  ref.watch(documentsRevisionProvider);
  final repo = ref.watch(collectionRepositoryProvider);
  final today = todayColombo();
  var total = Dec.zero;
  var count = 0;
  for (var page = 1; page <= 10; page++) {
    final result = await repo.receipts(page: page, perPage: 100, dateFrom: today, dateTo: today, status: 'posted');
    for (final r in result.items) {
      total = total + Dec.parse(r.totalAmount);
    }
    count = result.total;
    if (!result.hasMore) break;
  }
  return TodayCollections(total: total, count: count);
});

class CollectionsUnavailable implements Exception {
  const CollectionsUnavailable();

  @override
  String toString() => 'Not available for your role.';
}

/// Collections waiting in the same exactly-once outbox as invoices, under their own type.
final receiptOutboxProvider = Provider<InvoiceOutbox>(
  (ref) => InvoiceOutbox(ref.watch(localDbProvider), ref.watch(syncClientProvider), type: InvoiceOutbox.receiptType, noun: 'collection', owner: outboxOwner(ref), onConfirmed: bumpDocumentsRevision(ref), customers: ref.watch(customerOutboxProvider)),
);

/// Unconfirmed collections (pending or rejected), refreshed by invalidation.
final unconfirmedReceiptsProvider = FutureProvider.autoDispose<List<OutboxEntry>>((ref) => ref.watch(receiptOutboxProvider).unconfirmed());
