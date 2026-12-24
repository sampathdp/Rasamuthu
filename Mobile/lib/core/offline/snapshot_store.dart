import 'dart:convert';

import 'package:sqflite/sqflite.dart';

import '../storage/local_db.dart';
import '../utils/decimal.dart';
import '../utils/json.dart';

/// The daily download from `GET mobile/snapshot`, kept in SQLite so the app can show customers,
/// products, prices and stock, and create invoices, with no connection.
///
/// Sections are stored as the JSON the backend sent (same shapes as the online endpoints), and
/// are read into memory on first use. Everything here is a preview: the server recalculates
/// and validates every invoice when it is synchronised.
class SnapshotStore {
  SnapshotStore(this._db);

  final LocalDb _db;
  final Map<String, Object?> _memory = {};

  static const sections = [
    'customers',
    'customer_balances',
    'branches',
    'sales_routes',
    'products',
    'categories',
    'warehouses',
    'stock',
    'stock_layers',
    'price_lists',
    'prices',
    'category_price_lists', 'issuer',
    'pricing',
    'discount_limits',
    'payment_methods',
    'collection_accounts',
  ];

  static const _generatedAtKey = 'snapshot_generated_at';
  static const _businessDateKey = 'snapshot_business_date';
  static const _profileKey = 'session_profile';
  static const historyKey = 'history_saved_at';
  static const historyVersionKey = 'history_version';

  /// Bump when a new section is added, so an updated app downloads it on its first sync.
  static const historyVersion = '4';

  /// Saves recent invoices and receipts for the dashboard and lists. Kept apart from [save] so a
  /// failed history download never removes the daily copy.
  Future<void> saveHistory(Map<String, List<Map<String, dynamic>>> sections) async {
    for (final e in sections.entries) {
      await _write(e.key, e.value);
    }
    await _putKv(await _db.db, historyVersionKey, historyVersion);
    await _putKv(await _db.db, historyKey, DateTime.now().toUtc().toIso8601String());
  }

  /// Replaces the saved download. Runs in one transaction so a crash keeps the previous copy.
  Future<void> save(Map<String, dynamic> data) async {
    final db = await _db.db;
    await db.transaction((txn) async {
      for (final section in sections) {
        await txn.insert('snapshot', {'section': section, 'json': jsonEncode(data[section] ?? (section == 'customer_balances' || section == 'pricing' || section == 'category_price_lists' || section == 'issuer' ? <String, dynamic>{} : <dynamic>[]))},
            conflictAlgorithm: ConflictAlgorithm.replace);
      }
      await _putKv(txn, _generatedAtKey, asString(data['generated_at']) ?? DateTime.now().toUtc().toIso8601String());
      await _putKv(txn, _businessDateKey, asString(data['business_date']) ?? '');
    });
    _memory.clear();
  }

  Future<DateTime?> generatedAt() async {
    final v = await readKv(_generatedAtKey);
    return v == null ? null : DateTime.tryParse(v)?.toLocal();
  }

  /// Business date (Asia/Colombo) of the saved download, `yyyy-MM-dd`.
  Future<String?> businessDate() async {
    final v = await readKv(_businessDateKey);
    return (v == null || v.isEmpty) ? null : v;
  }

  Future<bool> get hasData async => await businessDate() != null;

  Future<List<Map<String, dynamic>>> list(String section) async => asMapList(await _read(section, const <dynamic>[]));

  Future<Map<String, dynamic>> map(String section) async => asMap(await _read(section, const <String, dynamic>{})) ?? const {};

  Future<Object?> _read(String section, Object? empty) async {
    if (_memory.containsKey(section)) return _memory[section];
    final db = await _db.db;
    final rows = await db.query('snapshot', where: 'section = ?', whereArgs: [section], limit: 1);
    final value = rows.isEmpty ? empty : jsonDecode(rows.first['json'] as String);
    return _memory[section] = value;
  }

  Future<void> _write(String section, Object value) async {
    final db = await _db.db;
    await db.insert('snapshot', {'section': section, 'json': jsonEncode(value)}, conflictAlgorithm: ConflictAlgorithm.replace);
    _memory[section] = value;
  }

  /// Adds a customer created on this phone to the saved copy, or replaces it after a correction,
  /// so it can be found and billed offline. The saved balance moves by the change in the opening
  /// balance; bills already added to it stay.
  Future<void> putCustomer(Map<String, dynamic> customer, {String? opening, String? previousOpening}) async {
    if (!await hasData) return;
    final id = asString(customer['id'])!;
    String name(Map<String, dynamic> c) => (asString(c['name']) ?? '').toLowerCase();
    await _write('customers', [...(await list('customers')).where((c) => c['id'] != id), customer]..sort((a, b) => name(a).compareTo(name(b))));
    final balances = Map<String, dynamic>.from(await map('customer_balances'));
    balances[id] = (Dec.parse(asString(balances[id])) + Dec.parse(opening) - Dec.parse(previousOpening)).toFixed(2);
    await _write('customer_balances', balances);
  }

  /// Puts a position read on this phone on the saved copy of the customer.
  Future<void> setCustomerLocation(String id, String latitude, String longitude) async {
    if (!await hasData) return;
    await _write('customers', [
      for (final c in await list('customers')) c['id'] == id ? {...c, 'latitude': latitude, 'longitude': longitude} : c,
    ]);
  }

  /// Takes back [putCustomer], for a refused customer the representative gave up on.
  Future<void> removeCustomer(String id) async {
    if (!await hasData) return;
    await _write('customers', (await list('customers')).where((c) => c['id'] != id).toList());
    await _write('customer_balances', Map<String, dynamic>.from(await map('customer_balances'))..remove(id));
  }

  /// Takes a sold invoice out of the saved stock and, for a credit sale, adds it to the
  /// customer's saved balance, so the next offline bill sees what was already sold today.
  /// [netTotal] is the preview total of the invoice.
  Future<void> applyOfflineInvoice(Map<String, dynamic> payload, {String? netTotal}) async {
    final products = {for (final p in await list('products')) p['id'] as String: p};
    final stock = await list('stock');
    final warehouseId = asString(payload['warehouse_id']);
    final layers = await list('stock_layers');

    for (final item in asMapList(payload['items'])) {
      final product = products[item['product_id']];
      if (product == null) continue;
      final quantity = Dec.tryParse(asString(item['quantity']));
      if (quantity == null) continue;
      var factor = Dec.fromInt(1);
      for (final u in asMapList(product['units'])) {
        if (asString(asMap(u['unit'])?['code']) == item['unit_code']) factor = Dec.tryParse(asString(u['factor_to_base'])) ?? factor;
      }
      // Oldest batch first, so the next offline bill starts at the right price.
      var left = quantity * factor;
      for (final layer in layers.where((l) => l['product_id'] == item['product_id'] && l['warehouse_id'] == warehouseId)) {
        if (left <= Dec.zero) break;
        final available = Dec.parse(asString(layer['quantity']));
        final take = available < left ? available : left;
        layer['quantity'] = (available - take).toFixed(4);
        left = left - take;
      }
      final row = stock.where((s) => s['product_id'] == item['product_id'] && s['warehouse_id'] == warehouseId).firstOrNull;
      if (row == null) continue;
      row['quantity'] = (Dec.parse(asString(row['quantity'])) - quantity * factor).toFixed(4);
    }
    await _write('stock', stock);
    await _write('stock_layers', layers);

    if (payload['sale_type'] == 'credit' && netTotal != null) {
      final balances = Map<String, dynamic>.from(await map('customer_balances'));
      final customerId = asString(payload['customer_id']);
      if (customerId != null) {
        var owed = Dec.parse(asString(balances[customerId])) + Dec.parse(netTotal);
        for (final payment in asMapList(payload['payments'])) {
          owed = owed - Dec.parse(asString(payment['amount']));
        }
        balances[customerId] = owed.toFixed(2);
        await _write('customer_balances', balances);
      }
    }
  }

  // --- Saved profile, so the app opens without a connection after the morning sign-in. ---

  Future<void> saveProfile(Map<String, dynamic> profile) async {
    final db = await _db.db;
    await _putKv(db, _profileKey, jsonEncode(profile));
  }

  Future<Map<String, dynamic>?> loadProfile() async {
    final raw = await readKv(_profileKey);
    return raw == null ? null : asMap(jsonDecode(raw));
  }

  /// Removes everything saved for the user. Called on sign-out so the next person on the
  /// phone never sees the previous representative's customers.
  Future<void> clear() async {
    final db = await _db.db;
    await db.delete('snapshot');
    await db.delete('kv');
    _memory.clear();
  }

  Future<String?> readKv(String key) async {
    final db = await _db.db;
    final rows = await db.query('kv', where: 'key = ?', whereArgs: [key], limit: 1);
    return rows.isEmpty ? null : rows.first['value'] as String;
  }

  Future<void> writeKv(String key, String value) async => _putKv(await _db.db, key, value);

  Future<void> _putKv(DatabaseExecutor db, String key, String value) =>
      db.insert('kv', {'key': key, 'value': value}, conflictAlgorithm: ConflictAlgorithm.replace);
}
