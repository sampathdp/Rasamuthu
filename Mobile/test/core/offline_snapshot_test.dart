import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/api/api_client.dart';
import 'package:rasamuthu_erp_mobile/core/offline/offline_resolver.dart';
import 'package:rasamuthu_erp_mobile/core/providers.dart';
import 'package:rasamuthu_erp_mobile/features/products/data/product_repository.dart';
import 'package:rasamuthu_erp_mobile/features/customers/data/customer_repository.dart';

import '../support/fake_api.dart';

const _cust = '01JCUST0000000000000000001';
const _other = '01JCUST0000000000000000002';
const _prod = '01JPROD0000000000000000001';
const _unit = '01JUNIT0000000000000000001';
const _wh = '01JWH000000000000000000001';
const _list = '01JPL00000000000000000001';
const _default = '01JPL00000000000000000002';

Map<String, dynamic> _snapshot({String date = '2026-12-15'}) => {
      'generated_at': '${date}T02:00:00Z',
      'business_date': date,
      'customers': [
        {
          'id': _cust,
          'code': 'C001',
          'name': 'Lanka Stores',
          'status': 'active',
          'price_list': {'id': _list, 'code': 'RETAIL', 'name': 'Retail'},
          'category': {'id': '01JCAT0000000000000000001'},
          'credit': {'is_credit_allowed': true, 'credit_limit': '1000.00', 'credit_days': 14},
        },
        {
          'id': _other,
          'code': 'C002',
          'name': 'Kandy Mart',
          'status': 'active',
          'credit': {'is_credit_allowed': false, 'credit_limit': '0.00', 'credit_days': 0},
        },
      ],
      'customer_balances': {_cust: '400.00', _other: '0.00'},
      'products': [
        {
          'id': _prod,
          'code': 'P001',
          'name': 'Coconut Oil 1L',
          'status': 'active',
          'is_sellable': true,
          'is_stock_tracked': true,
          'base_unit': {'id': _unit, 'code': 'BTL'},
          'sales_unit': {'id': _unit, 'code': 'BTL'},
          'units': [
            {'unit': {'id': _unit, 'code': 'BTL'}, 'factor_to_base': '1', 'is_sales_unit': true},
          ],
        },
      ],
      'categories': [],
      'warehouses': [
        {'id': _wh, 'code': 'VAN1', 'name': 'Van 1', 'is_active': true, 'is_sellable_stock': true},
      ],
      'stock': [
        {'product_id': _prod, 'warehouse_id': _wh, 'unit': 'BTL', 'quantity': '20.0000'},
      ],
      'price_lists': [
        {'id': _list, 'code': 'RETAIL', 'name': 'Retail', 'currency_code': 'LKR', 'prices_include_tax': false, 'is_default': false},
        {'id': _default, 'code': 'DEFAULT', 'name': 'Default', 'currency_code': 'LKR', 'prices_include_tax': true, 'is_default': true},
      ],
      'prices': [
        {'price_list_id': _list, 'product_id': _prod, 'unit_id': _unit, 'price': '120.0000', 'minimum_price': '100.0000'},
        {'price_list_id': _default, 'product_id': _prod, 'unit_id': _unit, 'price': '150.0000', 'minimum_price': '130.0000'},
      ],
      'category_price_lists': <String, dynamic>{},
      'pricing': {'use_customer_category_price_list': false, 'fall_back_to_default_price_list': false},
      'discount_limits': [
        {'code': 'MAX10', 'product_id': null, 'customer_id': null, 'customer_category_id': null, 'max_discount_percent': '10.0000', 'max_discount_amount': null},
      ],
    };

void main() {
  late ProviderContainer container;
  late OfflineResolver resolver;

  setUp(() async {
    container = makeContainer(FakeApi());
    await container.read(snapshotStoreProvider).save(_snapshot());
    resolver = OfflineResolver(container.read(snapshotStoreProvider));
  });

  test('offline prices come from the oldest batch and move on as stock is sold', () async {
    final store = container.read(snapshotStoreProvider);
    Map<String, dynamic> layer(String price) => {
          'product_id': _prod,
          'warehouse_id': _wh,
          'quantity': '10.0000',
          'prices': [
            {'price_list_id': _list, 'unit_id': _unit, 'price': price},
          ],
        };
    await store.save({..._snapshot(), 'stock_layers': [layer('100.0000'), layer('110.0000')]});

    Future<List<String>> preview(String quantity) async {
      final answer = await OfflineResolver(store).post('sales/invoices/price-preview', {
        'customer_id': _cust,
        'warehouse_id': _wh,
        'items': [
          {'product_id': _prod, 'unit_id': _unit, 'quantity': quantity},
        ],
      });
      final parts = ((answer!['data'] as Map)['items'] as List).first as List;
      return [for (final p in parts) '${(p as Map)['quantity']}@${p['unit_price']}'];
    }

    expect(await preview('15'), ['10.0000@100.0000', '5.0000@110.0000']);

    await store.applyOfflineInvoice({
      'warehouse_id': _wh,
      'sale_type': 'cash',
      'items': [
        {'product_id': _prod, 'unit_code': 'BTL', 'quantity': '12.0000'},
      ],
    });
    expect(await preview('2'), ['2.0000@110.0000']);
  });

  test('without a saved download nothing is answered', () async {
    final empty = OfflineResolver(makeContainer(FakeApi()).read(snapshotStoreProvider));
    expect(await empty.get('master-data/customers', null), isNull);
  });

  test('the total outstanding is the sum of the saved balances', () async {
    final result = await resolver.get('master-data/customers/outstanding-summary', null);
    expect(result!['data'], {'outstanding_balance': '400.00', 'customer_count': 1});
  });

  test('saved invoices answer the dashboard and list queries', () async {
    expect(await resolver.get('sales/invoices', {'per_page': 10}), isNull);
    await container.read(snapshotStoreProvider).saveHistory({'invoices': [
      {'id': 'i1', 'invoice_number': 'INV-1', 'invoice_date': '2026-12-15', 'status': 'posted', 'payment_status': 'unpaid', 'customer': {'id': 'c1'}},
      {'id': 'i2', 'invoice_number': 'INV-2', 'invoice_date': '2026-12-10', 'status': 'posted', 'payment_status': 'paid', 'customer': {'id': 'c1'}},
    ]}..addAll({'receipts': <Map<String, dynamic>>[]}));
    final today = await resolver.get('sales/invoices', {'date_from': '2026-12-15', 'date_to': '2026-12-15'});
    expect(today!['meta']['total'], 1);
    final unpaid = await resolver.get('sales/invoices', {'payment_status': 'unpaid', 'search': 'inv-1'});
    expect((unpaid!['data'] as List).single['id'], 'i1');
    expect((await resolver.get('sales/invoices/i2', null))!['data']['invoice_number'], 'INV-2');
    expect((await resolver.get('collections/receipts', {}))!['meta']['total'], 0);
  });

  test('customer list is searchable and paged like the server', () async {
    final all = await resolver.get('master-data/customers', {'per_page': 1, 'page': 2});
    expect((all!['data'] as List).single['code'], 'C002');
    expect(all['meta']['total'], 2);
    expect(all['meta']['last_page'], 2);

    final found = await resolver.get('master-data/customers', {'search': 'kandy'});
    expect((found!['data'] as List).single['id'], _other);
  });

  test('the saved copy lists the routes of its customers and filters by one', () async {
    final data = _snapshot();
    (data['customers'] as List).first['sales_route'] = {'id': 'r1', 'code': 'R1', 'name': 'Wellawaya town'};
    await container.read(snapshotStoreProvider).save(data);

    final routes = await resolver.get('master-data/sales-routes', {});
    expect((routes!['data'] as List).single['id'], 'r1');
    final onRoute = await resolver.get('master-data/customers', {'sales_route_id': 'r1'});
    expect((onRoute!['data'] as List).single['id'], _cust);
  });

  test('price comes from the customer price list, else the default list', () async {
    final own = await resolver.get('pricing/price-lookup', {'product_id': _prod, 'unit_id': _unit, 'customer_id': _cust});
    expect(own!['data']['price']['price'], '120.0000');
    expect(own['data']['price']['minimum_price'], '100.0000');

    final fallback = await resolver.get('pricing/price-lookup', {'product_id': _prod, 'unit_id': _unit, 'customer_id': _other});
    expect(fallback!['data']['price']['price'], '150.0000');
    expect(fallback['data']['price']['prices_include_tax'], true);
  });

  test('a product without a saved price is reported as not found', () async {
    final r = await resolver.get('pricing/price-lookup', {'product_id': '01JNOPE', 'unit_id': _unit, 'customer_id': _cust});
    expect(r!['data']['found'], false);
    expect(r['data']['price'], isNull);
  });

  test('discount above the saved limit is outside limits', () async {
    final ok = await resolver.post('pricing/discount-check', {'product_id': _prod, 'customer_id': _cust, 'gross_amount': '1000.00', 'discount_percent': '10.0000'});
    expect(ok!['data']['within_limits'], true);
    final bad = await resolver.post('pricing/discount-check', {'product_id': _prod, 'customer_id': _cust, 'gross_amount': '1000.00', 'discount_percent': '12.5000'});
    expect(bad!['data']['within_limits'], false);
    expect(bad['data']['discount_amount'], '125.00');
    expect(bad['data']['limits_configured'], true);
  });

  test('credit check uses the saved balance', () async {
    final ok = await resolver.get('commercial/customers/$_cust/credit-check', {'amount': '500.00'});
    expect(ok!['data']['decision'], 'allowed');
    expect(ok['data']['available_credit'], '600.00');
    final over = await resolver.get('commercial/customers/$_cust/credit-check', {'amount': '700.00'});
    expect(over!['data']['decision'], 'requires_override');
    final none = await resolver.get('commercial/customers/$_other/credit-check', {'amount': '10.00'});
    expect(none!['data']['decision'], 'not_allowed');
  });

  test('an offline invoice reduces saved stock and, on credit, raises the balance', () async {
    final store = container.read(snapshotStoreProvider);
    await store.applyOfflineInvoice({
      'customer_id': _cust,
      'warehouse_id': _wh,
      'sale_type': 'credit',
      'items': [
        {'product_id': _prod, 'unit_code': 'BTL', 'quantity': '5.0000'},
      ],
    }, netTotal: '600.00');

    final stock = await resolver.get('inventory/balances', {'product_id': _prod, 'warehouse_id': _wh});
    expect((stock!['data'] as List).single['quantity'], '15.0000');
    final credit = await resolver.get('commercial/customers/$_cust/credit-check', {'amount': '0.00'});
    expect(credit!['data']['outstanding_balance'], '1000.00');
  });

  test('repositories fall back to the saved copy when the network fails', () async {
    final api = FakeApi()
      ..on('GET', 'master-data/customers', (_) => const FakeReply.network())
      ..on('GET', 'pricing/price-lookup', (_) => const FakeReply.network());
    final offlineContainer = makeContainer(api, overrides: [
      apiClientProvider.overrideWith((ref) {
        final r = OfflineResolver(ref.watch(snapshotStoreProvider));
        return ApiClient(baseUrl: 'http://erp.test/api/v1', tokenProvider: () async => 't', adapter: api)
          ..offlineGet = r.get
          ..offlinePost = r.post;
      }),
    ]);
    await offlineContainer.read(snapshotStoreProvider).save(_snapshot());

    final page = await offlineContainer.read(customerRepositoryProvider).list(search: 'lanka');
    expect(page.items.single.code, 'C001');
    expect(page.total, 1);

    final price = await offlineContainer.read(productRepositoryProvider).priceLookup(_prod, unitId: _unit, customerId: _cust);
    expect(price.found, true);
    expect(price.price, '120.0000');
  });

  test('profile and download are removed on clear', () async {
    final store = container.read(snapshotStoreProvider);
    await store.saveProfile({'user': {'id': 'u1'}});
    expect(await store.loadProfile(), isNotNull);
    expect(await store.hasData, true);
    await store.clear();
    expect(await store.loadProfile(), isNull);
    expect(await store.hasData, false);
  });
}
