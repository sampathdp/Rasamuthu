import '../api/api_client.dart';
import '../errors/api_exception.dart';
import '../utils/json.dart';
import 'snapshot_store.dart';

/// Keeps a copy of the representative's recent invoices and receipts so the dashboard and the
/// invoice list still show figures and history without a connection. Refreshed after a
/// successful sync, at most once every [minAge].
class HistoryCache {
  HistoryCache(this._api, this._store);

  final ApiClient _api;
  final SnapshotStore _store;

  static const minAge = Duration(minutes: 10);
  static const _days = 60;
  static const _maxPages = 10;
  static const _sheetDetails = 15;

  Future<void> refresh({bool force = false}) async {
    final upToDate = await _store.readKv(SnapshotStore.historyVersionKey) == SnapshotStore.historyVersion;
    if (!force && upToDate) {
      final at = DateTime.tryParse(await _store.readKv(SnapshotStore.historyKey) ?? '');
      if (at != null && DateTime.now().difference(at) < minAge) return;
    }
    final from = DateTime.now().subtract(const Duration(days: _days)).toIso8601String().substring(0, 10);
    final sections = <String, List<Map<String, dynamic>>>{};
    // Each part is independent: a role without access to one of them must not block the rest.
    Future<void> grab(String section, String path, Map<String, dynamic> query, {int maxPages = _maxPages}) async {
      try {
        sections[section] = await _all(path, query, maxPages);
      } on ApiException catch (e) {
        if (e.kind == ApiFailureKind.network) rethrow;
      }
    }

    await grab('invoices', 'sales/invoices', {'sort': '-invoice_date', 'date_from': from});
    await grab('receipts', 'collections/receipts', {'sort': '-receipt_date', 'date_from': from});
    await grab('movements', 'inventory/movements', {}, maxPages: 3);
    await grab('sheets', 'inventory/loading-sheets', {}, maxPages: 3);

    // Open sheets show their lines, so the recent ones are saved in full.
    final details = <Map<String, dynamic>>[];
    for (final sheet in (sections['sheets'] ?? const []).take(_sheetDetails)) {
      try {
        final d = asMap(await _api.getData('inventory/loading-sheets/${sheet['id']}'));
        if (d != null) details.add(d);
      } on ApiException catch (e) {
        if (e.kind == ApiFailureKind.network) rethrow;
      }
    }
    if (sections.containsKey('sheets')) sections['sheet_details'] = details;
    await _store.saveHistory(sections);
  }

  Future<List<Map<String, dynamic>>> _all(String path, Map<String, dynamic> query, int maxPages) async {
    final out = <Map<String, dynamic>>[];
    for (var page = 1; page <= maxPages; page++) {
      final result = await _api.getPage<Map<String, dynamic>>(path, (m) => m, query: {...query, 'page': page, 'per_page': 100});
      out.addAll(result.items);
      if (!result.hasMore) break;
    }
    return out;
  }
}

/// Filters the saved rows like the server list endpoints do.
List<Map<String, dynamic>> filterHistory(List<Map<String, dynamic>> rows, Map<String, dynamic> q, {required String dateField, required List<String> searchFields}) {
  final search = (asString(q['search']) ?? '').trim().toLowerCase();
  String? s(String k) => asString(q[k]);
  bool dateOk(Map<String, dynamic> r) {
    final d = (asString(r[dateField]) ?? '');
    final day = d.length >= 10 ? d.substring(0, 10) : d;
    final from = s('date_from'), to = s('date_to');
    return (from == null || day.compareTo(from) >= 0) && (to == null || day.compareTo(to) <= 0);
  }

  return rows.where((r) {
    if (s('customer_id') != null && asString(asMap(r['customer'])?['id']) != s('customer_id') && asString(r['customer_id']) != s('customer_id')) return false;
    if (s('status') != null && r['status'] != s('status')) return false;
    if (s('payment_status') != null && r['payment_status'] != s('payment_status')) return false;
    if (s('sales_invoice_id') != null && asString(r['sales_invoice_id']) != s('sales_invoice_id')) return false;
    if (!dateOk(r)) return false;
    return search.isEmpty || searchFields.any((f) => (asString(r[f]) ?? '').toLowerCase().contains(search));
  }).toList();
}
