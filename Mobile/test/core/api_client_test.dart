import 'package:flutter_test/flutter_test.dart';
import 'package:rasamuthu_erp_mobile/core/api/api_client.dart';
import 'package:rasamuthu_erp_mobile/core/errors/api_exception.dart';

import '../support/fake_api.dart';

void main() {
  late FakeApi api;
  late ApiClient client;
  var unauthenticatedCalls = 0;

  setUp(() {
    api = FakeApi();
    unauthenticatedCalls = 0;
    client = ApiClient(
      baseUrl: 'http://erp.test/api/v1',
      tokenProvider: () async => 'tok-123',
      onUnauthenticated: () => unauthenticatedCalls++,
      adapter: api,
    );
  });

  test('adds bearer token and Accept header, unwraps the data envelope', () async {
    api.reply('GET', 'auth/me', 200, {'data': {'ok': true}});
    final data = await client.getData('auth/me');
    expect(data, {'ok': true});
    expect(api.requests.single.headers['Authorization'], 'Bearer tok-123');
    expect(api.requests.single.headers['Accept'], 'application/json');
  });

  test('login request is sent without a token', () async {
    api.reply('POST', 'auth/login', 200, {'data': {}});
    await client.postData('auth/login', body: {'login': 'x'}, skipAuth: true);
    expect(api.requests.single.headers.containsKey('Authorization'), isFalse);
  });

  test('maps business rule errors to ApiException with code and details', () async {
    api.reply('POST', 'mobile/sync', 422, {
      'message': 'Credit limit of C001 would be exceeded.',
      'error': {'code': 'CREDIT_LIMIT_EXCEEDED', 'details': {'credit_limit': '2500.00'}},
      'request_id': 'req-1',
    });
    final f = client.postData('mobile/sync', body: {});
    await expectLater(
        f,
        throwsA(isA<ApiException>()
            .having((e) => e.code, 'code', 'CREDIT_LIMIT_EXCEEDED')
            .having((e) => e.kind, 'kind', ApiFailureKind.rejected)
            .having((e) => e.requestId, 'requestId', 'req-1')
            .having((e) => e.userMessage, 'userMessage', contains('Credit limit exceeded'))));
  });

  test('401 calls the unauthenticated handler', () async {
    api.reply('GET', 'auth/me', 401, {'message': 'Unauthenticated.', 'error': {'code': 'UNAUTHENTICATED'}});
    await expectLater(client.getData('auth/me'), throwsA(isA<ApiException>().having((e) => e.kind, 'kind', ApiFailureKind.unauthenticated)));
    expect(unauthenticatedCalls, 1);
  });

  test('403 is a forbidden failure and does not end the session', () async {
    api.reply('GET', 'tax/configuration', 403, {'message': 'Forbidden', 'error': {'code': 'FORBIDDEN'}});
    await expectLater(client.getData('tax/configuration'), throwsA(isA<ApiException>().having((e) => e.kind, 'kind', ApiFailureKind.forbidden)));
    expect(unauthenticatedCalls, 0);
  });

  test('GET is retried once on network failure', () async {
    var n = 0;
    api.on('GET', 'master-data/customers', (_) => ++n == 1 ? const FakeReply.network() : FakeReply(200, page([])));
    final result = await client.getPage('master-data/customers', (j) => j);
    expect(result.items, isEmpty);
    expect(api.calls('GET', 'master-data/customers').length, 2);
  });

  test('POST is never retried automatically', () async {
    api.on('POST', 'mobile/sync', (_) => const FakeReply.network());
    await expectLater(client.postData('mobile/sync', body: {}),
        throwsA(isA<ApiException>().having((e) => e.kind, 'kind', ApiFailureKind.network).having((e) => e.isRetryable, 'retryable', true)));
    expect(api.calls('POST', 'mobile/sync').length, 1);
  });

  test('null and empty query values are dropped, booleans become 1/0', () async {
    api.reply('GET', 'master-data/products', 200, page([]));
    await client.getPage('master-data/products', (j) => j, query: {'search': '', 'category_id': null, 'is_sellable': true, 'page': 2});
    expect(api.requests.single.query, {'is_sellable': 1, 'page': 2});
  });

  test('validation errors expose field messages', () async {
    api.reply('POST', 'auth/login', 422, {
      'message': 'The given data was invalid.',
      'error': {'code': 'VALIDATION_FAILED', 'details': {'login': ['The login field is required.']}},
    });
    try {
      await client.postData('auth/login', body: {});
      fail('expected exception');
    } on ApiException catch (e) {
      expect(e.validationMessages, ['The login field is required.']);
    }
  });
}
