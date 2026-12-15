import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:sqflite/sqflite.dart';

import '../../features/authentication/application/session_controller.dart';
import '../../features/authentication/data/auth_models.dart';
import '../api/api_client.dart';
import '../device/device_identity.dart';
import '../errors/api_exception.dart';
import '../providers.dart';
import '../storage/local_db.dart';
import '../utils/format.dart';
import '../utils/json.dart';

/// Invoice numbers the server reserved for this representative's phone
/// (`INV-<rep code>-<year>-<number>`), so an invoice can be numbered and printed offline.
///
/// A number is taken inside one SQLite transaction that also moves the block's pointer, so even
/// a crash cannot give the same number to two invoices. Numbers are never handed back: an unused
/// number is just a gap in the sequence, which the server accepts.
class InvoiceNumbers {
  InvoiceNumbers(this._db, this._api, this._device);

  final LocalDb _db;
  final ApiClient _api;
  final DeviceIdentity _device;

  /// Ask the server for another block when fewer than this remain (also the server's rule).
  static const lowWater = 30;

  /// Numbers still unused for the current year.
  Future<int> remaining() async {
    final db = await _db.db;
    final year = int.parse(todayColombo().substring(0, 4));
    final rows = await db.rawQuery('SELECT COALESCE(SUM(end_number - next_number + 1), 0) AS n FROM number_blocks WHERE year = ? AND next_number <= end_number', [year]);
    return (rows.first['n'] as int?) ?? 0;
  }

  /// Takes the next unused number, or `null` when none is left for this year.
  Future<String?> take() async {
    final db = await _db.db;
    final year = int.parse(todayColombo().substring(0, 4));
    return db.transaction((txn) async {
      final rows = await txn.query('number_blocks',
          where: 'year = ? AND next_number <= end_number', whereArgs: [year], orderBy: 'start_number ASC', limit: 1);
      if (rows.isEmpty) return null;
      final b = rows.first;
      final number = b['next_number'] as int;
      await txn.update('number_blocks', {'next_number': number + 1}, where: 'block_id = ?', whereArgs: [b['block_id']]);
      return '${b['prefix']}-$year-${number.toString().padLeft(b['padding'] as int, '0')}';
    });
  }

  /// Asks the server for a block when the phone is running low. Returns false when nothing was
  /// added (still enough numbers, no connection, device not assigned).
  Future<bool> topUp() async {
    final left = await remaining();
    if (left > lowWater) return false;
    try {
      final facts = await _device.facts();
      final data = asMap(await _api.postData('mobile/invoice-number-blocks', headers: {'X-Device-Id': facts.identifier}, body: {'remaining': left})) ?? const {};
      final id = asString(data['block_id']);
      if (id == null) return false;
      final db = await _db.db;
      await db.insert(
        'number_blocks',
        {
          'block_id': id,
          'prefix': asString(data['prefix']),
          'year': asInt(data['year']),
          'padding': asInt(data['padding']) ?? 6,
          'start_number': asInt(data['start_number']),
          'end_number': asInt(data['end_number']),
          'next_number': asInt(data['start_number']),
        },
        conflictAlgorithm: ConflictAlgorithm.ignore,
      );
      return true;
    } on ApiException {
      return false;
    }
  }

  /// Removes everything. Used when a different representative signs in on this phone.
  Future<void> clear() async => (await _db.db).delete('number_blocks');
}

final invoiceNumbersProvider = Provider<InvoiceNumbers>(
  (ref) => InvoiceNumbers(ref.watch(localDbProvider), ref.watch(apiClientProvider), ref.watch(deviceIdentityProvider)),
);

/// How many invoice numbers this phone still holds (shown in More).
final invoiceNumbersLeftProvider = FutureProvider.autoDispose<int>((ref) => ref.watch(invoiceNumbersProvider).remaining());

/// True when the signed-in user may request numbers (an approved, sync-capable device).
bool canUseInvoiceNumbers(SessionState s) => s.status == SessionStatus.authenticated && s.deviceActive && s.can(Perm.mobileSync);
