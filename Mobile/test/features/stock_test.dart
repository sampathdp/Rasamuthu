import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/features/stock/data/stock_models.dart';
import 'package:rasamuthu_erp_mobile/features/stock/data/stock_repository.dart';

import '../support/fake_api.dart';

Map<String, dynamic> sheetJson({String type = 'load', String? confirmation = 'pending'}) => {
      'id': '01JSHEET00000000000000001',
      'sheet_number': 'LS-2026-000001',
      'type': type,
      'transfer_date': '2026-12-05',
      'status': 'posted',
      'confirmation_status': confirmation,
      'vehicle': {'id': '01JVEH', 'code': 'VEH-001', 'registration_number': 'CAB-1234'},
      'sales_representative': {'id': '01JREP', 'code': 'REP-001', 'name': 'Asanka Lakmal'},
      'issued_by': {'id': '01JUSR', 'name': 'Store Keeper'},
      'items': [
        {'line_number': 1, 'product': {'id': '01JPRD', 'code': 'PT-1', 'name': 'Palm Treacle'}, 'unit': 'BTL', 'quantity': '12.0000', 'base_quantity': '12.0000'}
      ],
    };

void main() {
  group('vehicle stock', () {
    test('balances ask the server for in-stock rows only', () async {
      final api = FakeApi();
      api.reply('GET', 'inventory/balances', 200, page([
        {'product_id': '01JPRD', 'warehouse_id': '01JWH', 'product_name': 'Palm Treacle', 'unit': 'BTL', 'quantity': '12.0000'}
      ]));
      final result = await makeContainer(api).read(stockRepositoryProvider).balances();

      expect(api.requests.single.query['only_in_stock'], anyOf(true, 1));
      expect(result.items.single.productName, 'Palm Treacle');
      expect(result.items.single.quantity, '12.0000');
    });

    test('movements parse direction from the quantity sign', () async {
      final api = FakeApi();
      api.reply('GET', 'inventory/movements', 200, page([
        {'id': 'm1', 'movement_date': '2026-12-05', 'movement_type': 'transfer_in', 'product_name': 'Palm Treacle', 'quantity': '12.0000', 'source_reference': 'TRF-1'},
        {'id': 'm2', 'movement_date': '2026-12-06', 'movement_type': 'sales_issue', 'product_name': 'Palm Treacle', 'quantity': '-5.0000'},
      ]));
      final rows = (await makeContainer(api).read(stockRepositoryProvider).movements()).items;

      expect(rows[0].isInbound, isTrue);
      expect(rows[0].reference, 'TRF-1');
      expect(rows[1].isInbound, isFalse);
    });

    test('a pending load needs confirmation, a confirmed one and a return do not', () {
      expect(LoadingSheet.fromJson(sheetJson()).needsConfirmation, isTrue);
      expect(LoadingSheet.fromJson(sheetJson(confirmation: 'confirmed')).needsConfirmation, isFalse);
      expect(LoadingSheet.fromJson(sheetJson(type: 'return', confirmation: 'confirmed')).needsConfirmation, isFalse);
    });

    test('a sheet is parsed with representative, vehicle and items', () {
      final s = LoadingSheet.fromJson(sheetJson());
      expect(s.number, 'LS-2026-000001');
      expect(s.typeLabel, 'Loading sheet');
      expect(s.representative, 'Asanka Lakmal');
      expect(s.vehicle, 'CAB-1234');
      expect(s.issuedBy, 'Store Keeper');
      expect(s.items.single.productName, 'Palm Treacle');
      expect(s.items.single.unit, 'BTL');
    });

    test('confirming posts once with a stable idempotency key', () async {
      final api = FakeApi();
      api.reply('POST', 'inventory/loading-sheets/01JSHEET00000000000000001/confirm', 200, {'data': sheetJson(confirmation: 'confirmed')});
      final sheet = await makeContainer(api).read(stockRepositoryProvider).confirm('01JSHEET00000000000000001');

      expect(sheet.confirmation, 'confirmed');
      expect(api.requests.single.headers['Idempotency-Key'], 'loading-sheet-confirm-01JSHEET00000000000000001');
    });
  });
}
