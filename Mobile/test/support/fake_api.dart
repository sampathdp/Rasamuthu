import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';
import 'package:rasamuthu_erp_mobile/core/api/api_client.dart';
import 'package:rasamuthu_erp_mobile/core/auth/secure_store.dart';
import 'package:rasamuthu_erp_mobile/core/device/device_identity.dart';
import 'package:rasamuthu_erp_mobile/core/providers.dart';
import 'package:rasamuthu_erp_mobile/core/storage/local_db.dart';
import 'package:rasamuthu_erp_mobile/core/sync/sync_coordinator.dart';
import 'package:rasamuthu_erp_mobile/features/authentication/application/session_controller.dart';
import 'package:rasamuthu_erp_mobile/features/location/application/tracking_controller.dart';
import 'package:rasamuthu_erp_mobile/features/location/domain/tracking_schedule.dart';

/// A recorded request.
class Recorded {
  Recorded(this.method, this.path, this.query, this.headers, this.body);

  final String method;
  final String path;
  final Map<String, dynamic> query;
  final Map<String, dynamic> headers;
  final Object? body;

  Map<String, dynamic> get json => body is Map ? Map<String, dynamic>.from(body as Map) : const {};
}

class FakeReply {
  const FakeReply(this.status, this.body);

  /// A network failure (no response at all).
  const FakeReply.network()
      : status = -1,
        body = null;

  final int status;
  final Object? body;
}

typedef FakeHandler = FakeReply Function(Recorded request);

/// Mock HTTP layer for unit and widget tests only. The real app always talks to Laravel.
class FakeApi implements HttpClientAdapter {
  final Map<String, FakeHandler> _routes = {};
  final List<Recorded> requests = [];

  void on(String method, String path, FakeHandler handler) => _routes['$method $path'] = handler;

  void reply(String method, String path, int status, Object? body) => on(method, path, (_) => FakeReply(status, body));

  List<Recorded> calls(String method, String path) =>
      requests.where((r) => r.method == method && r.path == path).toList();

  @override
  Future<ResponseBody> fetch(RequestOptions options, Stream<Uint8List>? requestStream, Future<void>? cancelFuture) async {
    final path = options.path.startsWith('/') ? options.path.substring(1) : options.path;
    final rec = Recorded(options.method, path, Map.of(options.queryParameters), Map.of(options.headers), options.data);
    requests.add(rec);
    final handler = _routes['${options.method} $path'];
    if (handler == null) {
      return ResponseBody.fromString(jsonEncode({'message': 'Not found', 'error': {'code': 'NOT_FOUND'}}), 404,
          headers: {Headers.contentTypeHeader: [Headers.jsonContentType]});
    }
    final reply = handler(rec);
    if (reply.status == -1) {
      throw DioException(requestOptions: options, type: DioExceptionType.connectionError, message: 'offline');
    }
    return ResponseBody.fromString(jsonEncode(reply.body), reply.status,
        headers: {Headers.contentTypeHeader: [Headers.jsonContentType]});
  }

  @override
  void close({bool force = false}) {}
}

const testDevice = DeviceFacts(
  identifier: 'android-01TESTDEVICE0000000000000000',
  model: 'Test Phone',
  osVersion: 'Android 15',
  appVersion: '1.0.0+1',
);

int _dbCounter = 0;

/// A container wired to [api], an in-memory secure store and a throw-away SQLite file.
ProviderContainer makeContainer(FakeApi api, {MemorySecureStore? store, List<Override> overrides = const []}) {
  sqfliteFfiInit();
  final secure = store ?? MemorySecureStore();
  final dbPath = '${Directory.systemTemp.path}/rasamuthu_test_${DateTime.now().microsecondsSinceEpoch}_${_dbCounter++}.db';
  final container = ProviderContainer(overrides: [
    secureStoreProvider.overrideWithValue(secure),
    // Tests run at any hour of the day.
    defaultTrackingScheduleProvider.overrideWithValue(const TrackingSchedule(startMinute: 0, endMinute: 24 * 60)),
    deviceIdentityProvider.overrideWithValue(FixedDeviceIdentity(testDevice)),
    localDbProvider.overrideWithValue(LocalDb.forTesting(databaseFactoryFfi, dbPath)),
    // No platform channel in tests: the phone reports Wi-Fi and never changes.
    connectivityStreamProvider.overrideWithValue(const Stream<List<ConnectivityResult>>.empty()),
    connectivityCheckProvider.overrideWithValue(() async => const [ConnectivityResult.wifi]),
    apiClientProvider.overrideWith((ref) => ApiClient(
          baseUrl: 'http://erp.test/api/v1',
          tokenProvider: ref.watch(tokenStoreProvider).read,
          onUnauthenticated: () => ref.read(sessionProvider.notifier).handleUnauthenticated(),
          adapter: api,
        )),
    ...overrides,
  ]);
  return container;
}

Map<String, dynamic> userJson({String name = 'Nimal Perera', bool mustChangePassword = false}) => {
      'id': '01JUSER0000000000000000000',
      'name': name,
      'username': 'nimal',
      'email': 'nimal@example.lk',
      'phone': '0770000000',
      'status': 'active',
      'must_change_password': mustChangePassword,
      'roles': ['sales_representative'],
    };

const repPermissions = [
  'master_data.lookups.view',
  'master_data.products.view',
  'master_data.customers.view',
  'master_data.warehouses.view',
  'pricing.view',
  'inventory.view',
  'sales.invoices.view',
  'sales.invoices.create',
  'collections.receipts.view',
  'collections.receipts.create',
  'mobile.sync',
];

/// Stubs login, me and device registration for a representative.
void stubSignIn(FakeApi api, {String deviceStatus = 'active'}) {
  api.reply('POST', 'auth/login', 200, {
    'data': {
      'token_type': 'Bearer',
      'access_token': '1|secret-token',
      'expires_at': DateTime.now().toUtc().add(const Duration(days: 7)).toIso8601String(),
      'user': userJson(),
      'permissions': repPermissions,
    }
  });
  api.reply('GET', 'auth/me', 200, {
    'data': {'user': userJson(), 'permissions': repPermissions, 'is_super_administrator': false}
  });
  api.reply('POST', 'mobile/devices', 201, {
    'data': {'device_id': '01JDEVICE00000000000000000', 'status': deviceStatus}
  });
  api.reply('POST', 'auth/logout', 200, {'data': {'signed_out': true}});
}

Map<String, dynamic> customerJson({String id = '01JCUST0000000000000000001', String name = 'Lanka Stores', bool credit = true}) => {
      'id': id,
      'code': 'C001',
      'name': name,
      'business_name': name,
      'status': 'active',
      'phone': '0551234567',
      'latitude': null,
      'longitude': null,
      'sales_route': {'id': '01JROUTE000000000000000000', 'code': 'R1', 'name': 'Wellawaya town'},
      'credit': {'is_credit_allowed': credit, 'credit_limit': '50000.00', 'credit_days': 30, 'payment_term': null},
      'contacts': [],
      'addresses': [
        {'address_type': 'billing', 'line1': '12 Main St', 'city': 'Wellawaya', 'is_default': true}
      ],
    };

Map<String, dynamic> productJson({String id = '01JPROD0000000000000000001', String name = 'Rasamuthu Kithul Treacle 750ml'}) => {
      'id': id,
      'code': 'P001',
      'name': name,
      'product_type': 'finished_good',
      'sales_unit': {'id': '01JUNIT000000000000000000B', 'code': 'BTL', 'name': 'Bottle'},
      'base_unit': {'id': '01JUNIT000000000000000000B', 'code': 'BTL', 'name': 'Bottle'},
      'tax_category': {'id': '01JTAX0000000000000000000', 'code': 'STD', 'name': 'Standard'},
      'is_stock_tracked': true,
      'is_sellable': true,
      'status': 'active',
      'standard_cost': '410.0000',
    };

Map<String, dynamic> invoiceJson({String id = '01JINV00000000000000000001', String number = 'INV-2026-000042'}) => {
      'id': id,
      'invoice_number': number,
      'sale_type': 'cash',
      'status': 'posted',
      'payment_status': 'unpaid',
      'origin': 'mobile',
      'invoice_date': '2026-12-12',
      'due_date': '2026-12-12',
      'customer': {'id': '01JCUST0000000000000000001', 'code': 'C001', 'name': 'Lanka Stores'},
      'warehouse': {'id': '01JWH000000000000000000001', 'code': 'VAN1', 'name': 'Van 1'},
      'prices_include_tax': false,
      'gross_total': '1300.00',
      'discount_total': '0.00',
      'net_total': '1300.00',
      'tax_total': '234.00',
      'grand_total': '1534.00',
      'amount_paid': '0.00',
      'amount_credited': '0.00',
      'balance_due': '1534.00',
      'posted_at': '2026-12-12T04:00:00Z',
      'items': [
        {
          'line_number': 1,
          'product_id': '01JPROD0000000000000000001',
          'product_code': 'P001',
          'product_name': 'Rasamuthu Kithul Treacle 750ml',
          'quantity': '10.0000',
          'unit_price': '130.0000',
          'gross_amount': '1300.00',
          'discount_amount': '0.00',
          'net_amount': '1300.00',
          'tax_amount': '234.00',
          'line_total': '1534.00',
          'is_free_issue': false,
          'taxes': [
            {'tax_type_id': 1, 'rate': '18.0000', 'taxable_amount': '1300.00', 'tax_amount': '234.00'}
          ],
        }
      ],
    };

Map<String, dynamic> page(List<Map<String, dynamic>> items, {int page = 1, int last = 1, int? total}) => {
      'data': items,
      'meta': {'current_page': page, 'last_page': last, 'per_page': 25, 'total': total ?? items.length},
    };

/// Polls [condition] until true or [timeout] (async SQLite and HTTP fakes finish at varying speed).
Future<void> waitFor(bool Function() condition, {Duration timeout = const Duration(seconds: 3)}) async {
  final end = DateTime.now().add(timeout);
  while (!condition()) {
    if (DateTime.now().isAfter(end)) return;
    await Future<void>.delayed(const Duration(milliseconds: 10));
  }
}
