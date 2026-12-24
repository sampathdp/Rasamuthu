import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/paginated.dart';
import '../../../core/providers.dart';
import '../../../core/utils/decimal.dart';
import '../../../core/utils/format.dart';
import '../../../core/utils/json.dart';
import 'product_models.dart';

/// Products, warehouses, stock and the pricing services of the backend.
/// The app never computes a price, a discount limit or a tax amount itself.
class ProductRepository {
  ProductRepository(this._api);

  final ApiClient _api;

  Future<Paginated<Product>> list({
    int page = 1,
    String search = '',
    String? categoryId,
    String? status = 'active',
    bool? sellableOnly,
    int perPage = 25,
  }) =>
      _api.getPage('master-data/products', Product.fromJson, query: {
        'page': page,
        'per_page': perPage,
        'search': search,
        'category_id': categoryId,
        'status': status,
        'is_sellable': sellableOnly,
        'sort': 'name',
      });

  Future<Product> get(String id) async =>
      Product.fromJson(asMap(await _api.getData('master-data/products/$id')) ?? const {});

  Future<List<ProductCategory>> categories() async {
    final page = await _api.getPage('master-data/product-categories', ProductCategory.fromJson, query: {'per_page': 100, 'sort': 'name'});
    return page.items;
  }

  Future<List<Warehouse>> sellableWarehouses() async {
    final page = await _api.getPage('master-data/warehouses', Warehouse.fromJson,
        query: {'per_page': 100, 'is_active': true, 'is_sellable_stock': true, 'sort': 'name'});
    return page.items;
  }

  Future<List<StockBalance>> stockForProduct(String productId) async {
    final page = await _api.getPage('inventory/balances', StockBalance.fromJson, query: {'product_id': productId, 'per_page': 200});
    return page.items;
  }

  Future<Paginated<StockBalance>> stockPage({int page = 1, String? warehouseId}) =>
      _api.getPage('inventory/balances', StockBalance.fromJson, query: {'page': page, 'per_page': 100, 'warehouse_id': warehouseId});

  Future<StockBalance?> stockAt(String productId, String warehouseId) async {
    final page = await _api.getPage('inventory/balances', StockBalance.fromJson,
        query: {'product_id': productId, 'warehouse_id': warehouseId, 'per_page': 1});
    return page.items.isEmpty ? null : page.items.first;
  }

  Future<PriceLookup> priceLookup(String productId, {String? unitId, String? customerId, String? date}) async =>
      PriceLookup.fromJson(asMap(await _api.getData('pricing/price-lookup', query: {
            'product_id': productId,
            'unit_id': unitId,
            'customer_id': customerId,
            'date': date,
          })) ??
          const {});

  /// The batch prices a quantity would be sold at, oldest stock first.
  Future<List<PriceTier>> priceTiers({
    required String productId,
    required String unitId,
    required String warehouseId,
    required String customerId,
    required String quantity,
  }) async =>
      PriceTier.listFromPreview(await _api.postPreview('sales/invoices/price-preview', body: {
        'customer_id': customerId,
        'warehouse_id': warehouseId,
        'invoice_date': todayColombo(),
        'items': [
          {'product_id': productId, 'unit_id': unitId, 'quantity': quantity},
        ],
      }));

  Future<ProductEligibility> eligibility(String productId, {String? customerId}) async => ProductEligibility.fromJson(
      asMap(await _api.getData('commercial/products/$productId/eligibility', query: {'customer_id': customerId})) ?? const {});

  /// Previews one line against the configured discount limits.
  Future<DiscountCheck> discountCheck({
    required String productId,
    String? customerId,
    required String grossAmount,
    required String discountPercent,
  }) async =>
      DiscountCheck.fromJson(asMap(await _api.postPreview('pricing/discount-check', body: {
            'product_id': productId,
            if (customerId != null) 'customer_id': customerId,
            'date': todayColombo(),
            'gross_amount': grossAmount,
            'discount_percent': discountPercent,
          })) ??
          const {});

  /// Tax preview from the backend tax service (requires `tax.view`).
  Future<TaxPreview> taxPreview({required String productId, required String amount, required bool amountIncludesTax}) async =>
      TaxPreview.fromJson(asMap(await _api.postData('tax/calculate', body: {
            'product_id': productId,
            'amount': amount,
            'amount_includes_tax': amountIncludesTax,
            'date': todayColombo(),
            'direction': 'sales',
          })) ??
          const {});
}

final productRepositoryProvider = Provider<ProductRepository>((ref) => ProductRepository(ref.watch(apiClientProvider)));

final productProvider =
    FutureProvider.autoDispose.family<Product, String>((ref, id) => ref.watch(productRepositoryProvider).get(id));

final productStockProvider = FutureProvider.autoDispose
    .family<List<StockBalance>, String>((ref, id) => ref.watch(productRepositoryProvider).stockForProduct(id));

final productPriceProvider = FutureProvider.autoDispose
    .family<PriceLookup, String>((ref, id) => ref.watch(productRepositoryProvider).priceLookup(id));

final productEligibilityProvider = FutureProvider.autoDispose
    .family<ProductEligibility, String>((ref, id) => ref.watch(productRepositoryProvider).eligibility(id));

/// Quantity available per product id, in [warehouseId] or across all stock the user may see.
/// A product with no balance row is not in the map: nothing is available.
final productAvailabilityProvider = FutureProvider.autoDispose.family<Map<String, StockBalance>, String?>((ref, warehouseId) async {
  final repo = ref.watch(productRepositoryProvider);
  final totals = <String, StockBalance>{};
  var page = 1;
  while (true) {
    final result = await repo.stockPage(page: page, warehouseId: warehouseId);
    for (final row in result.items) {
      final known = totals[row.productId];
      totals[row.productId] = known == null
          ? row
          : StockBalance(
              productId: row.productId,
              warehouseId: row.warehouseId,
              unit: row.unit,
              quantity: ((Dec.tryParse(known.quantity) ?? Dec.zero) + (Dec.tryParse(row.quantity) ?? Dec.zero)).toFixed(4),
            );
    }
    if (!result.hasMore) return totals;
    page++;
  }
});

final productCategoriesProvider =
    FutureProvider.autoDispose<List<ProductCategory>>((ref) => ref.watch(productRepositoryProvider).categories());

final sellableWarehousesProvider =
    FutureProvider.autoDispose<List<Warehouse>>((ref) => ref.watch(productRepositoryProvider).sellableWarehouses());
