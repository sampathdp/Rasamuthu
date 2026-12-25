// Renders real app screens with demo data for the Play Store listing.
// Run from Mobile/:  flutter test store/screenshots_test.dart --update-goldens
// then:              node store/frame.js
// (On Windows, delete build/native_assets first if flutter_tools crashes copying sqlite3.dll.)
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/sync/sync_coordinator.dart';
import 'package:rasamuthu_erp_mobile/core/theme/app_theme.dart';
import 'package:rasamuthu_erp_mobile/core/utils/format.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/data/auth_models.dart';
import 'package:rasamuthu_erp_mobile/features/collections/presentation/collections_screen.dart';
import 'package:rasamuthu_erp_mobile/features/customers/presentation/customer_list_screen.dart';
import 'package:rasamuthu_erp_mobile/features/dashboard/presentation/dashboard_screen.dart';
import 'package:rasamuthu_erp_mobile/features/invoices/presentation/invoice_list_screen.dart';
import 'package:rasamuthu_erp_mobile/features/products/presentation/product_list_screen.dart';
import 'package:rasamuthu_erp_mobile/features/reports/presentation/daily_summary_screen.dart';

import '../test/support/fake_api.dart';

Future<void> _fonts() async {
  final dir = '${Platform.environment['FLUTTER_ROOT']}/bin/cache/artifacts/material_fonts';
  Future<void> load(String family, List<String> files) async {
    final loader = FontLoader(family);
    for (final f in files) {
      loader.addFont(File('$dir/$f').readAsBytes().then(ByteData.sublistView));
    }
    await loader.load();
  }

  const roboto = ['roboto-regular.ttf', 'roboto-medium.ttf', 'roboto-bold.ttf', 'roboto-black.ttf'];
  await load('Roboto', roboto);
  await load('MaterialIcons', ['materialicons-regular.otf']);
}

const _shops = ['Lanka Stores', 'Sampath Grocery', 'New City Mart', 'Green Valley Foods', 'Saman Traders', 'Nila Super'];
const _goods = [
  ('Kithul Treacle 750ml', 'BTL'),
  ('Curry Powder 250g', 'PKT'),
  ('Chilli Powder 500g', 'PKT'),
  ('Turmeric Powder 100g', 'PKT'),
  ('Roasted Rice Flour 1kg', 'PKT'),
  ('Mixed Fruit Jam 450g', 'BTL'),
  ('Lime Pickle 350g', 'BTL'),
];

FakeApi _api() {
  final api = FakeApi();
  final today = todayColombo();
  final customers = [
    for (var i = 0; i < _shops.length; i++)
      customerJson(id: '01JCUST000000000000000000$i', name: _shops[i])..['code'] = 'C00${i + 1}',
  ];
  final invoices = [
    for (var i = 0; i < 6; i++)
      invoiceJson(id: '01JINV000000000000000000$i', number: 'INV-2026-0000${42 - i}')
        ..['invoice_date'] = today
        ..['customer'] = {'id': customers[i]['id'], 'code': customers[i]['code'], 'name': _shops[i]}
        ..['payment_status'] = i.isEven ? 'paid' : 'unpaid'
        ..['grand_total'] = ['15340.00', '8250.00', '22610.00', '4975.00', '11800.00', '6420.00'][i],
  ];
  api.reply('GET', 'master-data/customers', 200, page(customers, total: 48));
  api.reply('GET', 'master-data/customers/outstanding-summary', 200, {'data': {'outstanding_balance': '386450.00', 'customer_count': 21}});
  api.reply('GET', 'master-data/products', 200, page([
    for (var i = 0; i < _goods.length; i++)
      productJson(id: '01JPROD000000000000000000$i', name: _goods[i].$1)
        ..['code'] = 'P00${i + 1}'
        ..['sales_unit'] = {'id': '01JUNIT000000000000000000B', 'code': _goods[i].$2, 'name': _goods[i].$2}
        ..['base_unit'] = {'id': '01JUNIT000000000000000000B', 'code': _goods[i].$2, 'name': _goods[i].$2},
  ]));
  api.reply('GET', 'master-data/product-categories', 200, page([]));
  api.reply('GET', 'inventory/balances', 200, page([
    for (var i = 0; i < _goods.length; i++)
      {'product_id': '01JPROD000000000000000000$i', 'warehouse_id': '01JWH000000000000000000001', 'unit': _goods[i].$2, 'quantity': '${[120, 85, 64, 210, 38, 52, 47][i]}.0000'},
  ]));
  api.reply('GET', 'sales/invoices', 200, page(invoices));
  api.reply('GET', 'collections/receipts', 200, page([
    for (var i = 0; i < 5; i++)
      {
        'id': '01JRCP000000000000000000$i',
        'receipt_number': 'RCP-2026-00000${9 - i}',
        'receipt_date': today,
        'status': 'posted',
        'customer': {'id': customers[i]['id'], 'code': customers[i]['code'], 'name': _shops[i]},
        'total_amount': ['15340.00', '5000.00', '22610.00', '2500.00', '11800.00'][i],
      },
  ]));
  Map<String, dynamic> line(String period, int invoices, String sales, String collections) => {
        'period': period, 'invoice_count': invoices, 'total_sales': sales, 'cash_sales': '45000.00', 'credit_sales': '24395.00',
        'return_count': 0, 'returns_total': '0.00', 'receipt_count': 5, 'total_collections': collections, 'credit_collections': '7500.00',
      };
  api.on('GET', 'reports/period-summary', (r) {
    final month = r.query['group_by'] == 'month';
    final l = month ? line(today.substring(0, 7), 142, '1284500.00', '1102300.00') : line(today, 6, '69395.00', '57250.00');
    return FakeReply(200, {'data': {'totals': l, 'rows': [l]}});
  });
  api.reply('GET', 'reports/daily-summary', 200, {
    'data': {
      'invoice_count': 6, 'total_sales': '69395.00', 'cash_sales': '45000.00', 'credit_sales': '24395.00',
      'return_count': 0, 'returns_total': '0.00', 'receipt_count': 5, 'total_collections': '57250.00', 'credit_collections': '7500.00',
      'collections_by_method': [{'name': 'Cash', 'total': '52250.00'}, {'name': 'Cheque', 'total': '5000.00'}],
      'cash_collections': {'total': '52250.00', 'today_sales': '45000.00', 'old_bills': '7250.00', 'advance': '0.00'},
      'cash_by_customer': [
        for (var i = 0; i < 3; i++)
          {'customer': {'id': customers[i]['id'], 'code': customers[i]['code'], 'name': _shops[i]}, 'total': ['22610.00', '15340.00', '14300.00'][i], 'today_sales': ['22610.00', '15340.00', '7050.00'][i], 'old_bills': ['0.00', '0.00', '7250.00'][i], 'advance': '0.00'},
      ],
    },
  });
  return api;
}

/// The app's text styles with no family use the phone's Roboto; the test engine draws them as
/// solid blocks, so name it here.
ThemeData _theme() {
  final t = AppTheme.light();
  ButtonStyle roboto(ButtonStyle? style) {
    final text = style?.textStyle?.resolve({}) ?? const TextStyle(fontSize: 14, fontWeight: FontWeight.w600);
    return (style ?? const ButtonStyle()).copyWith(textStyle: WidgetStatePropertyAll(text.copyWith(fontFamily: 'Roboto')));
  }

  return t.copyWith(
    appBarTheme: t.appBarTheme.copyWith(titleTextStyle: t.appBarTheme.titleTextStyle?.copyWith(fontFamily: 'Roboto')),
    outlinedButtonTheme: OutlinedButtonThemeData(style: roboto(t.outlinedButtonTheme.style)),
    filledButtonTheme: FilledButtonThemeData(style: roboto(t.filledButtonTheme.style)),
  );
}

void main() {
  setUpAll(() async {
    SyncCoordinator.refreshInterval = Duration.zero;
    await _fonts();
  });

  final screens = <String, Widget>{
    '1-dashboard': const DashboardScreen(),
    '2-invoices': const InvoiceListScreen(),
    '3-products': const ProductListScreen(),
    '4-customers': const CustomerListScreen(),
    '5-collections': const CollectionsScreen(),
    '6-daily-summary': const DailySummaryScreen(),
  };
  // Physical size and pixel ratio of each Play Store device class.
  const devices = {
    'phone': (Size(1080, 1920), 3.0),
    'tablet7': (Size(1200, 1920), 2.0),
    'tablet10': (Size(1600, 2560), 2.0),
  };

  for (final d in devices.entries) {
    for (final s in screens.entries) {
      testWidgets('${d.key} ${s.key}', (tester) async {
        tester.view.physicalSize = d.value.$1;
        tester.view.devicePixelRatio = d.value.$2;
        tester.view.padding = FakeViewPadding(top: 24 * d.value.$2);
        addTearDown(tester.view.reset);
        debugDisableShadows = false;

        final api = _api();
        final c = makeContainer(api);
        c.read(sessionProvider.notifier).state = SessionState(
          status: SessionStatus.authenticated,
          user: AppUser.fromJson(userJson()),
          permissions: {...repPermissions, Perm.salesReportsView},
          device: DeviceApproval.active,
        );
        await tester.pumpWidget(UncontrolledProviderScope(
          container: c,
          child: MaterialApp(debugShowCheckedModeBanner: false, theme: _theme(), home: s.value),
        ));
        for (var i = 0; i < 40; i++) {
          await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 20)));
          await tester.pump(const Duration(milliseconds: 100));
        }
        await expectLater(find.byType(MaterialApp), matchesGoldenFile('out/raw/${d.key}-${s.key}.png'));
        await tester.pumpWidget(const SizedBox());
        c.dispose();
        await tester.pump(const Duration(seconds: 30));
        debugDisableShadows = true;
      });
    }
  }
}
