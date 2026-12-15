import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/paginated.dart';
import '../../../core/providers.dart';
import '../../../core/utils/json.dart';
import '../../products/data/product_models.dart';
import 'stock_models.dart';

/// The representative's own vehicle stock. The server already limits every call here to the
/// vehicle assigned to the signed-in user, so the app never sees other stock.
class StockRepository {
  StockRepository(this._api);

  final ApiClient _api;

  Future<Paginated<StockBalance>> balances({int page = 1, int perPage = 50}) =>
      _api.getPage(
        'inventory/balances',
        StockBalance.fromJson,
        query: {'page': page, 'per_page': perPage, 'only_in_stock': true},
      );

  Future<Paginated<StockMovementRow>> movements({
    int page = 1,
    int perPage = 30,
  }) => _api.getPage(
    'inventory/movements',
    StockMovementRow.fromJson,
    query: {'page': page, 'per_page': perPage},
  );

  Future<Paginated<LoadingSheet>> sheets({int page = 1, int perPage = 25}) =>
      _api.getPage(
        'inventory/loading-sheets',
        LoadingSheet.fromJson,
        query: {'page': page, 'per_page': perPage},
      );

  Future<LoadingSheet> sheet(String id) async => LoadingSheet.fromJson(
    asMap(await _api.getData('inventory/loading-sheets/$id')) ?? const {},
  );

  /// Acknowledges receipt of a load. Stock is not changed; repeating it is safe.
  Future<LoadingSheet> confirm(String id) async => LoadingSheet.fromJson(
    asMap(
          await _api.postData(
            'inventory/loading-sheets/$id/confirm',
            idempotencyKey: 'loading-sheet-confirm-$id',
          ),
        ) ??
        const {},
  );
}

final stockRepositoryProvider = Provider<StockRepository>(
  (ref) => StockRepository(ref.watch(apiClientProvider)),
);

final loadingSheetProvider = FutureProvider.autoDispose
    .family<LoadingSheet, String>(
      (ref, id) => ref.watch(stockRepositoryProvider).sheet(id),
    );
