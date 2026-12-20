import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/features/reports/data/item_sales.dart';

import '../support/fake_api.dart';

void main() {
  test('asks for the period and reads the rows', () async {
    final api = FakeApi()
      ..reply('GET', 'reports/item-sales', 200, {
        'data': {
          'rows': [
            {'product_code': 'P-1', 'product_name': 'Soap', 'unit': 'PCS', 'sold_quantity': '10.0000', 'free_quantity': '1.0000', 'returned_quantity': '4.0000', 'net_sales': '600.00', 'gross_sales': '708.00', 'returns_total': '472.00'},
          ],
        },
      });
    final c = makeContainer(api);
    addTearDown(c.dispose);
    const query = (from: '2026-12-01', to: '2026-12-31');
    final sub = c.listen(itemSalesProvider(query), (_, _) {});
    addTearDown(sub.close);

    final lines = await c.read(itemSalesProvider(query).future);

    expect(api.calls('GET', 'reports/item-sales').single.query, {'date_from': '2026-12-01', 'date_to': '2026-12-31'});
    expect(lines.single.name, 'Soap');
    expect(lines.single.sold.toFixed(0), '10');
    expect(lines.single.total.toFixed(2), '708.00');
  });
}
