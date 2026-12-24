import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/data/auth_models.dart';
import 'package:rasamuthu_erp_mobile/features/customers/data/customer_models.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/application/invoice_draft_controller.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_outbox.dart';
import 'package:rasamuthu_erp_mobile/features/location/application/tracking_controller.dart';
import 'package:rasamuthu_erp_mobile/features/products/data/product_models.dart';

import '../support/fake_api.dart';
import '../support/fake_location.dart';

Future<void> settleDraft(ProviderContainer c) async {
  await Future<void>.delayed(const Duration(milliseconds: 5));
  await waitFor(() {
    final d = c.read(invoiceDraftProvider);
    return !d.anyLoading && d.lines.every((l) => !l.stock.isLoading && !l.tax.isLoading);
  });
}


ProviderContainer _container(FakeApi api, {Set<String>? permissions}) {
  final c = makeContainer(api, overrides: [locationPlatformProvider.overrideWithValue(FakeLocationPlatform())]);
  c.read(sessionProvider.notifier).state = SessionState(
    status: SessionStatus.authenticated,
    permissions: permissions ?? repPermissions.toSet(),
    device: DeviceApproval.active,
  );
  c.listen(invoiceDraftProvider, (_, _) {});
  return c;
}

void _stubPricing(FakeApi api, {String price = '130.0000', String minimumPrice = '0.0000', bool withinLimits = true}) {
  api.reply('GET', 'pricing/price-lookup', 200, {
    'data': {
      'found': true,
      'unit': {'id': 'u', 'code': 'BTL'},
      'price': {'price': price, 'minimum_price': minimumPrice, 'currency_code': 'LKR', 'prices_include_tax': false},
    }
  });
  api.reply('GET', 'inventory/balances', 200, page([
    {'product_id': 'p', 'warehouse_id': 'w', 'unit': 'BTL', 'quantity': '5.0000'}
  ]));
  api.on('POST', 'pricing/discount-check', (r) {
    final gross = r.json['gross_amount'] as String;
    return FakeReply(200, {
      'data': {
        'gross_amount': gross,
        'discount_amount': '39.00',
        'discount_percent': r.json['discount_percent'],
        'limits_configured': true,
        'within_limits': withinLimits,
        'applicable_limits': [
          {'max_discount_percent': '5.0000', 'max_discount_amount': null}
        ],
        'can_override': false,
      }
    });
  });
  api.reply('GET', 'commercial/customers/01JCUST0000000000000000001/credit-check', 200, {
    'data': {'decision': 'allowed', 'is_credit_allowed': true, 'credit_limit': '50000.00', 'available_credit': '40000.00', 'warnings': []}
  });
}

const _warehouse = Warehouse(id: '01JWH000000000000000000001', code: 'VAN1', name: 'Van 1', isSellableStock: true);

void main() {
  setUp(() => SharedPreferences.setMockInitialValues({}));

  test('price comes from the backend; preview totals use server price x quantity', () async {
    final api = FakeApi();
    _stubPricing(api);
    final c = _container(api);
    final ctrl = c.read(invoiceDraftProvider.notifier);

    ctrl.setCustomer(Customer.fromJson(customerJson()));
    ctrl.setWarehouse(_warehouse);
    ctrl.addProduct(Product.fromJson(productJson()));
    await settleDraft(c);
    ctrl.updateQuantity(c.read(invoiceDraftProvider).lines.single.key, '3');
    await settleDraft(c);

    final d = c.read(invoiceDraftProvider);
    final lookup = api.calls('GET', 'pricing/price-lookup').last.query;
    expect(lookup['customer_id'], '01JCUST0000000000000000001');
    expect(lookup['unit_id'], '01JUNIT000000000000000000B');
    expect(d.grossPreview!.toFixed(2), '390.00');
    expect(d.netPreview!.toFixed(2), '390.00');
    expect(d.lines.single.warnings, isEmpty);
    expect(d.canSubmit, isTrue);
  });

  test('stock lower than the quantity shows a warning but the server decides', () async {
    final api = FakeApi();
    _stubPricing(api);
    final c = _container(api);
    final ctrl = c.read(invoiceDraftProvider.notifier);
    ctrl.setCustomer(Customer.fromJson(customerJson()));
    ctrl.setWarehouse(_warehouse);
    ctrl.addProduct(Product.fromJson(productJson()));
    await settleDraft(c);
    ctrl.updateQuantity(c.read(invoiceDraftProvider).lines.single.key, '8');
    await settleDraft(c);
    expect(c.read(invoiceDraftProvider).lines.single.warnings.single, contains('Only 5 BTL'));
    expect(c.read(invoiceDraftProvider).canSubmit, isTrue);
  });

  test('discount over the configured limit blocks submission', () async {
    final api = FakeApi();
    _stubPricing(api, withinLimits: false);
    final c = _container(api);
    final ctrl = c.read(invoiceDraftProvider.notifier);
    ctrl.setCustomer(Customer.fromJson(customerJson()));
    ctrl.setWarehouse(_warehouse);
    ctrl.addProduct(Product.fromJson(productJson()));
    await settleDraft(c);
    ctrl.updateDiscount(c.read(invoiceDraftProvider).lines.single.key, '30');
    await settleDraft(c);

    final d = c.read(invoiceDraftProvider);
    expect(api.calls('POST', 'pricing/discount-check'), isNotEmpty);
    expect(d.lines.single.problems.join(), contains('exceeds the allowed limit'));
    expect(d.canSubmit, isFalse);
  });

  test('invalid quantity and missing price block submission', () async {
    final api = FakeApi();
    _stubPricing(api);
    api.reply('GET', 'pricing/price-lookup', 200, {'data': {'found': false, 'price': null}});
    final c = _container(api);
    final ctrl = c.read(invoiceDraftProvider.notifier);
    ctrl.setCustomer(Customer.fromJson(customerJson()));
    ctrl.setWarehouse(_warehouse);
    ctrl.addProduct(Product.fromJson(productJson()));
    await settleDraft(c);
    ctrl.updateQuantity(c.read(invoiceDraftProvider).lines.single.key, '0');
    await settleDraft(c);
    final problems = c.read(invoiceDraftProvider).problems.join(' ');
    expect(problems, contains('quantity greater than zero'));
    expect(problems, contains('No selling price'));
  });

  test('credit sale is blocked for a customer without credit', () async {
    final api = FakeApi();
    _stubPricing(api);
    final c = _container(api);
    final ctrl = c.read(invoiceDraftProvider.notifier);
    ctrl.setCustomer(Customer.fromJson(customerJson(credit: false)));
    ctrl.setSaleType(SaleType.credit);
    expect(c.read(invoiceDraftProvider).problems, contains('This customer is not allowed credit sales.'));
  });

  test('payload matches the sales_invoice sync contract and carries no prices', () async {
    final api = FakeApi();
    _stubPricing(api);
    final c = _container(api);
    final ctrl = c.read(invoiceDraftProvider.notifier);
    ctrl.setCustomer(Customer.fromJson(customerJson()));
    ctrl.setWarehouse(_warehouse);
    ctrl.addProduct(Product.fromJson(productJson()));
    await settleDraft(c);
    ctrl.updateQuantity(c.read(invoiceDraftProvider).lines.single.key, '2.5');
    ctrl.updateDiscount(c.read(invoiceDraftProvider).lines.single.key, '3');
    await settleDraft(c);

    final p = ctrl.buildPayload(latitude: 6.7341234567, longitude: 81.1012345678);
    expect(p['customer_id'], '01JCUST0000000000000000001');
    expect(p['warehouse_id'], '01JWH000000000000000000001');
    expect(p['sale_type'], 'cash');
    expect(p['invoice_date'], matches(RegExp(r'^\d{4}-\d{2}-\d{2}$')));
    expect(p['latitude'], 6.7341235);
    final item = (p['items'] as List).single as Map;
    expect(item, {'product_id': '01JPROD0000000000000000001', 'unit_code': 'BTL', 'quantity': '2.5000', 'discount_percent': '3.0000', 'is_free_issue': false});
    expect(item.containsKey('unit_price'), isFalse);
  });

  test('double tap on submit sends one invoice only (duplicate submission protection)', () async {
    final api = FakeApi();
    _stubPricing(api);
    api.on('POST', 'mobile/sync', (r) {
      final id = ((r.json['items'] as List).single as Map)['client_transaction_id'];
      return FakeReply(200, {
        'data': {
          'results': [
            {'client_transaction_id': id, 'status': 'processed', 'server_reference': 'INV-1', 'server_id': '01JINV00000000000000000001'}
          ]
        }
      });
    });
    final c = _container(api);
    final ctrl = c.read(invoiceDraftProvider.notifier);
    ctrl.setCustomer(Customer.fromJson(customerJson()));
    ctrl.setWarehouse(_warehouse);
    ctrl.addProduct(Product.fromJson(productJson()));
    await settleDraft(c);

    final results = await Future.wait([ctrl.submit(), ctrl.submit()]);

    expect(results.whereType<Object>(), hasLength(1));
    expect(api.calls('POST', 'mobile/sync'), hasLength(1));
    expect(await c.read(invoiceOutboxProvider).list(), hasLength(1));
    expect(results.first!.confirmed, isTrue);
  });

  test('creating the same invoice again while the first is unconfirmed is refused unless confirmed', () async {
    final api = FakeApi();
    _stubPricing(api);
    var sync = 0;
    api.on('POST', 'mobile/sync', (r) {
      sync++;
      // The first invoice never gets an answer (the phone left the signal); later sends succeed.
      if (sync == 1) return const FakeReply.network();
      final id = ((r.json['items'] as List).single as Map)['client_transaction_id'];
      return FakeReply(200, {
        'data': {
          'results': [
            {'client_transaction_id': id, 'status': 'processed', 'server_reference': 'INV-$sync', 'server_id': '01JINV0000000000000000000$sync'}
          ]
        }
      });
    });
    final c = _container(api);
    final ctrl = c.read(invoiceDraftProvider.notifier);
    ctrl.setCustomer(Customer.fromJson(customerJson()));
    ctrl.setWarehouse(_warehouse);
    ctrl.addProduct(Product.fromJson(productJson()));
    await settleDraft(c);

    final first = await ctrl.submit();
    expect(first!.unconfirmed, isTrue);

    await expectLater(ctrl.submit(), throwsA(isA<DuplicateInvoiceException>()));
    expect(c.read(invoiceDraftProvider).submitting, isFalse);
    expect(await c.read(invoiceOutboxProvider).list(), hasLength(1));

    final second = await ctrl.submit(allowDuplicate: true);
    expect(second!.confirmed, isTrue);
    expect(await c.read(invoiceOutboxProvider).list(), hasLength(2));
  });

  test('a representative allowed to override prices can type a unit price; it is sent to the server', () async {
    final api = FakeApi();
    _stubPricing(api, minimumPrice: '100.0000');
    final c = _container(api, permissions: {...repPermissions, Perm.pricesOverride});
    final ctrl = c.read(invoiceDraftProvider.notifier);
    ctrl.setCustomer(Customer.fromJson(customerJson()));
    ctrl.setWarehouse(_warehouse);
    ctrl.addProduct(Product.fromJson(productJson()));
    await settleDraft(c);
    final key = c.read(invoiceDraftProvider).lines.single.key;
    ctrl.updateQuantity(key, '3');
    ctrl.updatePrice(key, '120');
    await settleDraft(c);

    final d = c.read(invoiceDraftProvider);
    expect(d.grossPreview!.toFixed(2), '360.00');
    expect(d.canSubmit, isTrue);
    final items = ctrl.buildPayload()['items'] as List;
    expect((items.single as Map)['unit_price'], '120.0000');

    ctrl.updatePrice(key, '90');
    await settleDraft(c);
    expect(c.read(invoiceDraftProvider).lines.single.problems.single, contains('below the minimum'));
    expect(c.read(invoiceDraftProvider).canSubmit, isFalse);

    ctrl.updatePrice(key, '');
    await settleDraft(c);
    expect(c.read(invoiceDraftProvider).grossPreview!.toFixed(2), '390.00');
    expect(((ctrl.buildPayload()['items'] as List).single as Map).containsKey('unit_price'), isFalse);
  });

  test('a product rule adds free goods for every full buy quantity', () async {
    final api = FakeApi();
    _stubPricing(api);
    final c = _container(api);
    final ctrl = c.read(invoiceDraftProvider.notifier);
    ctrl.setCustomer(Customer.fromJson(customerJson()));
    ctrl.setWarehouse(_warehouse);
    final json = productJson();
    ctrl.addProduct(Product.fromJson({
      ...json,
      'free_issue': {
        'code': 'FI-TEST',
        'buy_quantity': '10.0000',
        'free_quantity': '1.0000',
        'free_product': {'id': json['id'], 'code': json['code'], 'name': json['name']},
        'free_unit': json['base_unit'],
        'free_product_available': true,
        'valid_from': '2020-01-01',
        'valid_to': null,
      },
    }));
    final key = c.read(invoiceDraftProvider).lines.single.key;

    ctrl.updateQuantity(key, '9');
    await settleDraft(c);
    expect(c.read(invoiceDraftProvider).freeIssues, isEmpty);
    expect((ctrl.buildPayload()['items'] as List).length, 1);

    ctrl.updateQuantity(key, '25');
    await settleDraft(c);
    expect(c.read(invoiceDraftProvider).freeIssues.single.quantity.toFixed(4), '2.0000');
    final free = (ctrl.buildPayload()['items'] as List).last as Map;
    expect(free['quantity'], '2.0000');
    expect(free['is_free_issue'], isTrue);
    expect(free['free_issue_scheme_code'], 'FI-TEST');

    // The free goods leave the same stock: 25 sold and 2 free need 27.
    ctrl.updateQuantity(key, '25');
    final draft = c.read(invoiceDraftProvider);
    final line = draft.lines.single;
    expect(draft.freeQuantityOf(line.product.id).toFixed(4), '2.0000');
    expect(line.warningsWith(draft.freeQuantityOf(line.product.id)).single, contains('27 needed with the free issue'));
  });

  test('without the override permission the price cannot be changed', () async {
    final api = FakeApi();
    _stubPricing(api);
    final c = _container(api);
    final ctrl = c.read(invoiceDraftProvider.notifier);
    ctrl.setCustomer(Customer.fromJson(customerJson()));
    ctrl.setWarehouse(_warehouse);
    ctrl.addProduct(Product.fromJson(productJson()));
    await settleDraft(c);
    ctrl.updatePrice(c.read(invoiceDraftProvider).lines.single.key, '1');
    await settleDraft(c);

    expect(c.read(invoiceDraftProvider).lines.single.hasPriceOverride, isFalse);
    expect(((ctrl.buildPayload()['items'] as List).single as Map).containsKey('unit_price'), isFalse);
  });
}
