// Returns and payments on an invoice built on the phone.
// Case ids (M1..M16) refer to Mobile/docs/INVOICE_RETURN_PAYMENT_TEST_PLAN.md.
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:rasamuthu_erp_mobile/core/offline/snapshot_controller.dart';
import 'package:rasamuthu_erp_mobile/core/providers.dart';
import 'package:rasamuthu_erp_mobile/core/utils/decimal.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/data/auth_models.dart';
import 'package:rasamuthu_erp_mobile/features/collections/data/collection_models.dart';
import 'package:rasamuthu_erp_mobile/features/customers/data/customer_models.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/application/invoice_draft_controller.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/data/invoice_outbox.dart';
import 'package:rasamuthu_erp_mobile/features/location/application/tracking_controller.dart';
import 'package:rasamuthu_erp_mobile/features/products/data/product_models.dart';

import '../support/fake_api.dart';
import '../support/fake_location.dart';

const _customerId = '01JCUST0000000000000000001';
const _otherCustomerId = '01JCUST0000000000000000002';
const _soldId = '01JPROD0000000000000000001';
const _returnedId = '01JPROD0000000000000000002';
const _warehouse = Warehouse(id: '01JWH000000000000000000001', code: 'VAN1', name: 'Van 1', isSellableStock: true);

const _cash = PaymentMethod(code: 'CASH', name: 'Cash', methodType: 'cash');
const _cheque = PaymentMethod(code: 'CHEQUE', name: 'Cheque', methodType: 'cheque', requiresReference: true);
const _float = CollectionAccount(id: '01JACC0000000000000000001', code: '1030', name: 'Van float', kind: 'cash', isOwnFloat: true);

DraftPayment _pay(String amount, {PaymentMethod method = _cash, String reference = '', String? chequeDate}) =>
    DraftPayment(method: method, account: _float, amount: Dec.parse(amount), reference: reference, chequeDate: chequeDate);

/// Every product costs LKR 130.00 a bottle. [includesTax] decides whether the final total is
/// known without a tax preview; [failReturnPrice] makes the returned product's lookup fail.
void _stub(FakeApi api, {bool includesTax = true, bool failReturnPrice = false}) {
  api.on('GET', 'pricing/price-lookup', (r) {
    if (failReturnPrice && r.query['product_id'] == _returnedId) return const FakeReply(500, {'message': 'Server error'});
    return FakeReply(200, {
      'data': {
        'found': true,
        'unit': {'id': 'u', 'code': 'BTL'},
        'price': {'price': '130.0000', 'minimum_price': '0.0000', 'currency_code': 'LKR', 'prices_include_tax': includesTax},
      }
    });
  });
  api.reply('GET', 'inventory/balances', 200, page([
    {'product_id': _soldId, 'warehouse_id': _warehouse.id, 'unit': 'BTL', 'quantity': '50.0000'}
  ]));
  for (final id in [_customerId, _otherCustomerId]) {
    api.reply('GET', 'commercial/customers/$id/credit-check', 200, {
      'data': {'decision': 'allowed', 'is_credit_allowed': true, 'credit_limit': '50000.00', 'available_credit': '40000.00', 'warnings': []}
    });
  }
}

ProviderContainer _container(FakeApi api, {Set<String>? permissions}) {
  final c = makeContainer(api, overrides: [locationPlatformProvider.overrideWithValue(FakeLocationPlatform())]);
  c.read(sessionProvider.notifier).state = SessionState(
    status: SessionStatus.authenticated,
    permissions: permissions ?? {...repPermissions, 'sales.returns.create'},
    device: DeviceApproval.active,
  );
  c.listen(invoiceDraftProvider, (_, _) {});
  return c;
}

Future<void> _settle(ProviderContainer c) async {
  await Future<void>.delayed(const Duration(milliseconds: 5));
  await waitFor(() {
    final d = c.read(invoiceDraftProvider);
    return !d.anyLoading && d.lines.every((l) => !l.stock.isLoading && !l.tax.isLoading) && d.returns.every((r) => !r.price.isLoading);
  });
}

Product _sold() => Product.fromJson(productJson(id: _soldId));
Product _returned() => Product.fromJson({...productJson(id: _returnedId, name: 'Rasamuthu Kithul Jaggery 500g'), 'code': 'P002'});

/// A draft with 2 bottles sold (LKR 260.00), ready to submit.
Future<(ProviderContainer, InvoiceDraftController)> _draft(FakeApi api, {SaleType saleType = SaleType.credit, Set<String>? permissions}) async {
  final c = _container(api, permissions: permissions);
  final ctrl = c.read(invoiceDraftProvider.notifier);
  ctrl.setCustomer(Customer.fromJson(customerJson()));
  ctrl.setWarehouse(_warehouse);
  ctrl.setSaleType(saleType);
  ctrl.addProduct(_sold());
  await _settle(c);
  ctrl.updateQuantity(c.read(invoiceDraftProvider).lines.single.key, '2');
  await _settle(c);
  return (c, ctrl);
}

String? _fixed(Dec? v) => v?.toFixed(2);

void main() {
  setUp(() => SharedPreferences.setMockInitialValues({}));

  group('returns', () {
    test('M1 a return is valued at price x quantity and deducted from the invoice', () async {
      final api = FakeApi();
      _stub(api);
      final (c, ctrl) = await _draft(api, saleType: SaleType.cash);
      ctrl.addReturn(_returned());
      await _settle(c);

      final d = c.read(invoiceDraftProvider);
      expect(_fixed(d.returns.single.valuePreview), '130.00');
      expect(_fixed(d.netPreview), '260.00');
      expect(_fixed(d.returnPreview), '130.00');
      expect(_fixed(d.payablePreview), '130.00');
      expect(d.canSubmit, isTrue);
    });

    test('M2 a return worth more than the invoice brings the total to zero, never below, and still saves', () async {
      final api = FakeApi();
      _stub(api);
      final (c, ctrl) = await _draft(api, saleType: SaleType.cash);
      ctrl.addReturn(_returned());
      await _settle(c);
      ctrl.updateReturn(c.read(invoiceDraftProvider).returns.single.key, quantityText: '5');

      final d = c.read(invoiceDraftProvider);
      expect(_fixed(d.returnPreview), '650.00');
      expect(_fixed(d.payablePreview), '0.00');
      expect(d.canSubmit, isTrue);
    });

    test('M3 a return without a quantity blocks saving and says why', () async {
      final api = FakeApi();
      _stub(api);
      final (c, ctrl) = await _draft(api);
      ctrl.addReturn(_returned());
      await _settle(c);
      final key = c.read(invoiceDraftProvider).returns.single.key;

      for (final text in ['', '0', '-1', 'abc']) {
        ctrl.updateReturn(key, quantityText: text);
        final d = c.read(invoiceDraftProvider);
        expect(d.problems, contains('Return P002: Enter the returned quantity.'), reason: 'quantity "$text"');
        expect(d.canSubmit, isFalse);
      }
      ctrl.updateReturn(key, quantityText: '1.5');
      expect(c.read(invoiceDraftProvider).canSubmit, isTrue);
    });

    test('M4 a typed credit price must be a positive amount', () async {
      final api = FakeApi();
      _stub(api);
      final (c, ctrl) = await _draft(api, permissions: {...repPermissions, 'sales.returns.create', 'sales.prices.override'});
      ctrl.addReturn(_returned());
      await _settle(c);
      final key = c.read(invoiceDraftProvider).returns.single.key;

      ctrl.updateReturn(key, priceText: '0');
      expect(c.read(invoiceDraftProvider).problems, contains('Return P002: Enter a credit price greater than zero.'));
      ctrl.updateReturn(key, priceText: '100');
      final d = c.read(invoiceDraftProvider);
      expect(d.canSubmit, isTrue);
      expect(_fixed(d.returnPreview), '100.00');
    });

    test('M5 the same product cannot be returned twice on one invoice', () async {
      final api = FakeApi();
      _stub(api);
      final (c, ctrl) = await _draft(api);
      ctrl.addReturn(_returned());
      ctrl.addReturn(_returned());
      await _settle(c);
      expect(c.read(invoiceDraftProvider).returns, hasLength(1));
    });

    test('M6 a failed return price lookup does not block; the return counts zero in the preview', () async {
      final api = FakeApi();
      _stub(api, failReturnPrice: true);
      final (c, ctrl) = await _draft(api);
      ctrl.addReturn(_returned());
      await _settle(c);

      final d = c.read(invoiceDraftProvider);
      expect(d.returns.single.price.error, isNotNull);
      expect(d.returns.single.valuePreview, isNull);
      expect(_fixed(d.returnPreview), '0.00');
      expect(d.canSubmit, isTrue);
    });

    test('M16 removing a return restores the total', () async {
      final api = FakeApi();
      _stub(api);
      final (c, ctrl) = await _draft(api);
      ctrl.addReturn(_returned());
      await _settle(c);
      ctrl.removeReturn(c.read(invoiceDraftProvider).returns.single.key);
      expect(_fixed(c.read(invoiceDraftProvider).payablePreview), '260.00');
    });
  });

  group('payments', () {
    test('M7 a part payment leaves the rest on credit and nothing is kept as extra', () async {
      final api = FakeApi();
      _stub(api);
      final (c, ctrl) = await _draft(api);
      ctrl.addPayment(_pay('100'));

      final d = c.read(invoiceDraftProvider);
      expect(_fixed(d.paidPreview), '100.00');
      expect(_fixed(d.balancePreview), '160.00');
      expect(d.excessPreview, isNull);
      expect(d.canSubmit, isTrue);
    });

    test('M8 paying more than the invoice is allowed; the extra is shown as customer credit', () async {
      final api = FakeApi();
      _stub(api);
      final (c, ctrl) = await _draft(api);
      ctrl.addPayment(_pay('200'));
      ctrl.addPayment(_pay('100', method: _cheque, reference: '445566', chequeDate: '2026-12-30'));

      final d = c.read(invoiceDraftProvider);
      expect(_fixed(d.balancePreview), '0.00');
      expect(_fixed(d.excessPreview), '40.00');
      expect(d.problems, isEmpty);
      expect(d.canSubmit, isTrue);
    });

    test('M9 full payment first, then a return (the reported lock) still saves; the return value becomes credit', () async {
      final api = FakeApi();
      _stub(api);
      final (c, ctrl) = await _draft(api);
      ctrl.addPayment(_pay('260'));
      expect(c.read(invoiceDraftProvider).excessPreview, isNull);

      ctrl.addReturn(_returned());
      await _settle(c);

      final d = c.read(invoiceDraftProvider);
      expect(_fixed(d.payablePreview), '130.00');
      expect(_fixed(d.excessPreview), '130.00');
      expect(d.problems, isEmpty);
      expect(d.canSubmit, isTrue);
    });

    test('M10 without a known tax figure no extra is shown, and saving is still allowed', () async {
      final api = FakeApi();
      _stub(api, includesTax: false);
      final (c, ctrl) = await _draft(api);
      ctrl.addPayment(_pay('500'));

      final d = c.read(invoiceDraftProvider);
      expect(d.taxPreview, isNull);
      expect(d.excessPreview, isNull);
      expect(d.canSubmit, isTrue);
    });

    test('M11 payments are kept but not sent when the sale is switched to cash', () async {
      final api = FakeApi();
      _stub(api);
      final (c, ctrl) = await _draft(api);
      ctrl.addPayment(_pay('100'));
      ctrl.setSaleType(SaleType.cash);
      await _settle(c);

      var d = c.read(invoiceDraftProvider);
      expect(d.creditPayments, isEmpty);
      expect(_fixed(d.paidPreview), '0.00');
      expect(d.excessPreview, isNull);
      expect(ctrl.buildPayload().containsKey('payments'), isFalse);

      ctrl.setSaleType(SaleType.credit);
      await _settle(c);
      d = c.read(invoiceDraftProvider);
      expect(d.creditPayments, hasLength(1));
    });

    test('M12 changing to another customer drops the payments; the same customer keeps them', () async {
      final api = FakeApi();
      _stub(api);
      final (c, ctrl) = await _draft(api);
      ctrl.addPayment(_pay('100'));

      ctrl.setCustomer(Customer.fromJson(customerJson()));
      await _settle(c);
      expect(c.read(invoiceDraftProvider).payments, hasLength(1));

      ctrl.setCustomer(Customer.fromJson(customerJson(id: _otherCustomerId, name: 'Other Stores')));
      await _settle(c);
      expect(c.read(invoiceDraftProvider).payments, isEmpty);
    });

    test('M16 removing a payment clears the extra', () async {
      final api = FakeApi();
      _stub(api);
      final (c, ctrl) = await _draft(api);
      ctrl.addPayment(_pay('300'));
      expect(_fixed(c.read(invoiceDraftProvider).excessPreview), '40.00');
      ctrl.removePayment(c.read(invoiceDraftProvider).payments.single.key);
      final d = c.read(invoiceDraftProvider);
      expect(d.excessPreview, isNull);
      expect(_fixed(d.balancePreview), '260.00');
    });
  });

  test('M13 payload carries returns and payments in the sync contract format', () async {
    final api = FakeApi();
    _stub(api);
    final (c, ctrl) = await _draft(api, permissions: {...repPermissions, 'sales.returns.create', 'sales.prices.override'});
    ctrl.addReturn(_returned());
    ctrl.addReturn(Product.fromJson({...productJson(id: '01JPROD0000000000000000003'), 'code': 'P003'}));
    await _settle(c);
    final returns = c.read(invoiceDraftProvider).returns;
    ctrl.updateReturn(returns[0].key, quantityText: '1.25', condition: 'damaged');
    ctrl.updateReturn(returns[1].key, priceText: '99.5', condition: 'expired');
    ctrl.addPayment(_pay('50'));
    ctrl.addPayment(_pay('60.5', method: _cheque, reference: '445566', chequeDate: '2026-12-30'));

    final p = ctrl.buildPayload();
    expect(p['sale_type'], 'credit');
    expect(p['returns'], [
      {'product_id': _returnedId, 'unit_code': 'BTL', 'quantity': '1.2500', 'stock_condition': 'damaged'},
      {'product_id': '01JPROD0000000000000000003', 'unit_code': 'BTL', 'quantity': '1.0000', 'unit_price': '99.5000', 'stock_condition': 'expired'},
    ]);
    expect(p['payments'], [
      {'payment_method_code': 'CASH', 'cash_bank_account_id': _float.id, 'amount': '50.00'},
      {'payment_method_code': 'CHEQUE', 'cash_bank_account_id': _float.id, 'amount': '60.50', 'reference': '445566', 'cheque_date': '2026-12-30'},
    ]);
  });

  group('offline balances', () {
    Future<ProviderContainer> submitUnconfirmed(FakeApi api) async {
      _stub(api);
      api.on('POST', 'mobile/sync', (_) => const FakeReply.network());
      final (c, ctrl) = await _draft(api);
      await c.read(snapshotStoreProvider).save({'business_date': '2026-12-23', 'customer_balances': {_customerId: '1000.00'}});
      ctrl.addReturn(_returned());
      await _settle(c);
      ctrl.addPayment(_pay('200'));
      final outcome = await ctrl.submit();
      expect(outcome!.unconfirmed, isTrue);
      return c;
    }

    test('M14 an unconfirmed invoice moves the saved balance by the net less returns less payments', () async {
      final c = await submitUnconfirmed(FakeApi());
      // 1000 + (260 - 130) - 200: the extra 70 already counts in the customer's favour.
      final balances = await c.read(snapshotStoreProvider).map('customer_balances');
      expect(balances[_customerId], '930.00');
      final entry = (await c.read(invoiceOutboxProvider).list()).single;
      expect(entry.summary['owed_preview'], '130.00');
    });

    test('M15 a fresh snapshot re-applies the waiting invoice with the same amount', () async {
      final api = FakeApi();
      final c = await submitUnconfirmed(api);
      api.reply('GET', 'mobile/snapshot', 200, {
        'data': {'business_date': '2026-12-23', 'customer_balances': {_customerId: '1000.00'}}
      });

      expect(await c.read(snapshotControllerProvider.notifier).refresh(force: true), isTrue);

      final balances = await c.read(snapshotStoreProvider).map('customer_balances');
      expect(balances[_customerId], '930.00');
    });
  });
}
