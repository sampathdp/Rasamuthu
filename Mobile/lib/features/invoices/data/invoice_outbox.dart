import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:sqflite/sqflite.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/providers.dart';
import '../../../core/storage/local_db.dart';
import '../../../core/sync/sync_client.dart';
import '../../../core/utils/json.dart' hide Ref;
import '../../authentication/application/session_controller.dart';
import '../../customers/data/customer_repository.dart';

/// Outbox entry status. Only [synced] means the server holds the invoice.
enum OutboxStatus {
  /// Saved locally; the server has not confirmed it (never sent, network failure, server error).
  pending,

  /// Server acknowledged `processed` or `duplicate`.
  synced,

  /// Server refused it permanently (validation or business rule). Never retried unchanged.
  rejected,
}

class OutboxEntry {
  const OutboxEntry({
    required this.clientTransactionId,
    required this.type,
    required this.payloadJson,
    required this.summary,
    required this.clientCreatedAt,
    required this.status,
    this.attempts = 0,
    this.lastAttemptAt,
    this.serverId,
    this.serverReference,
    this.errorCode,
    this.errorMessage,
  });

  final String clientTransactionId;
  final String type;

  /// Exact JSON sent on every attempt, so retries hash identically on the server.
  final String payloadJson;

  /// Display data (customer name, line count, preview total) — never sent.
  final Map<String, dynamic> summary;
  final String clientCreatedAt;
  final OutboxStatus status;
  final int attempts;
  final String? lastAttemptAt;
  final String? serverId;
  final String? serverReference;
  final String? errorCode;
  final String? errorMessage;

  String get customerName => asString(summary['customer_name']) ?? 'Customer';

  factory OutboxEntry.fromRow(Map<String, Object?> r) => OutboxEntry(
    clientTransactionId: r['client_transaction_id'] as String,
    type: r['type'] as String,
    payloadJson: r['payload'] as String,
    summary: asMap(jsonDecode(r['summary'] as String)) ?? const {},
    clientCreatedAt: r['client_created_at'] as String,
    status: OutboxStatus.values.byName(r['status'] as String),
    attempts: (r['attempts'] as int?) ?? 0,
    lastAttemptAt: r['last_attempt_at'] as String?,
    serverId: r['server_id'] as String?,
    serverReference: r['server_reference'] as String?,
    errorCode: r['error_code'] as String?,
    errorMessage: r['error_message'] as String?,
  );
}

/// Outcome of one submission attempt.
class SubmitOutcome {
  const SubmitOutcome({required this.entry, this.errorDetails, this.transportError});

  final OutboxEntry entry;
  final Map<String, dynamic>? errorDetails;

  /// Set when the request did not get an acknowledgement (network, 5xx, 401/403).
  final ApiException? transportError;

  bool get confirmed => entry.status == OutboxStatus.synced;
  bool get rejected => entry.status == OutboxStatus.rejected;
  bool get unconfirmed => entry.status == OutboxStatus.pending;
}

/// Outcome of retrying every pending entry.
class RetryResult {
  const RetryResult({required this.confirmed, this.transportError});

  final int confirmed;

  /// Set when a request got no acknowledgement; the remaining entries were not tried.
  final ApiException? transportError;

  bool get networkFailure => transportError?.kind == ApiFailureKind.network;
}

/// Sends invoices through `POST /mobile/sync` (`sales_invoice`), which creates **and posts**
/// the invoice with server pricing, tax, discount limits, credit and stock checks.
///
/// Exactly-once rules:
/// 1. The entry (id + exact payload) is written locally **before** the first request.
/// 2. Retries resend the same id and the same bytes. The server answers `duplicate` with the
///    original invoice if it already applied it, so no second invoice can be created.
/// 3. Only a `processed`/`duplicate` acknowledgement marks the entry synced.
///
/// The server records a document under whoever sends it, so each entry is saved with the user
/// who made it, and only the signed-in user's entries are listed and sent. Another user's
/// waiting documents are kept until they sign in on this phone again.
class InvoiceOutbox {
  InvoiceOutbox(this._db, this._sync, {this.type = invoiceType, this.noun = 'invoice', String Function()? owner, this.onConfirmed, InvoiceOutbox? customers})
      : _owner = owner ?? (() => ''),
        _customers = customers;

  final LocalDb _db;
  final SyncClient _sync;
  final String Function() _owner;

  /// Customers added on this phone. A document for one of them is held back until the server
  /// has the customer, because the server would refuse it for good otherwise.
  final InvoiceOutbox? _customers;

  /// Called each time the server confirms an entry.
  final void Function()? onConfirmed;

  /// The sync item type this outbox sends and lists; each document type keeps its own entries.
  final String type;

  /// How messages stored on an entry name the document ('invoice', 'receipt').
  final String noun;

  static const _table = 'outbox';
  static const invoiceType = 'sales_invoice';
  static const receiptType = 'customer_receipt';
  static const returnType = 'sales_return';

  /// Customers added on the phone. `server_id` holds the public id the phone chose for them.
  static const customerType = 'customer';

  /// Shop positions read on the phone. `server_id` holds the customer's public id.
  static const locationType = 'customer_location';

  Future<OutboxEntry> enqueue({required Map<String, dynamic> payload, required Map<String, dynamic> summary, String? clientTransactionId, String? serverId}) async {
    final db = await _db.db;
    final id = clientTransactionId ?? SyncClient.newId();
    final now = DateTime.now().toUtc().toIso8601String();
    await db.insert(_table, {
      'client_transaction_id': id,
      'type': type,
      'payload': jsonEncode(payload),
      'summary': jsonEncode(summary),
      'client_created_at': now,
      'status': OutboxStatus.pending.name,
      'attempts': 0,
      'user_id': _owner(),
      'server_id': serverId,
    }, conflictAlgorithm: ConflictAlgorithm.abort);
    return _saved(id);
  }

  Future<OutboxEntry?> find(String id) async {
    final db = await _db.db;
    final rows = await db.query(_table, where: 'client_transaction_id = ? AND user_id = ?', whereArgs: [id, _owner()], limit: 1);
    return rows.isEmpty ? null : OutboxEntry.fromRow(rows.first);
  }

  /// An entry this object has just written, read back even if the user signed out meanwhile.
  Future<OutboxEntry> _saved(String id) async {
    final db = await _db.db;
    return OutboxEntry.fromRow((await db.query(_table, where: 'client_transaction_id = ?', whereArgs: [id], limit: 1)).first);
  }

  Future<List<OutboxEntry>> list({OutboxStatus? status}) async {
    final db = await _db.db;
    final rows = await db.query(
      _table,
      where: status == null ? 'type = ? AND user_id = ?' : 'type = ? AND user_id = ? AND status = ?',
      whereArgs: status == null ? [type, _owner()] : [type, _owner(), status.name],
      orderBy: 'client_created_at DESC',
    );
    return rows.map(OutboxEntry.fromRow).toList();
  }

  /// Identifies a sale by what was sold, to whom and from where, ignoring what the phone adds
  /// (invoice number, GPS fix). Two payloads with the same signature are the same sale.
  static String saleSignature(Map<String, dynamic> payload) {
    List<String> rows(String key) => [
      for (final row in asMapList(payload[key])) jsonEncode(Map.fromEntries(row.entries.toList()..sort((a, b) => a.key.compareTo(b.key)))),
    ]..sort();
    return jsonEncode([
      payload['customer_id'],
      payload['warehouse_id'],
      payload['sale_type'],
      payload['invoice_date'],
      (payload['notes'] ?? '').toString(),
      rows('items'),
      rows('returns'),
      rows('payments'),
    ]);
  }

  /// A saved entry holding the same sale as [payload]: one still waiting for the server, or one
  /// the server confirmed within [confirmedWithin] (its invoice may not be on the list yet).
  /// A representative who cannot see the first invoice tends to create it again.
  Future<OutboxEntry?> findSimilar(Map<String, dynamic> payload, {Duration confirmedWithin = const Duration(minutes: 10)}) async {
    final signature = saleSignature(payload);
    final cutoff = DateTime.now().toUtc().subtract(confirmedWithin);
    for (final e in await list()) {
      if (e.status == OutboxStatus.rejected) continue;
      if (e.status == OutboxStatus.synced && (DateTime.tryParse(e.clientCreatedAt)?.isBefore(cutoff) ?? true)) continue;
      final other = asMap(jsonDecode(e.payloadJson));
      if (other != null && saleSignature(other) == signature) return e;
    }
    return null;
  }

  /// Entries the server has not confirmed (pending or rejected).
  Future<List<OutboxEntry>> unconfirmed() async => (await list()).where((e) => e.status != OutboxStatus.synced).toList();

  /// The unconfirmed entry that creates the customer [customerId], if any.
  Future<OutboxEntry?> unconfirmedCustomer(String customerId) async =>
      (await unconfirmed()).where((e) => e.type == customerType && e.serverId == customerId).firstOrNull;

  /// How many invoices, collections and returns on this phone wait for the customer [customerId].
  Future<int> documentsWaitingFor(String customerId) async {
    final db = await _db.db;
    final rows = await db.query(
      _table,
      columns: ['payload'],
      where: 'type NOT IN (?, ?) AND user_id = ? AND status = ?',
      whereArgs: [customerType, locationType, _owner(), OutboxStatus.pending.name],
    );
    return rows.where((r) => _customerIdOf(r['payload'] as String) == customerId).length;
  }

  static String? _customerIdOf(String payloadJson) {
    final payload = asMap(jsonDecode(payloadJson));
    return asString(payload?['customer_id'] ?? payload?['customer']);
  }

  /// Sends the customer of [entry] first when it was added on this phone. Returns the outcome
  /// to report when [entry] has to wait, or null when it can be sent.
  Future<SubmitOutcome?> _holdForCustomer(OutboxEntry entry) async {
    final customers = _customers;
    final customerId = customers == null ? null : _customerIdOf(entry.payloadJson);
    if (customers == null || customerId == null) return null;
    final customer = await customers.unconfirmedCustomer(customerId);
    if (customer == null) return null;
    final sent = await customers.send(customer.clientTransactionId);
    if (sent.confirmed) return null;
    await _update(await _db.db, entry.clientTransactionId, {
      'error_code': 'CUSTOMER_NOT_SENT',
      'error_message': sent.rejected
          ? 'The server refused the new customer ${customer.customerName}. Open the customer, correct it and send it again; this $noun follows by itself.'
          : 'Waiting for the new customer ${customer.customerName} to be sent first.',
    });
    return SubmitOutcome(entry: await _saved(entry.clientTransactionId), transportError: sent.transportError);
  }

  /// Sends in progress, per client transaction id. A second call for the same entry while
  /// one is in flight (double tap on Retry, or Retry racing the automatic resume retry)
  /// joins the running request instead of sending again.
  final Map<String, Future<SubmitOutcome>> _inFlight = {};

  /// Sends one stored entry (first attempt or retry). Rejected entries are not resent.
  Future<SubmitOutcome> send(String id) {
    final running = _inFlight[id];
    if (running != null) return running;
    // Block body on purpose: `remove` returns this same future, and returning it from
    // whenComplete would make the future wait for itself.
    final future = _send(id).whenComplete(() {
      _inFlight.remove(id);
    });
    _inFlight[id] = future;
    return future;
  }

  Future<SubmitOutcome> _send(String id) async {
    final entry = await find(id);
    if (entry == null) throw StateError('Outbox entry $id not found');
    if (entry.status != OutboxStatus.pending) return SubmitOutcome(entry: entry);

    final held = await _holdForCustomer(entry);
    if (held != null) return held;

    final db = await _db.db;
    final attemptAt = DateTime.now().toUtc().toIso8601String();
    try {
      final acks = await _sync.send([
        SyncItem(
          clientTransactionId: entry.clientTransactionId,
          type: entry.type,
          clientCreatedAt: entry.clientCreatedAt,
          payload: asMap(jsonDecode(entry.payloadJson)) ?? const {},
        ),
      ]);
      final ack = acks.where((a) => a.clientTransactionId == id).firstOrNull;
      if (ack == null) {
        await _update(db, id, {
          'attempts': entry.attempts + 1,
          'last_attempt_at': attemptAt,
          'error_code': 'NO_ACKNOWLEDGEMENT',
          'error_message': 'The server did not acknowledge this $noun. Retry to confirm.',
        });
        return SubmitOutcome(entry: await _saved(id));
      }
      if (ack.isConfirmed) {
        await _update(db, id, {
          'status': OutboxStatus.synced.name,
          'attempts': entry.attempts + 1,
          'last_attempt_at': attemptAt,
          // A `duplicate` acknowledgement carries the invoice number but no server id:
          // never replace a known value with null.
          'server_id': ack.serverId ?? entry.serverId,
          'server_reference': ack.serverReference ?? entry.serverReference,
          'error_code': null,
          'error_message': null,
        });
        onConfirmed?.call();
      } else if (ack.status == SyncItemStatus.rejected) {
        await _update(db, id, {
          'status': OutboxStatus.rejected.name,
          'attempts': entry.attempts + 1,
          'last_attempt_at': attemptAt,
          'error_code': ack.errorCode,
          'error_message': _refusal(ack),
        });
      } else {
        // `failed`: unexpected server error, safe to retry with the same id.
        await _update(db, id, {
          'attempts': entry.attempts + 1,
          'last_attempt_at': attemptAt,
          'error_code': ack.errorCode ?? 'SERVER_ERROR',
          'error_message': ack.errorMessage ?? 'The server could not process the $noun; retry later.',
        });
      }
      return SubmitOutcome(entry: await _saved(id), errorDetails: ack.errorDetails);
    } on ApiException catch (e) {
      // No acknowledgement: the outcome is unknown, so the entry stays pending with the same id.
      await _update(db, id, {
        'attempts': entry.attempts + 1,
        'last_attempt_at': attemptAt,
        'error_code': e.code ?? e.kind.name,
        'error_message': e.userMessage,
      });
      return SubmitOutcome(entry: await _saved(id), transportError: e);
    }
  }

  /// A refused customer is corrected later from its saved message, so name the wrong fields.
  String? _refusal(SyncAck ack) {
    final fields = [for (final messages in (ack.errorDetails ?? const {}).values) if (messages is List) ...messages.map((m) => '$m')];
    return type == customerType && ack.errorCode == 'VALIDATION_FAILED' && fields.isNotEmpty ? fields.join('\n') : ack.errorMessage;
  }

  /// Retries every pending entry. Returns how many became confirmed.
  Future<int> retryPending() async => (await retryPendingDetailed()).confirmed;

  /// Retries every pending entry, oldest first. Stops at the first request that got no
  /// acknowledgement (no network, server down, signed out, device not assigned): the same
  /// failure would hit every remaining entry, and each attempt costs a timeout.
  Future<RetryResult> retryPendingDetailed() async {
    var confirmed = 0;
    final owner = _owner();
    final pending = (await list(status: OutboxStatus.pending)).reversed;
    for (final e in pending) {
      // Signed out or someone else signed in while sending: the rest wait for their owner.
      if (_owner() != owner) break;
      final outcome = await send(e.clientTransactionId);
      if (outcome.confirmed) confirmed++;
      if (outcome.transportError != null) return RetryResult(confirmed: confirmed, transportError: outcome.transportError);
    }
    return RetryResult(confirmed: confirmed);
  }

  /// Removes a rejected entry (the representative will correct and create a new invoice).
  /// Pending entries cannot be discarded: the server may already hold them.
  Future<void> discardRejected(String id) async {
    final entry = await find(id);
    if (entry == null || entry.status != OutboxStatus.rejected) return;
    final db = await _db.db;
    await db.delete(_table, where: 'client_transaction_id = ?', whereArgs: [id]);
  }

  /// Removes confirmed entries older than [age]; the server is the record.
  Future<void> pruneSynced({Duration age = const Duration(days: 7)}) async {
    final db = await _db.db;
    final cutoff = DateTime.now().toUtc().subtract(age).toIso8601String();
    await db.delete(_table, where: 'type = ? AND status = ? AND client_created_at < ?', whereArgs: [type, OutboxStatus.synced.name, cutoff]);
  }

  Future<void> _update(Database db, String id, Map<String, Object?> values) =>
      db.update(_table, values, where: 'client_transaction_id = ?', whereArgs: [id]);
}

final syncClientProvider = Provider<SyncClient>((ref) => SyncClient(ref.watch(apiClientProvider), ref.watch(deviceIdentityProvider)));

/// Who the entries of an outbox belong to.
String Function() outboxOwner(Ref ref) => () => ref.read(sessionProvider).user?.id ?? '';

/// Bumped when the server confirms an invoice, collection or return, so figures load again.
final documentsRevisionProvider = StateProvider<int>((ref) => 0);

void Function() bumpDocumentsRevision(Ref ref) => () => ref.read(documentsRevisionProvider.notifier).state++;

/// Customers added on this phone, waiting in the same exactly-once outbox.
final customerOutboxProvider = Provider<InvoiceOutbox>(
  (ref) => InvoiceOutbox(
    ref.watch(localDbProvider),
    ref.watch(syncClientProvider),
    type: InvoiceOutbox.customerType,
    noun: 'customer',
    owner: outboxOwner(ref),
    onConfirmed: () => ref.read(customerRevisionProvider.notifier).state++,
  ),
);

final customerLocationOutboxProvider = Provider<InvoiceOutbox>(
  (ref) => InvoiceOutbox(ref.watch(localDbProvider), ref.watch(syncClientProvider), type: InvoiceOutbox.locationType, noun: 'location', owner: outboxOwner(ref), customers: ref.watch(customerOutboxProvider)),
);

final invoiceOutboxProvider = Provider<InvoiceOutbox>(
  (ref) => InvoiceOutbox(ref.watch(localDbProvider), ref.watch(syncClientProvider), owner: outboxOwner(ref), onConfirmed: bumpDocumentsRevision(ref), customers: ref.watch(customerOutboxProvider)),
);

/// Unconfirmed invoices (pending or rejected), refreshed by invalidation.
final unconfirmedInvoicesProvider = FutureProvider.autoDispose<List<OutboxEntry>>((ref) => ref.watch(invoiceOutboxProvider).unconfirmed());

/// Customer returns waiting in the same exactly-once outbox, under their own type.
final returnOutboxProvider = Provider<InvoiceOutbox>(
  (ref) => InvoiceOutbox(ref.watch(localDbProvider), ref.watch(syncClientProvider), type: InvoiceOutbox.returnType, noun: 'return', owner: outboxOwner(ref), onConfirmed: bumpDocumentsRevision(ref), customers: ref.watch(customerOutboxProvider)),
);

/// Unconfirmed returns (pending or rejected), refreshed by invalidation.
final unconfirmedReturnsProvider = FutureProvider.autoDispose<List<OutboxEntry>>((ref) => ref.watch(returnOutboxProvider).unconfirmed());
