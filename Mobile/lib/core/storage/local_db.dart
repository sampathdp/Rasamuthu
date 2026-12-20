import 'dart:convert';

import 'package:path/path.dart' as p;
import 'package:sqflite/sqflite.dart';

/// Local SQLite store, used only where persistence is required:
///
/// - `outbox`: invoices submitted through mobile sync until the server acknowledges them.
///   A row keeps the exact JSON payload and its client_transaction_id so a retry is
///   byte-identical and the server answers `duplicate` instead of creating a second invoice.
/// - `gps_points`: location points recorded while tracking is on, until uploaded.
/// - `snapshot` and `kv`: the daily download used to bill without a connection, and the saved
///   sign-in profile (see `SnapshotStore`).
class LocalDb {
  LocalDb._(this._factory, this._path);

  static final LocalDb instance = LocalDb._(null, null);

  /// For tests: an isolated database through sqflite_common_ffi.
  factory LocalDb.forTesting(DatabaseFactory factory, String path) => LocalDb._(factory, path);

  final DatabaseFactory? _factory;
  final String? _path;
  Database? _db;

  static const _version = 5;

  Future<Database> get db async {
    if (_db != null) return _db!;
    final factory = _factory ?? databaseFactory;
    final path = _path ?? p.join(await getDatabasesPath(), 'rasamuthu_mobile.db');
    _db = await factory.openDatabase(
      path,
      options: OpenDatabaseOptions(version: _version, onCreate: _create, onUpgrade: _upgrade),
    );
    return _db!;
  }

  static Future<void> _create(Database db, int version) async {
    await db.execute('''
      CREATE TABLE outbox (
        client_transaction_id TEXT PRIMARY KEY,
        type TEXT NOT NULL,
        payload TEXT NOT NULL,
        summary TEXT NOT NULL,
        client_created_at TEXT NOT NULL,
        status TEXT NOT NULL,
        attempts INTEGER NOT NULL DEFAULT 0,
        last_attempt_at TEXT,
        server_id TEXT,
        server_reference TEXT,
        error_code TEXT,
        error_message TEXT,
        user_id TEXT
      )
    ''');
    await db.execute('''
      CREATE TABLE gps_points (
        client_point_id TEXT PRIMARY KEY,
        latitude REAL NOT NULL,
        longitude REAL NOT NULL,
        accuracy_meters REAL,
        speed_mps REAL,
        heading_degrees INTEGER,
        event_type TEXT NOT NULL,
        recorded_at TEXT NOT NULL,
        uploaded INTEGER NOT NULL DEFAULT 0,
        uploaded_at TEXT,
        user_id TEXT
      )
    ''');
    await db.execute('CREATE INDEX gps_points_uploaded ON gps_points(uploaded, recorded_at)');
    await _createOfflineTables(db);
    await _createNumberTables(db);
  }

  static Future<void> _upgrade(Database db, int oldVersion, int newVersion) async {
    if (oldVersion < 2) await _createOfflineTables(db);
    if (oldVersion < 3) await _createNumberTables(db);
    if (oldVersion < 4) await _addOwner(db, 'gps_points');
    if (oldVersion < 5) await _addOwner(db, 'outbox');
  }

  /// Rows saved before the update belong to whoever is signed in now. When nobody is, the
  /// owner is unknown: they stay on the phone and are never sent under another name.
  static Future<void> _addOwner(Database db, String table) async {
    await db.execute('ALTER TABLE $table ADD COLUMN user_id TEXT');
    final rows = await db.query('kv', where: 'key = ?', whereArgs: ['session_profile'], limit: 1);
    if (rows.isEmpty) return;
    final user = (jsonDecode(rows.first['value'] as String) as Map)['user'];
    final id = user is Map ? user['id'] : null;
    if (id != null) await db.update(table, {'user_id': '$id'});
  }

  /// `number_blocks`: invoice numbers reserved by the server for this phone. `next_number` moves
  /// forward each time an invoice is numbered, so a number is never handed out twice.
  static Future<void> _createNumberTables(Database db) async {
    await db.execute('''
      CREATE TABLE number_blocks (
        block_id TEXT PRIMARY KEY,
        prefix TEXT NOT NULL,
        year INTEGER NOT NULL,
        padding INTEGER NOT NULL,
        start_number INTEGER NOT NULL,
        end_number INTEGER NOT NULL,
        next_number INTEGER NOT NULL
      )
    ''');
  }

  /// `snapshot`: one JSON document per section of the daily download (customers, products,
  /// prices, stock...). `kv`: small values such as the saved profile of the signed-in user.
  static Future<void> _createOfflineTables(Database db) async {
    await db.execute('CREATE TABLE snapshot (section TEXT PRIMARY KEY, json TEXT NOT NULL)');
    await db.execute('CREATE TABLE kv (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
  }

  Future<void> close() async {
    await _db?.close();
    _db = null;
  }
}
