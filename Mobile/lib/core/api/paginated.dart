import '../errors/api_exception.dart';

/// A page of a Laravel paginated list. Works with both resource collections
/// (`data`, `links`, `meta`) and `ApiResponse::success($items, meta: ...)`.
class Paginated<T> {
  const Paginated({
    required this.items,
    required this.currentPage,
    required this.lastPage,
    required this.total,
    required this.perPage,
  });

  final List<T> items;
  final int currentPage;
  final int lastPage;
  final int total;
  final int perPage;

  bool get hasMore => currentPage < lastPage;

  static Paginated<T> fromBody<T>(Object? body, T Function(Map<String, dynamic>) fromJson) {
    if (body is! Map || body['data'] is! List) {
      throw ApiException(kind: ApiFailureKind.server, message: 'The server list response is not in the expected format.');
    }
    final list = (body['data'] as List)
        .whereType<Map>()
        .map((e) => fromJson(Map<String, dynamic>.from(e)))
        .toList(growable: false);
    final meta = body['meta'] is Map ? Map<String, dynamic>.from(body['meta'] as Map) : const <String, dynamic>{};
    int read(String key, int fallback) {
      final v = meta[key];
      if (v is int) return v;
      if (v is String) return int.tryParse(v) ?? fallback;
      return fallback;
    }

    return Paginated(
      items: list,
      currentPage: read('current_page', 1),
      lastPage: read('last_page', 1),
      total: read('total', list.length),
      perPage: read('per_page', list.length),
    );
  }
}
