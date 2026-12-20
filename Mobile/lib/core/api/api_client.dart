import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';

import '../config/app_config.dart';
import '../errors/api_exception.dart';
import 'paginated.dart';

/// Single HTTP client for the Laravel API.
///
/// - Adds the bearer token and `Accept: application/json`.
/// - Converts every failure into [ApiException] using the backend error envelope.
/// - Calls [onUnauthenticated] on 401 so the session can end.
/// - Retries **only GET requests**, once, on network failure. Writes are never retried here:
///   financial writes go through mobile sync with client transaction ids instead.
/// - Logs method, path and status in debug builds; never headers, tokens or bodies.
class ApiClient {
  ApiClient({
    required String baseUrl,
    required Future<String?> Function() tokenProvider,
    void Function()? onUnauthenticated,
    HttpClientAdapter? adapter,
  })  : _tokenProvider = tokenProvider,
        _onUnauthenticated = onUnauthenticated,
        dio = Dio(BaseOptions(
          baseUrl: baseUrl.endsWith('/') ? baseUrl : '$baseUrl/',
          connectTimeout: AppConfig.connectTimeout,
          receiveTimeout: AppConfig.receiveTimeout,
          sendTimeout: AppConfig.receiveTimeout,
          headers: const {'Accept': 'application/json'},
          responseType: ResponseType.json,
        )) {
    if (adapter != null) dio.httpClientAdapter = adapter;
    dio.interceptors.add(InterceptorsWrapper(
      onRequest: (options, handler) async {
        final token = await _tokenProvider();
        if (token != null && token.isNotEmpty && options.extra['skipAuth'] != true) {
          options.headers['Authorization'] = 'Bearer $token';
        }
        handler.next(options);
      },
      onResponse: (response, handler) {
        _log('${response.requestOptions.method} ${response.requestOptions.path} -> ${response.statusCode}');
        handler.next(response);
      },
      onError: (error, handler) {
        _log('${error.requestOptions.method} ${error.requestOptions.path} -> '
            '${error.response?.statusCode ?? error.type.name}');
        handler.next(error);
      },
    ));
  }

  final Dio dio;
  final Future<String?> Function() _tokenProvider;
  void Function()? _onUnauthenticated;

  set onUnauthenticated(void Function()? callback) => _onUnauthenticated = callback;

  static void _log(String line) {
    if (kDebugMode) debugPrint('[api] $line');
  }

  /// Answers reads from the saved daily download when the phone has no connection. Returns the
  /// response body, or `null` for a call it cannot answer (the network error is then thrown).
  Future<Map<String, dynamic>?> Function(String path, Map<String, dynamic>? query)? offlineGet;

  /// Same for the POST calls that only compute a preview (discount check).
  Future<Map<String, dynamic>?> Function(String path, Object? body)? offlinePost;

  /// True when the platform reports no network at all. The saved copy is then used straight
  /// away instead of waiting for the request to time out.
  bool Function()? knownOffline;

  Future<Object?> _read(String path, Map<String, dynamic>? query, {Map<String, String>? headers}) async {
    if (knownOffline?.call() == true && offlineGet != null) {
      final saved = await offlineGet!(path, _clean(query));
      if (saved != null) return saved;
    }
    try {
      return await _send(() => dio.get<dynamic>(path, queryParameters: _clean(query), options: headers == null ? null : Options(headers: headers)), retry: true);
    } on ApiException catch (e) {
      if (e.kind != ApiFailureKind.network || offlineGet == null) rethrow;
      final saved = await offlineGet!(path, _clean(query));
      if (saved == null) rethrow;
      _log('GET $path -> saved copy');
      return saved;
    }
  }

  /// GET returning the `data` member of the envelope.
  Future<dynamic> getData(String path, {Map<String, dynamic>? query, Map<String, String>? headers}) async =>
      _unwrap(await _read(path, query, headers: headers));

  /// GET of a paginated list (`data` + `meta`).
  Future<Paginated<T>> getPage<T>(
    String path,
    T Function(Map<String, dynamic>) fromJson, {
    Map<String, dynamic>? query,
  }) async =>
      Paginated.fromBody(await _read(path, query), fromJson);

  /// POST of a calculation that changes nothing on the server and may be answered from the
  /// saved download when offline.
  Future<dynamic> postPreview(String path, {Object? body}) async {
    if (knownOffline?.call() == true && offlinePost != null) {
      final saved = await offlinePost!(path, body);
      if (saved != null) return _unwrap(saved);
    }
    try {
      return await postData(path, body: body);
    } on ApiException catch (e) {
      if (e.kind != ApiFailureKind.network || offlinePost == null) rethrow;
      final saved = await offlinePost!(path, body);
      if (saved == null) rethrow;
      _log('POST $path -> saved copy');
      return _unwrap(saved);
    }
  }

  /// POST returning the `data` member. [idempotencyKey] is sent as `Idempotency-Key`.
  Future<dynamic> postData(
    String path, {
    Object? body,
    String? idempotencyKey,
    Map<String, String>? headers,
    bool skipAuth = false,
  }) async {
    final response = await _send(() => dio.post<dynamic>(
          path,
          data: body,
          options: Options(
            headers: {
              if (idempotencyKey != null) 'Idempotency-Key': idempotencyKey,
              ...?headers,
            },
            extra: {'skipAuth': skipAuth},
          ),
        ));
    return _unwrap(response);
  }

  /// PUT returning the `data` member.
  Future<dynamic> putData(String path, {Object? body}) async =>
      _unwrap(await _send(() => dio.put<dynamic>(path, data: body)));

  /// PATCH returning the `data` member.
  Future<dynamic> patchData(String path, {Object? body}) async =>
      _unwrap(await _send(() => dio.patch<dynamic>(path, data: body)));

  Future<Object?> _send(Future<Response<dynamic>> Function() request, {bool retry = false}) async {
    try {
      final response = await request();
      return response.data;
    } on DioException catch (e) {
      final failure = ApiException.fromDio(e);
      if (retry && failure.kind == ApiFailureKind.network) {
        try {
          final response = await request();
          return response.data;
        } on DioException catch (second) {
          throw _handle(ApiException.fromDio(second));
        }
      }
      throw _handle(failure);
    }
  }

  ApiException _handle(ApiException failure) {
    if (failure.kind == ApiFailureKind.unauthenticated) {
      _onUnauthenticated?.call();
    }
    return failure;
  }

  static dynamic _unwrap(Object? body) {
    if (body is Map && body.containsKey('data')) return body['data'];
    if (body == null || body is String && body.isEmpty) return null;
    throw ApiException(kind: ApiFailureKind.server, message: 'The server response is not in the expected format.');
  }

  static Map<String, dynamic>? _clean(Map<String, dynamic>? query) {
    if (query == null) return null;
    final out = <String, dynamic>{};
    query.forEach((k, v) {
      if (v == null) return;
      if (v is String && v.trim().isEmpty) return;
      if (v is bool) {
        out[k] = v ? 1 : 0;
      } else {
        out[k] = v;
      }
    });
    return out;
  }
}
