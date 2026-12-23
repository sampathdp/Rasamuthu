import 'package:ulid/ulid.dart';

import '../api/api_client.dart';
import '../device/device_identity.dart';
import '../utils/json.dart';

/// Status of one item as acknowledged by `POST /mobile/sync`.
enum SyncItemStatus { processed, duplicate, rejected, failed, unknown }

SyncItemStatus _status(String? s) => switch (s) {
      'processed' => SyncItemStatus.processed,
      'duplicate' => SyncItemStatus.duplicate,
      'rejected' => SyncItemStatus.rejected,
      'failed' => SyncItemStatus.failed,
      _ => SyncItemStatus.unknown,
    };

class SyncItem {
  const SyncItem({
    required this.clientTransactionId,
    required this.type,
    required this.payload,
    this.clientCreatedAt,
  });

  final String clientTransactionId;

  /// `customer`, `sales_invoice`, `sales_return`, `customer_receipt`, `expense` or `gps_points`.
  final String type;
  final Map<String, dynamic> payload;
  final String? clientCreatedAt;

  Map<String, dynamic> toJson() => {
        'client_transaction_id': clientTransactionId,
        'type': type,
        if (clientCreatedAt != null) 'client_created_at': clientCreatedAt,
        'payload': payload,
      };
}

class SyncAck {
  const SyncAck({
    required this.clientTransactionId,
    required this.status,
    this.serverEntityType,
    this.serverReference,
    this.serverId,
    this.errorCode,
    this.errorMessage,
    this.errorDetails,
  });

  final String clientTransactionId;
  final SyncItemStatus status;
  final String? serverEntityType;
  final String? serverReference;
  final String? serverId;
  final String? errorCode;
  final String? errorMessage;
  final Map<String, dynamic>? errorDetails;

  /// The server holds the document: mark it synced.
  bool get isConfirmed => status == SyncItemStatus.processed || status == SyncItemStatus.duplicate;

  factory SyncAck.fromJson(Map<String, dynamic> j) => SyncAck(
        clientTransactionId: asString(j['client_transaction_id']) ?? '',
        status: _status(asString(j['status'])),
        serverEntityType: asString(j['server_entity_type']),
        serverReference: asString(j['server_reference']),
        serverId: asString(j['server_id']),
        errorCode: asString(j['error_code']),
        errorMessage: asString(j['error_message']),
        errorDetails: asMap(j['error_details']),
      );
}

/// Sends batches to `POST /mobile/sync` with the `X-Device-Id` header.
///
/// Failures before an acknowledgement (network, 5xx) are thrown as ApiException; callers keep
/// the items and retry later with the **same** client_transaction_id.
class SyncClient {
  SyncClient(this._api, this._device);

  final ApiClient _api;
  final DeviceIdentity _device;

  static String newId() => Ulid().toString();

  Future<List<SyncAck>> send(List<SyncItem> items) async {
    final facts = await _device.facts();
    final data = asMap(await _api.postData(
          'mobile/sync',
          headers: {'X-Device-Id': facts.identifier},
          body: {
            'batch_id': newId(),
            if (facts.appVersion.isNotEmpty) 'app_version': facts.appVersion,
            'items': items.map((e) => e.toJson()).toList(),
          },
        )) ??
        const {};
    return asMapList(data['results']).map(SyncAck.fromJson).toList();
  }
}
