import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:sqflite/sqflite.dart';

import '../../../core/config/app_config.dart';
import '../../../core/errors/api_exception.dart';
import '../../../core/providers.dart';
import '../../../core/storage/local_db.dart';
import '../../../core/sync/sync_client.dart';
import '../../authentication/application/session_controller.dart';
import '../../invoices/data/invoice_outbox.dart';

class GpsPoint {
  const GpsPoint({
    required this.clientPointId,
    required this.latitude,
    required this.longitude,
    required this.recordedAt,
    this.accuracyMeters,
    this.speedMps,
    this.headingDegrees,
    this.eventType = 'track',
    this.uploaded = 0,
  });

  final String clientPointId;
  final double latitude;
  final double longitude;
  final DateTime recordedAt;
  final double? accuracyMeters;
  final double? speedMps;
  final int? headingDegrees;
  final String eventType;

  /// 0 = waiting, 1 = acknowledged by the server, -1 = rejected by the server.
  final int uploaded;

  Map<String, Object?> toRow() => {
        'client_point_id': clientPointId,
        'latitude': latitude,
        'longitude': longitude,
        'accuracy_meters': accuracyMeters,
        'speed_mps': speedMps,
        'heading_degrees': headingDegrees,
        'event_type': eventType,
        'recorded_at': recordedAt.toUtc().toIso8601String(),
        'uploaded': uploaded,
      };

  factory GpsPoint.fromRow(Map<String, Object?> r) => GpsPoint(
        clientPointId: r['client_point_id'] as String,
        latitude: (r['latitude'] as num).toDouble(),
        longitude: (r['longitude'] as num).toDouble(),
        accuracyMeters: (r['accuracy_meters'] as num?)?.toDouble(),
        speedMps: (r['speed_mps'] as num?)?.toDouble(),
        headingDegrees: r['heading_degrees'] as int?,
        eventType: r['event_type'] as String,
        recordedAt: DateTime.parse(r['recorded_at'] as String),
        uploaded: (r['uploaded'] as int?) ?? 0,
      );

  /// Point as accepted by `GpsPointsSyncHandler::rules()`. Out-of-range optional values are omitted.
  Map<String, dynamic> toPayload() => {
        'client_point_id': clientPointId,
        'latitude': double.parse(latitude.toStringAsFixed(7)),
        'longitude': double.parse(longitude.toStringAsFixed(7)),
        if (accuracyMeters != null && accuracyMeters! >= 0 && accuracyMeters! <= 100000)
          'accuracy_meters': double.parse(accuracyMeters!.toStringAsFixed(2)),
        if (speedMps != null && speedMps! >= 0 && speedMps! <= 200) 'speed_mps': double.parse(speedMps!.toStringAsFixed(2)),
        if (headingDegrees != null && headingDegrees! >= 0 && headingDegrees! <= 359) 'heading_degrees': headingDegrees,
        'event_type': eventType,
        'recorded_at': recordedAt.toUtc().toIso8601String(),
      };
}

class GpsUploadResult {
  const GpsUploadResult({required this.uploaded, required this.rejected, required this.remaining, this.error});

  final int uploaded;
  final int rejected;
  final int remaining;
  final ApiException? error;
}

/// Local queue of recorded points and their upload through `POST /mobile/sync` (`gps_points`).
/// Points stay on the device until the server acknowledges them; the server ignores a point it
/// already holds (unique per device + client_point_id), so re-sending after a failure is safe.
///
/// The server credits points to whoever uploads them, so each point is saved with the user it
/// was recorded for, and only the signed-in user's points are counted, shown and sent. Another
/// user's waiting points are kept until they sign in on this phone again.
class GpsStore {
  GpsStore(this._db, this._sync, {String Function()? owner}) : _owner = owner ?? (() => '');

  final LocalDb _db;
  final SyncClient _sync;
  final String Function() _owner;

  Future<void> insert(GpsPoint point) async {
    final db = await _db.db;
    await db.insert('gps_points', {...point.toRow(), 'user_id': _owner()}, conflictAlgorithm: ConflictAlgorithm.ignore);
  }

  Future<int> pendingCount() async {
    final db = await _db.db;
    return Sqflite.firstIntValue(await db.rawQuery('SELECT COUNT(*) FROM gps_points WHERE uploaded = 0 AND user_id = ?', [_owner()])) ?? 0;
  }

  /// Most recently recorded point (any upload state), or null.
  Future<GpsPoint?> lastPoint() async {
    final db = await _db.db;
    final rows = await db.query('gps_points', where: 'user_id = ?', whereArgs: [_owner()], orderBy: 'recorded_at DESC', limit: 1);
    return rows.isEmpty ? null : GpsPoint.fromRow(rows.first);
  }

  /// Points the server refused (they cannot succeed unchanged).
  Future<int> rejectedCount() async {
    final db = await _db.db;
    return Sqflite.firstIntValue(await db.rawQuery('SELECT COUNT(*) FROM gps_points WHERE uploaded = -1 AND user_id = ?', [_owner()])) ?? 0;
  }

  Future<List<GpsPoint>> pending({int limit = AppConfig.gpsPointsPerUpload}) async {
    final db = await _db.db;
    final rows = await db.query('gps_points',
        where: 'uploaded = 0 AND user_id = ?', whereArgs: [_owner()], orderBy: 'recorded_at ASC', limit: limit);
    return rows.map(GpsPoint.fromRow).toList();
  }

  /// Points recorded on this device since [since] (for the local route map).
  Future<List<GpsPoint>> since(DateTime since) async {
    final db = await _db.db;
    final rows = await db.query('gps_points',
        where: 'recorded_at >= ? AND user_id = ?', whereArgs: [since.toUtc().toIso8601String(), _owner()], orderBy: 'recorded_at ASC');
    return rows.map(GpsPoint.fromRow).toList();
  }

  /// Uploads waiting points in chunks. Stops at the first transport failure.
  Future<GpsUploadResult> upload() async {
    var uploaded = 0;
    var rejected = 0;
    ApiException? error;
    final db = await _db.db;
    for (var guard = 0; guard < 50; guard++) {
      final batch = await pending();
      if (batch.isEmpty) break;
      try {
        final id = SyncClient.newId();
        final acks = await _sync.send([
          SyncItem(
            clientTransactionId: id,
            type: 'gps_points',
            clientCreatedAt: DateTime.now().toUtc().toIso8601String(),
            payload: {'points': batch.map((p) => p.toPayload()).toList()},
          ),
        ]);
        final ack = acks.where((a) => a.clientTransactionId == id).firstOrNull;
        final ids = batch.map((p) => p.clientPointId).toList();
        final marks = List.filled(ids.length, '?').join(',');
        if (ack != null && ack.isConfirmed) {
          await db.rawUpdate(
              'UPDATE gps_points SET uploaded = 1, uploaded_at = ? WHERE client_point_id IN ($marks)',
              [DateTime.now().toUtc().toIso8601String(), ...ids]);
          uploaded += ids.length;
        } else if (ack != null && ack.status == SyncItemStatus.rejected) {
          await db.rawUpdate('UPDATE gps_points SET uploaded = -1 WHERE client_point_id IN ($marks)', ids);
          rejected += ids.length;
          error = ApiException(
              kind: ApiFailureKind.rejected, message: ack.errorMessage ?? 'The server rejected the points.', code: ack.errorCode);
        } else {
          error = ApiException(kind: ApiFailureKind.server, message: ack?.errorMessage ?? 'The server did not confirm the points.');
          break;
        }
      } on ApiException catch (e) {
        error = e;
        break;
      }
    }
    return GpsUploadResult(uploaded: uploaded, rejected: rejected, remaining: await pendingCount(), error: error);
  }

  /// Deletes acknowledged points older than [keep]. The server keeps the record.
  Future<void> purgeUploaded({Duration keep = const Duration(days: 2)}) async {
    final db = await _db.db;
    final cutoff = DateTime.now().toUtc().subtract(keep).toIso8601String();
    await db.delete('gps_points', where: 'uploaded <> 0 AND recorded_at < ?', whereArgs: [cutoff]);
  }
}

final gpsStoreProvider = Provider<GpsStore>((ref) => GpsStore(
      ref.watch(localDbProvider),
      ref.watch(syncClientProvider),
      owner: () => ref.read(sessionProvider).user?.id ?? '',
    ));
