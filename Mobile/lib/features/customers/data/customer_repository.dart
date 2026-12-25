import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart' hide Ref;
import 'package:flutter_riverpod/flutter_riverpod.dart' as riverpod show Ref;

import '../../../core/api/api_client.dart';
import '../../../core/api/paginated.dart';
import '../../../core/errors/api_exception.dart';
import '../../../core/providers.dart';
import '../../../core/utils/json.dart';
import '../../invoices/data/invoice_outbox.dart';
import 'customer_models.dart';

/// Customers visible to the signed-in user. The backend limits representatives to their own
/// customers (`CustomerVisibility`); the app adds no filtering of its own.
class CustomerRepository {
  CustomerRepository(this._api);

  final ApiClient _api;

  Future<Paginated<Customer>> list({int page = 1, String search = '', String? status, String? salesRouteId, int perPage = 25}) =>
      _api.getPage('master-data/customers', Customer.fromJson, query: {
        'page': page,
        'per_page': perPage,
        'search': search,
        'status': status,
        'sales_route_id': salesRouteId,
        'sort': 'name',
      });

  /// Every customer visible to the user, read page by page (the server allows 100 per page).
  Future<List<Customer>> all() async {
    final customers = <Customer>[];
    for (var page = 1;; page++) {
      final result = await list(page: page, perPage: 100);
      customers.addAll(result.items);
      if (!result.hasMore) return customers;
    }
  }

  Future<Customer> get(String id) async =>
      Customer.fromJson(asMap(await _api.getData('master-data/customers/$id')) ?? const {});

  /// [requestId] is the idempotency key: a resend with the same one does not add a second customer.
  Future<Customer> create(Map<String, dynamic> body, {required String requestId}) async => Customer.fromJson(
      asMap(await _api.postData('master-data/customers', body: body, idempotencyKey: requestId)) ?? const {});

  Future<Customer> update(String id, Map<String, dynamic> body) async =>
      Customer.fromJson(asMap(await _api.patchData('master-data/customers/$id', body: body)) ?? const {});

  Future<List<Ref>> branches() async => (await _api.getPage(
          'master-data/branches', (j) => Ref.fromJson(j)!, query: {'is_active': true, 'per_page': 100, 'sort': 'name'}))
      .items;

  Future<List<Ref>> salesRoutes() async => (await _api.getPage(
          'master-data/sales-routes', (j) => Ref.fromJson(j)!, query: {'is_active': true, 'per_page': 100, 'sort': 'name'}))
      .items;

  /// Needs "master_data.customers.manage_credit".
  Future<void> updateCredit(String id, {required bool allowed, String? limit, int? days}) async => _api.putData(
      'master-data/customers/$id/credit',
      body: {'is_credit_allowed': allowed, 'credit_limit': limit, 'credit_days': days});

  /// [amount] is signed: negative when we owe the customer. [date] (YYYY-MM-DD) may be in the
  /// past; without it a new balance is dated today and an existing one keeps its date.
  Future<void> postOpeningBalance(String id, String amount, {String? date, required String requestId}) async => _api.postData(
      'master-data/customers/$id/opening-balance',
      body: {'amount': amount, 'date': ?date},
      idempotencyKey: requestId);

  Future<CustomerSummary> summary(String id) async =>
      CustomerSummary.fromJson(asMap(await _api.getData('master-data/customers/$id/transactions')) ?? const {});

  /// What all customers visible to the user owe, opening balances included and collections deducted.
  Future<OutstandingSummary> outstandingSummary() async => OutstandingSummary.fromJson(
      asMap(await _api.getData('master-data/customers/outstanding-summary')) ?? const {});

  Future<CreditCheck> creditCheck(String id, {String? amount}) async => CreditCheck.fromJson(
      asMap(await _api.getData('commercial/customers/$id/credit-check', query: {'amount': amount})) ?? const {});

  /// Total number of customers visible to the user (`meta.total`).
  Future<int> count() async => (await list(perPage: 1)).total;
}

final customerRepositoryProvider = Provider<CustomerRepository>((ref) => CustomerRepository(ref.watch(apiClientProvider)));

/// Bumped after a customer is saved, so the list loads again.
final customerRevisionProvider = StateProvider<int>((ref) => 0);

/// All customers, for the map.
final allCustomersProvider = FutureProvider.autoDispose<List<Customer>>((ref) {
  ref.watch(customerRevisionProvider);
  return ref.watch(customerRepositoryProvider).all();
});

final customerBranchesProvider =
    FutureProvider.autoDispose<List<Ref>>((ref) => ref.watch(customerRepositoryProvider).branches());

final customerRoutesProvider =
    FutureProvider.autoDispose<List<Ref>>((ref) => ref.watch(customerRepositoryProvider).salesRoutes());

/// Customers added on this phone that the server has not confirmed (waiting or refused).
final unsentCustomersProvider = FutureProvider.autoDispose<List<OutboxEntry>>((ref) {
  ref.watch(customerRevisionProvider);
  return ref.watch(customerOutboxProvider).unconfirmed();
});

/// The outbox entry of one such customer; null once the server has it.
final unsentCustomerProvider = FutureProvider.autoDispose.family<OutboxEntry?, String>((ref, id) {
  ref.watch(customerRevisionProvider);
  return ref.watch(customerOutboxProvider).unconfirmedCustomer(id);
});

/// The signed opening balance entered for a customer added on this phone.
String? openingAmountOf(OutboxEntry entry) => asString(_openingOf(entry)?['amount']);

Map<String, dynamic>? _openingOf(OutboxEntry entry) => asMap(asMap(jsonDecode(entry.payloadJson))?['opening_balance']);

/// The server's answer, or what this phone saved when the server does not have the customer yet.
Future<T> _orUnsent<T>(riverpod.Ref ref, String id, Future<T> Function() load, Future<T> Function(OutboxEntry) saved) async {
  final outbox = ref.watch(customerOutboxProvider);
  try {
    return await load();
  } on ApiException {
    final entry = await outbox.unconfirmedCustomer(id);
    if (entry == null) rethrow;
    return saved(entry);
  }
}

final customerProvider = FutureProvider.autoDispose.family<Customer, String>((ref, id) => _orUnsent(
    ref, id, () => ref.watch(customerRepositoryProvider).get(id), (e) async => Customer.fromJson(asMap(e.summary['customer']) ?? const {})));

final customerSummaryProvider = FutureProvider.autoDispose.family<CustomerSummary, String>((ref, id) {
  final store = ref.watch(snapshotStoreProvider);
  return _orUnsent(ref, id, () => ref.watch(customerRepositoryProvider).summary(id), (e) async {
    final opening = _openingOf(e);
    return CustomerSummary.fromJson({
      // The saved balance also counts credit bills made on this phone.
      'outstanding_balance': (await store.map('customer_balances'))[id] ?? opening?['amount'] ?? '0.00',
      if (opening != null) 'opening_balance': {...opening, 'editable': true},
    });
  });
});

final customerCreditProvider = FutureProvider.autoDispose.family<CreditCheck, String>(
    (ref, id) => ref.watch(customerRepositoryProvider).creditCheck(id));
