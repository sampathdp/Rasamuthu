import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/paginated.dart';
import '../../../core/providers.dart';
import '../../../core/utils/json.dart';
import 'customer_models.dart';

/// Customers visible to the signed-in user. The backend limits representatives to their own
/// customers (`CustomerVisibility`); the app adds no filtering of its own.
class CustomerRepository {
  CustomerRepository(this._api);

  final ApiClient _api;

  Future<Paginated<Customer>> list({int page = 1, String search = '', String? status, int perPage = 25}) =>
      _api.getPage('master-data/customers', Customer.fromJson, query: {
        'page': page,
        'per_page': perPage,
        'search': search,
        'status': status,
        'sort': 'name',
      });

  Future<Customer> get(String id) async =>
      Customer.fromJson(asMap(await _api.getData('master-data/customers/$id')) ?? const {});

  Future<CustomerSummary> summary(String id) async =>
      CustomerSummary.fromJson(asMap(await _api.getData('master-data/customers/$id/transactions')) ?? const {});

  Future<CreditCheck> creditCheck(String id, {String? amount}) async => CreditCheck.fromJson(
      asMap(await _api.getData('commercial/customers/$id/credit-check', query: {'amount': amount})) ?? const {});

  /// Total number of customers visible to the user (`meta.total`).
  Future<int> count() async => (await list(perPage: 1)).total;
}

final customerRepositoryProvider = Provider<CustomerRepository>((ref) => CustomerRepository(ref.watch(apiClientProvider)));

final customerProvider = FutureProvider.autoDispose.family<Customer, String>(
    (ref, id) => ref.watch(customerRepositoryProvider).get(id));

final customerSummaryProvider = FutureProvider.autoDispose.family<CustomerSummary, String>(
    (ref, id) => ref.watch(customerRepositoryProvider).summary(id));

final customerCreditProvider = FutureProvider.autoDispose.family<CreditCheck, String>(
    (ref, id) => ref.watch(customerRepositoryProvider).creditCheck(id));
