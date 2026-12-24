import '../utils/decimal.dart';
import '../utils/json.dart';
import 'history_cache.dart';
import 'snapshot_store.dart';

/// Answers the API calls the invoice screens make, from the saved daily download, when the
/// phone has no connection. Replies use the same JSON as the server, so the repositories and
/// screens need no offline code of their own.
///
/// Only calls needed to find a customer and product and to build a bill are answered. Anything
/// else (history, summaries, tax preview) returns `null` and fails as it does without a network.
/// Prices, discount limits and credit use the rules of the backend services; the server decides
/// again when the invoice is synchronised.
class OfflineResolver {
  OfflineResolver(this._store);

  final SnapshotStore _store;

  static final _customerPath = RegExp(r'^master-data/customers/([^/]+)$');
  static final _productPath = RegExp(r'^master-data/products/([^/]+)$');
  static final _invoicePath = RegExp(r'^sales/invoices/([^/]+)$');
  static final _sheetPath = RegExp(r'^inventory/loading-sheets/([^/]+)$');
  static final _creditPath = RegExp(r'^commercial/customers/([^/]+)/credit-check$');

  /// The response body (an envelope with `data` and optional `meta`) or `null` when unsupported.
  Future<Map<String, dynamic>?> get(String path, Map<String, dynamic>? query) async {
    final q = query ?? const {};

    // Saved history (dashboard figures, invoice and receipt lists) needs no daily copy.
    if (path == 'sales/invoices') return _history('invoices', q, 'invoice_date', ['invoice_number', 'client_reference']);
    if (path == 'collections/receipts') return _history('receipts', q, 'receipt_date', ['receipt_number', 'reference']);
    if (path == 'inventory/movements') return _history('movements', q, 'created_at', const []);
    if (path == 'inventory/loading-sheets') return _history('sheets', q, 'created_at', const []);
    final sheet = _sheetPath.firstMatch(path);
    if (sheet != null) {
      final id = sheet.group(1);
      final rows = await _store.list('sheet_details');
      final found = rows.where((r) => r['id'] == id).firstOrNull ?? (await _store.list('sheets')).where((r) => r['id'] == id).firstOrNull;
      return found == null ? null : {'data': found};
    }
    final invoice = _invoicePath.firstMatch(path);
    if (invoice != null) {
      final found = (await _store.list('invoices')).where((i) => i['id'] == invoice.group(1)).firstOrNull;
      return found == null ? null : {'data': found};
    }

    if (!await _store.hasData) return null;

    if (path == 'collections/payment-methods') return {'data': await _store.list('payment_methods')};
    if (path == 'collections/cash-bank-accounts') return {'data': await _store.list('collection_accounts')};
    if (path == 'master-data/customers') return _customers(q);
    if (path == 'master-data/branches') return _page(await _choices('branches', 'branch'), q);
    if (path == 'master-data/sales-routes') return _page(await _choices('sales_routes', 'sales_route'), q);
    if (path == 'master-data/products') return _products(q);
    if (path == 'master-data/product-categories') return _page(await _store.list('categories'), q);
    if (path == 'master-data/warehouses') return _warehouses(q);
    if (path == 'inventory/balances') return _stock(q);
    if (path == 'pricing/price-lookup') return {'data': await _priceLookup(q)};

    if (path == 'master-data/customers/outstanding-summary') return _outstandingSummary();

    final customer = _customerPath.firstMatch(path);
    if (customer != null) {
      final found = (await _store.list('customers')).where((c) => c['id'] == customer.group(1)).firstOrNull;
      return found == null ? null : {'data': found};
    }
    final product = _productPath.firstMatch(path);
    if (product != null) {
      final found = (await _store.list('products')).where((p) => p['id'] == product.group(1)).firstOrNull;
      return found == null ? null : {'data': found};
    }
    final credit = _creditPath.firstMatch(path);
    if (credit != null) return _creditCheck(credit.group(1)!, asString(q['amount']));
    return null;
  }

  Future<Map<String, dynamic>?> post(String path, Object? body) async {
    if (!await _store.hasData) return null;
    if (path == 'pricing/discount-check') return {'data': await _discountCheck(asMap(body) ?? const {})};
    if (path == 'sales/invoices/price-preview') return {'data': await _pricePreview(asMap(body) ?? const {})};
    return null;
  }

  Future<Map<String, dynamic>?> _history(String section, Map<String, dynamic> q, String dateField, List<String> searchFields) async {
    if (await _store.readKv(SnapshotStore.historyKey) == null) return null;
    return _page(filterHistory(await _store.list(section), q, dateField: dateField, searchFields: searchFields), q);
  }

  // --- Lists -------------------------------------------------------------------------------

  Map<String, dynamic> _page(List<Map<String, dynamic>> all, Map<String, dynamic> q) {
    final perPage = (asInt(q['per_page']) ?? 25).clamp(1, 500);
    final total = all.length;
    final lastPage = total == 0 ? 1 : ((total + perPage - 1) ~/ perPage);
    final page = (asInt(q['page']) ?? 1).clamp(1, lastPage);
    final slice = all.skip((page - 1) * perPage).take(perPage).toList();
    return {
      'data': slice,
      'meta': {'current_page': page, 'last_page': lastPage, 'per_page': perPage, 'total': total},
    };
  }

  bool _matches(Map<String, dynamic> row, String search, List<String> fields) {
    final needle = search.trim().toLowerCase();
    if (needle.isEmpty) return true;
    return fields.any((f) => (asString(row[f]) ?? '').toLowerCase().contains(needle));
  }

  Future<Map<String, dynamic>> _customers(Map<String, dynamic> q) async {
    final status = asString(q['status']);
    final route = asString(q['sales_route_id']);
    final rows = (await _store.list('customers'))
        .where((c) => status == null || c['status'] == status)
        .where((c) => route == null || asString(asMap(c['sales_route'])?['id']) == route)
        .where((c) => _matches(c, asString(q['search']) ?? '', ['code', 'name', 'business_name', 'phone']))
        .toList();
    return _page(rows, q);
  }

  /// From the saved balances: this morning's download plus credit bills made on this phone.
  Future<Map<String, dynamic>> _outstandingSummary() async {
    final balances = (await _store.map('customer_balances')).values.map((v) => Dec.parse(asString(v)));
    return {
      'data': {
        'outstanding_balance': balances.fold(Dec.zero, (total, b) => total + b).toFixed(2),
        'customer_count': balances.where((b) => b > Dec.zero).length,
      },
    };
  }

  /// The saved branches or routes. A download made before they were part of it has no
  /// [section]; the ones named by the saved customers are used then.
  Future<List<Map<String, dynamic>>> _choices(String section, String customerField) async {
    final saved = await _store.list(section);
    if (saved.isNotEmpty) return saved;
    final found = <Object?, Map<String, dynamic>>{};
    for (final customer in await _store.list('customers')) {
      final choice = asMap(customer[customerField]);
      if (choice != null) found[choice['id']] = choice;
    }
    return found.values.toList()..sort((a, b) => (asString(a['name']) ?? '').compareTo(asString(b['name']) ?? ''));
  }

  Future<Map<String, dynamic>> _products(Map<String, dynamic> q) async {
    final status = asString(q['status']);
    final category = asString(q['category_id']);
    final sellable = q['is_sellable'];
    final rows = (await _store.list('products'))
        .where((p) => status == null || p['status'] == status)
        .where((p) => category == null || asString(asMap(p['category'])?['id']) == category)
        .where((p) => sellable == null || asBool(p['is_sellable']) == asBool(sellable))
        .where((p) => _matches(p, asString(q['search']) ?? '', ['code', 'name', 'short_name', 'barcode']))
        .toList();
    return _page(rows, q);
  }

  Future<Map<String, dynamic>> _warehouses(Map<String, dynamic> q) async {
    final sellable = q['is_sellable_stock'];
    final rows = (await _store.list('warehouses'))
        .where((w) => sellable == null || asBool(w['is_sellable_stock']) == asBool(sellable))
        .toList();
    return _page(rows, q);
  }

  Future<Map<String, dynamic>> _stock(Map<String, dynamic> q) async {
    final product = asString(q['product_id']);
    final warehouse = asString(q['warehouse_id']);
    final inStock = asBool(q['only_in_stock']) == true;
    final rows = (await _store.list('stock'))
        .where((s) => !inStock || (Dec.tryParse(asString(s['quantity'])) ?? Dec.zero) > Dec.zero)
        .where((s) => product == null || s['product_id'] == product)
        .where((s) => warehouse == null || s['warehouse_id'] == warehouse)
        .toList();
    return _page(rows, q);
  }

  // --- Price: same order as PriceResolutionService -------------------------------------------

  Future<Map<String, dynamic>> _priceLookup(Map<String, dynamic> q) async {
    final productId = asString(q['product_id']);
    final product = (await _store.list('products')).where((p) => p['id'] == productId).firstOrNull;
    final unitId = asString(q['unit_id']) ?? asString(asMap(product?['sales_unit'] ?? product?['base_unit'])?['id']);
    final customer = (await _store.list('customers')).where((c) => c['id'] == asString(q['customer_id'])).firstOrNull;

    final lists = await _store.list('price_lists');
    final listsById = {for (final l in lists) l['id'] as String: l};
    final pricing = await _store.map('pricing');
    final defaultList = lists.where((l) => asBool(l['is_default'])).firstOrNull;

    // Customer's own list, then the category's default list when enabled, then the default list.
    final candidates = <Map<String, dynamic>?>[
      listsById[asString(asMap(customer?['price_list'])?['id'])],
      if (asBool(pricing['use_customer_category_price_list']))
        listsById[asString((await _store.map('category_price_lists'))[asString(asMap(customer?['category'])?['id'])])],
      defaultList,
    ];
    final selected = candidates.whereType<Map<String, dynamic>>().firstOrNull;
    final prices = await _store.list('prices');

    Map<String, dynamic>? priceIn(Map<String, dynamic>? list) => list == null
        ? null
        : prices.where((p) => p['price_list_id'] == list['id'] && p['product_id'] == productId && p['unit_id'] == unitId).firstOrNull;

    var list = selected;
    var price = priceIn(selected);
    if (price == null && asBool(pricing['fall_back_to_default_price_list']) && defaultList != null && defaultList['id'] != selected?['id']) {
      list = defaultList;
      price = priceIn(defaultList);
    }

    return {
      'found': price != null,
      'date': await _store.businessDate(),
      'price_list': list == null ? null : {'id': list['id'], 'code': list['code'], 'name': list['name']},
      'price': price == null || list == null
          ? null
          : {
              'price': asString(price['price']),
              'minimum_price': asString(price['minimum_price']),
              'currency_code': list['currency_code'],
              'prices_include_tax': asBool(list['prices_include_tax']),
              'effective_from': price['effective_from'],
              'effective_to': price['effective_to'],
            },
      'rule': price == null ? null : 'saved_price_list',
      'explanation': price == null
          ? 'No price was saved for this product and unit in this morning\'s download.'
          : 'Price from this morning\'s download (${list?['code']}). The server checks it again when the invoice is synchronised.',
    };
  }

  // --- Batch prices: same rules as BatchPricingService --------------------------------------

  Future<Map<String, dynamic>> _pricePreview(Map<String, dynamic> body) async {
    final warehouseId = asString(body['warehouse_id']);
    final products = await _store.list('products');
    final layers = await _store.list('stock_layers');

    Future<List<Map<String, dynamic>>> tranches(Map<String, dynamic> item) async {
      final productId = asString(item['product_id']);
      final unitId = asString(item['unit_id']);
      final lookup = await _priceLookup({'product_id': productId, 'unit_id': unitId, 'customer_id': body['customer_id']});
      final listId = asString(asMap(lookup['price_list'])?['id']);
      final listPrice = asString(asMap(lookup['price'])?['price']);
      final product = products.where((p) => p['id'] == productId).firstOrNull;
      Dec factorOf(String? id) {
        for (final u in asMapList(product?['units'])) {
          if (asString(asMap(u['unit'])?['id']) == id) return Dec.tryParse(asString(u['factor_to_base'])) ?? Dec.fromInt(1);
        }
        return Dec.fromInt(1);
      }

      final factor = factorOf(unitId);
      var wanted = Dec.parse(asString(item['quantity']));
      final places = wanted == wanted.round(0) ? 0 : 4;
      final out = <Map<String, dynamic>>[];
      void add(Dec quantity, String? price, String source) {
        if (out.isNotEmpty && out.last['unit_price'] == price && out.last['source'] == source) {
          out.last['quantity'] = (Dec.parse(asString(out.last['quantity'])) + quantity).toFixed(4);
        } else {
          out.add({'quantity': quantity.toFixed(4), 'unit_price': price, 'source': source});
        }
      }

      for (final layer in layers.where((l) => l['product_id'] == productId && l['warehouse_id'] == warehouseId)) {
        if (wanted <= Dec.zero) break;
        final available = Dec.parse(asString(layer['quantity']));
        if (available <= Dec.zero) continue;
        final units = available.ceilDiv(factor, places);
        final take = units < wanted ? units : wanted;
        final records = asMapList(layer['prices']).where((p) => p['price_list_id'] == listId).toList();
        final record = records.where((p) => p['unit_id'] == unitId).firstOrNull ?? records.firstOrNull;
        if (record == null) {
          add(take, listPrice, 'list');
        } else {
          final price = Dec.parse(asString(record['price']));
          final from = asString(record['unit_id']);
          add(take, (from == unitId ? price : price.mulDiv(factor, factorOf(from))).toFixed(4), 'batch');
        }
        wanted = wanted - take;
      }
      if (wanted > Dec.zero) add(wanted, listPrice, 'list');
      return out;
    }

    return {
      'items': [for (final item in asMapList(body['items'])) await tranches(item)],
    };
  }

  // --- Discount: every applicable limit must hold, as in DiscountPolicyService ----------------

  Future<Map<String, dynamic>> _discountCheck(Map<String, dynamic> body) async {
    final productId = asString(body['product_id']);
    final customer = (await _store.list('customers')).where((c) => c['id'] == asString(body['customer_id'])).firstOrNull;
    final gross = Dec.parse(asString(body['gross_amount']));
    final percent = Dec.parse(asString(body['discount_percent']));
    final discount = gross.percent(percent).round(2);

    final limits = (await _store.list('discount_limits')).where((l) {
      return (l['product_id'] == null || l['product_id'] == productId) &&
          (l['customer_id'] == null || l['customer_id'] == customer?['id']) &&
          (l['customer_category_id'] == null || l['customer_category_id'] == asString(asMap(customer?['category'])?['id']));
    }).toList();

    final violations = <Map<String, dynamic>>[];
    if (!discount.isZero) {
      for (final l in limits) {
        final maxPercent = Dec.tryParse(asString(l['max_discount_percent']));
        final maxAmount = Dec.tryParse(asString(l['max_discount_amount']));
        if (maxPercent != null && percent > maxPercent) {
          violations.add({'limit': l['code'], 'reason': 'percent_exceeded'});
        } else if (maxAmount != null && discount > maxAmount) {
          violations.add({'limit': l['code'], 'reason': 'amount_exceeded'});
        }
      }
    }

    return {
      'within_limits': violations.isEmpty,
      'limits_configured': limits.isNotEmpty,
      'gross_amount': gross.toFixed(2),
      'discount_amount': discount.toFixed(2),
      'discount_percent': percent.toFixed(4),
      // Overrides are decided by the server; offline the limit is treated as firm.
      'can_override': false,
      'applicable_limits': limits,
      'violations': violations,
    };
  }

  // --- Credit: same decision as CreditControlService::evaluate() -----------------------------

  Future<Map<String, dynamic>?> _creditCheck(String customerId, String? amount) async {
    final customer = (await _store.list('customers')).where((c) => c['id'] == customerId).firstOrNull;
    if (customer == null) return null;
    final credit = asMap(customer['credit']) ?? const {};
    final allowed = asBool(credit['is_credit_allowed']);
    final limit = Dec.parse(asString(credit['credit_limit']));
    final outstanding = Dec.parse(asString((await _store.map('customer_balances'))[customerId]));
    final proposed = Dec.parse(amount);
    final exposure = outstanding + proposed;
    final available = limit - outstanding;

    return {
      'data': {
        'is_credit_allowed': allowed,
        'credit_limit': limit.toFixed(2),
        'credit_days': asInt(credit['credit_days']),
        'outstanding_balance': outstanding.toFixed(2),
        'proposed_amount': proposed.toFixed(2),
        'exposure': exposure.toFixed(2),
        'available_credit': (available.isNegative ? Dec.zero : available).toFixed(2),
        'decision': !allowed ? 'not_allowed' : (exposure > limit ? 'requires_override' : 'allowed'),
        'can_override': false,
        'warnings': [
          {'code': 'OFFLINE_BALANCE', 'message': 'Balance is from this morning\'s download plus bills made on this phone. Collections are not included.'},
        ],
      },
    };
  }
}
