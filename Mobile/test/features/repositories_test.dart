import 'package:flutter_test/flutter_test.dart';
import 'package:wellawaya_erp_mobile/core/errors/api_exception.dart';
import 'package:wellawaya_erp_mobile/features/customers/data/customer_repository.dart';
import 'package:wellawaya_erp_mobile/features/invoices/data/invoice_models.dart';
import 'package:wellawaya_erp_mobile/features/invoices/data/invoice_repository.dart';
import 'package:wellawaya_erp_mobile/features/products/data/product_repository.dart';

import '../support/fake_api.dart';

void main() {
  group('customers', () {
    test('list sends search and paging, parses resource and meta', () async {
      final api = FakeApi();
      api.reply('GET', 'master-data/customers', 200, page([customerJson()], page: 1, last: 3, total: 61));
      final repo = makeContainer(api).read(customerRepositoryProvider);

      final result = await repo.list(page: 1, search: '0551', status: 'active');

      final q = api.requests.single.query;
      expect(q['search'], '0551');
      expect(q['status'], 'active');
      expect(q['per_page'], 25);
      expect(result.total, 61);
      expect(result.hasMore, isTrue);
      final c = result.items.single;
      expect(c.code, 'C001');
      expect(c.isCreditAllowed, isTrue);
      expect(c.creditLimit, '50000.00');
      expect(c.primaryAddress!.city, 'Wellawaya');
      expect(c.hasCoordinates, isFalse);
    });

    test('detail, summary and credit check', () async {
      final api = FakeApi();
      const id = '01JCUST0000000000000000001';
      api.reply('GET', 'master-data/customers/$id', 200, {'data': customerJson()});
      api.reply('GET', 'master-data/customers/$id/transactions', 200, {
        'data': {
          'outstanding_balance': '12500.00',
          'invoice_count': 8,
          'open_invoice_count': 2,
          'receipt_count': 5,
          'last_invoice': {'invoice_number': 'INV-1', 'invoice_date': '2026-12-01'},
          'last_receipt': null,
        }
      });
      api.reply('GET', 'commercial/customers/$id/credit-check', 200, {
        'data': {
          'decision': 'requires_override',
          'is_credit_allowed': true,
          'credit_limit': '50000.00',
          'available_credit': '0.00',
          'can_override': false,
          'warnings': [
            {'code': 'CREDIT_LIMIT_ZERO', 'message': 'Credit is allowed but the credit limit is zero.'}
          ],
        }
      });
      final repo = makeContainer(api).read(customerRepositoryProvider);

      final c = await repo.get(id);
      final s = await repo.summary(id);
      final cc = await repo.creditCheck(id, amount: '1000.00');

      expect(c.name, 'Lanka Stores');
      expect(s.outstandingBalance, '12500.00');
      expect(s.openInvoiceCount, 2);
      expect(cc.decision, 'requires_override');
      expect(cc.warnings.single, contains('credit limit is zero'));
      expect(api.calls('GET', 'commercial/customers/$id/credit-check').single.query['amount'], '1000.00');
    });

    test('a customer of another representative answers 404 (backend scope)', () async {
      final api = FakeApi();
      final repo = makeContainer(api).read(customerRepositoryProvider);
      await expectLater(repo.get('01JOTHER00000000000000000'), throwsA(isA<ApiException>().having((e) => e.kind, 'kind', ApiFailureKind.notFound)));
    });
  });

  group('products and pricing', () {
    test('product search sends query and ignores cost fields', () async {
      final api = FakeApi();
      api.reply('GET', 'master-data/products', 200, page([productJson()]));
      final repo = makeContainer(api).read(productRepositoryProvider);

      final result = await repo.list(search: 'treacle', sellableOnly: true);

      expect(api.requests.single.query['search'], 'treacle');
      expect(api.requests.single.query['is_sellable'], 1);
      final p = result.items.single;
      expect(p.invoiceUnit!.code, 'BTL');
      expect(p.taxCategory!.code, 'STD');
    });

    test('price lookup uses the backend pricing service', () async {
      final api = FakeApi();
      api.reply('GET', 'pricing/price-lookup', 200, {
        'data': {
          'found': true,
          'unit': {'id': 'u', 'code': 'BTL', 'name': 'Bottle'},
          'price_list': {'id': 'pl', 'code': 'RETAIL', 'name': 'Retail'},
          'price': {'price': '130.0000', 'minimum_price': '120.0000', 'currency_code': 'LKR', 'prices_include_tax': false},
          'rule': 'default_price_list',
          'explanation': 'The default price list was used.',
        }
      });
      final repo = makeContainer(api).read(productRepositoryProvider);

      final p = await repo.priceLookup('01JPROD0000000000000000001', customerId: '01JCUST0000000000000000001');

      expect(p.found, isTrue);
      expect(p.price, '130.0000');
      expect(api.requests.single.query['customer_id'], '01JCUST0000000000000000001');
    });

    test('missing price is reported as not found, never substituted', () async {
      final api = FakeApi();
      api.reply('GET', 'pricing/price-lookup', 200, {'data': {'found': false, 'price': null}});
      final repo = makeContainer(api).read(productRepositoryProvider);
      final p = await repo.priceLookup('x');
      expect(p.found, isFalse);
      expect(p.price, isNull);
    });

    test('ambiguous price surfaces PRICE_AMBIGUOUS', () async {
      final api = FakeApi();
      api.reply('GET', 'pricing/price-lookup', 409, {'message': 'More than one price', 'error': {'code': 'PRICE_AMBIGUOUS'}});
      final repo = makeContainer(api).read(productRepositoryProvider);
      await expectLater(repo.priceLookup('x'), throwsA(isA<ApiException>().having((e) => e.code, 'code', 'PRICE_AMBIGUOUS')));
    });

    test('stock balance for a product in a warehouse', () async {
      final api = FakeApi();
      api.reply('GET', 'inventory/balances', 200, page([
        {'product_id': 'p', 'warehouse_id': 'w', 'warehouse_name': 'Van 1', 'unit': 'BTL', 'quantity': '24.0000', 'average_unit_cost': '400'}
      ]));
      final repo = makeContainer(api).read(productRepositoryProvider);
      final s = await repo.stockAt('p', 'w');
      expect(s!.quantity, '24.0000');
      expect(api.requests.single.query, containsPair('warehouse_id', 'w'));
    });
  });

  group('invoices', () {
    test('history list parses server totals and statuses', () async {
      final api = FakeApi();
      api.reply('GET', 'sales/invoices', 200, page([invoiceJson()]));
      final repo = makeContainer(api).read(invoiceRepositoryProvider);

      final result = await repo.list(query: const InvoiceQuery(paymentStatus: 'unpaid', status: 'posted'));

      expect(api.requests.single.query['payment_status'], 'unpaid');
      expect(api.requests.single.query['sort'], '-invoice_date');
      final inv = result.items.single;
      expect(inv.invoiceNumber, 'INV-2026-000042');
      expect(inv.grandTotal, '1534.00');
      expect(inv.items.single.taxes.single.rate, '18.0000');
    });

    test('all() walks every page', () async {
      final api = FakeApi();
      api.on('GET', 'sales/invoices', (r) => r.query['page'] == 1
          ? FakeReply(200, page([invoiceJson(id: 'a')], page: 1, last: 2, total: 2))
          : FakeReply(200, page([invoiceJson(id: 'b')], page: 2, last: 2, total: 2)));
      final repo = makeContainer(api).read(invoiceRepositoryProvider);
      final r = await repo.all(const InvoiceQuery());
      expect(r.items.map((e) => e.id), ['a', 'b']);
      expect(r.total, 2);
    });
  });
}
