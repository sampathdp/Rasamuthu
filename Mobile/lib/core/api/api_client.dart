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

  /// GET returning the `data` member of the envelope.
  Future<dynamic> getData(String path, {Map<String, dynamic>? query}) async {
    final body = await _send(() => dio.get<dynamic>(path, queryParameters: _clean(query)), retry: true);
    return _unwrap(body);
  }

  /// GET of a paginated list (`data` + `meta`).
  Future<Paginated<T>> getPage<T>(
    String path,
    T Function(Map<String, dynamic>) fromJson, {
    Map<String, dynamic>? query,
  }) async {
    final body = await _send(() => dio.get<dynamic>(path, queryParameters: _clean(query)), retry: true);
    return Paginated.fromBody(body, fromJson);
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
