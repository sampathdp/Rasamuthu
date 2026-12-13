import 'package:dio/dio.dart';

/// Kinds of failure the UI distinguishes.
enum ApiFailureKind {
  /// No connection, DNS failure, timeout: the request may not have reached the server.
  network,

  /// 401: token missing, expired or revoked.
  unauthenticated,

  /// 403: permission or device rule.
  forbidden,

  /// 404.
  notFound,

  /// 409 / 422 business rule or validation failure. The server refused the request.
  rejected,

  /// 429.
  rateLimited,

  /// 5xx or an unreadable response.
  server,
}

/// A failure reported by, or on the way to, the Laravel API.
///
/// [code] is the backend's stable `error.code` (for example `INSUFFICIENT_STOCK`).
class ApiException implements Exception {
  ApiException({
    required this.kind,
    required this.message,
    this.code,
    this.statusCode,
    this.details,
    this.requestId,
  });

  final ApiFailureKind kind;
  final String message;
  final String? code;
  final int? statusCode;
  final Map<String, dynamic>? details;
  final String? requestId;

  /// True when the outcome on the server is unknown and a retry with the same id is safe.
  bool get isRetryable =>
      kind == ApiFailureKind.network || kind == ApiFailureKind.server || kind == ApiFailureKind.rateLimited;

  /// Field validation messages (`VALIDATION_FAILED`), flattened.
  List<String> get validationMessages {
    final d = details;
    if (d == null) return const [];
    final out = <String>[];
    d.forEach((key, value) {
      if (value is List) {
        out.addAll(value.map((e) => e.toString()));
      } else if (value is String) {
        out.add(value);
      }
    });
    return out;
  }

  /// A message suitable for the representative.
  String get userMessage => friendlyMessageFor(code, message);

  static ApiException fromDio(DioException e) {
    final response = e.response;
    if (response == null) {
      return ApiException(
        kind: ApiFailureKind.network,
        message: switch (e.type) {
          DioExceptionType.connectionTimeout ||
          DioExceptionType.sendTimeout ||
          DioExceptionType.receiveTimeout =>
            'The server did not respond in time.',
          DioExceptionType.badCertificate => 'The server certificate is not trusted.',
          _ => 'Cannot reach the server. Check the connection.',
        },
        code: 'NETWORK_ERROR',
      );
    }
    return fromResponse(response.statusCode ?? 0, response.data);
  }

  static ApiException fromResponse(int status, Object? body) {
    String message = 'Unexpected server response ($status).';
    String? code;
    Map<String, dynamic>? details;
    String? requestId;
    if (body is Map) {
      final map = Map<String, dynamic>.from(body);
      message = (map['message'] as String?) ?? message;
      requestId = map['request_id'] as String?;
      final error = map['error'];
      if (error is Map) {
        code = error['code'] as String?;
        final rawDetails = error['details'];
        if (rawDetails is Map) details = Map<String, dynamic>.from(rawDetails);
      }
      // Laravel default validation shape, in case a layer bypasses the envelope.
      if (details == null && map['errors'] is Map) {
        details = Map<String, dynamic>.from(map['errors'] as Map);
        code ??= 'VALIDATION_FAILED';
      }
    }
    final kind = switch (status) {
      401 => ApiFailureKind.unauthenticated,
      403 => ApiFailureKind.forbidden,
      404 => ApiFailureKind.notFound,
      409 || 422 || 423 || 428 => ApiFailureKind.rejected,
      429 => ApiFailureKind.rateLimited,
      _ when status >= 500 => ApiFailureKind.server,
      _ => ApiFailureKind.rejected,
    };
    return ApiException(
      kind: kind,
      message: message,
      code: code,
      statusCode: status,
      details: details,
      requestId: requestId,
    );
  }

  @override
  String toString() => 'ApiException(${code ?? kind.name}, $statusCode): $message';
}

/// Messages for backend business-rule codes. The server message is kept when no mapping exists,
/// because it names the product, customer or limit involved.
String friendlyMessageFor(String? code, String serverMessage) {
  const prefixes = <String, String>{
    'INSUFFICIENT_STOCK': 'Insufficient stock',
    'PRODUCT_NOT_SELLABLE': 'Product cannot be sold',
    'PRODUCT_NOT_ACTIVE': 'Product is inactive',
    'CUSTOMER_NOT_ACTIVE': 'Customer is not active',
    'WAREHOUSE_NOT_SELLABLE': 'Warehouse does not hold sellable stock',
    'PRICE_NOT_FOUND': 'No selling price configured',
    'PRICE_BELOW_MINIMUM': 'Price below the minimum selling price',
    'PRICE_AMBIGUOUS': 'Pricing is ambiguous (more than one active price)',
    'INVALID_DISCOUNT': 'Invalid discount',
    'DISCOUNT_LIMIT_EXCEEDED': 'Discount limit exceeded',
    'TAX_RATE_NOT_CONFIGURED': 'Tax rate not configured',
    'CREDIT_NOT_ALLOWED': 'Customer is not allowed credit sales',
    'CREDIT_LIMIT_EXCEEDED': 'Credit limit exceeded',
    'PERIOD_CLOSED': 'Accounting period is closed',
    'FORBIDDEN': 'You are not authorised for this action',
    'DEVICE_NOT_ACTIVE': 'This device is not approved yet',
    'DEVICE_NOT_ASSIGNED_TO_USER': 'This device is assigned to another representative',
    'CLIENT_ID_CONFLICT': 'Transaction id conflict',
    'INVALID_CREDENTIALS': 'Incorrect username or password',
    'ACCOUNT_LOCKED': 'Account temporarily locked',
    'ACCOUNT_DISABLED': 'Account is not active',
    'PASSWORD_CHANGE_REQUIRED': 'Choose a new password first',
    'INVALID_CURRENT_PASSWORD': 'Current password is incorrect',
    'UNAUTHENTICATED': 'Your session has expired',
    'VALIDATION_FAILED': 'Some values are invalid',
    'TOO_MANY_REQUESTS': 'Too many requests, wait a moment',
    'NETWORK_ERROR': 'No connection',
  };
  final prefix = prefixes[code];
  if (prefix == null) return serverMessage;
  if (serverMessage.isEmpty || serverMessage == prefix) return prefix;
  return '$prefix: $serverMessage';
}
