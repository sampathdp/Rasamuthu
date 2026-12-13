import 'package:path/path.dart' as p;
import 'package:sqflite/sqflite.dart';

/// Local SQLite store, used only where persistence is required:
///
/// - `outbox`: invoices submitted through mobile sync until the server acknowledges them.
///   A row keeps the exact JSON payload and its client_transaction_id so a retry is
///   byte-identical and the server answers `duplicate` instead of creating a second invoice.
/// - `gps_points`: location points recorded while tracking is on, until uploaded.
class LocalDb {
  LocalDb._(this._factory, this._path);

  static final LocalDb instance = LocalDb._(null, null);

  /// For tests: an isolated database through sqflite_common_ffi.
  factory LocalDb.forTesting(DatabaseFactory factory, String path) => LocalDb._(factory, path);

  final DatabaseFactory? _factory;
  final String? _path;
  Database? _db;

  static const _version = 1;

  Future<Database> get db async {
    if (_db != null) return _db!;
    final factory = _factory ?? databaseFactory;
    final path = _path ?? p.join(await getDatabasesPath(), 'rasamuthu_mobile.db');
    _db = await factory.openDatabase(
      path,
      options: OpenDatabaseOptions(version: _version, onCreate: _create),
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
        error_message TEXT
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
        uploaded_at TEXT
      )
    ''');
    await db.execute('CREATE INDEX gps_points_uploaded ON gps_points(uploaded, recorded_at)');
  }

  Future<void> close() async {
    await _db?.close();
    _db = null;
  }
}
