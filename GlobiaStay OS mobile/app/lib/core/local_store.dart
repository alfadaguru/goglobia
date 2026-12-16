import 'dart:async';
import 'dart:convert';
import 'package:flutter/foundation.dart';
import 'package:path/path.dart' as p;
import 'package:path_provider/path_provider.dart';
import 'package:sqflite/sqflite.dart';

/// On-device store for offline-first front desk.
///
/// Two tiny tables, no ORM / codegen:
///   • `cache`  — key → last JSON read-response + timestamp (read offline).
///   • `outbox` — ordered queue of pending WRITES made while offline (or that
///     failed), each carrying a stable idempotency ref so a replay on reconnect
///     can never double-post.
///
/// Every method is defensive: if the native sqlite DB can't open (e.g. a
/// unit-test host without the FFI libs) it degrades to in-memory maps so the
/// app still runs — it just won't persist across a cold start.
class LocalStore {
  LocalStore._();
  static final LocalStore instance = LocalStore._();

  Database? _db;
  bool _tried = false;

  // In-memory fallback (used when the native DB is unavailable).
  final Map<String, String> _memCache = {};
  final List<OutboxItem> _memOutbox = [];
  int _memSeq = 1;

  Future<Database?> _open() async {
    if (_db != null || _tried) return _db;
    _tried = true;
    try {
      final dir = await getApplicationDocumentsDirectory();
      final path = p.join(dir.path, 'globiastay_offline.db');
      _db = await openDatabase(
        path,
        version: 1,
        onCreate: (db, _) async {
          await db.execute('''
            CREATE TABLE cache (
              k TEXT PRIMARY KEY,
              json TEXT NOT NULL,
              ts INTEGER NOT NULL
            )''');
          await db.execute('''
            CREATE TABLE outbox (
              id INTEGER PRIMARY KEY AUTOINCREMENT,
              action TEXT NOT NULL,
              invoice_id TEXT,
              payload TEXT NOT NULL,
              ref TEXT,
              label TEXT,
              created INTEGER NOT NULL
            )''');
        },
      );
    } catch (e) {
      debugPrint('LocalStore: native DB unavailable, using memory ($e)');
      _db = null;
    }
    return _db;
  }

  // ---- read cache ----

  Future<void> putCache(String key, Object jsonValue) async {
    final blob = jsonEncode(jsonValue);
    final db = await _open();
    if (db == null) { _memCache[key] = blob; return; }
    try {
      await db.insert('cache', {'k': key, 'json': blob, 'ts': _now()},
          conflictAlgorithm: ConflictAlgorithm.replace);
    } catch (e) {
      _memCache[key] = blob;
    }
  }

  Future<dynamic> getCache(String key) async {
    final db = await _open();
    if (db == null) {
      final b = _memCache[key];
      return b == null ? null : jsonDecode(b);
    }
    try {
      final rows = await db.query('cache', columns: ['json'], where: 'k = ?', whereArgs: [key], limit: 1);
      if (rows.isEmpty) return null;
      return jsonDecode(rows.first['json'] as String);
    } catch (_) {
      final b = _memCache[key];
      return b == null ? null : jsonDecode(b);
    }
  }

  // ---- write outbox ----

  /// Enqueue a pending write. Returns the local queue id.
  Future<int> enqueue(OutboxItem item) async {
    final db = await _open();
    if (db == null) {
      final id = _memSeq++;
      _memOutbox.add(item.copyWith(id: id));
      return id;
    }
    try {
      return await db.insert('outbox', item.toRow());
    } catch (e) {
      final id = _memSeq++;
      _memOutbox.add(item.copyWith(id: id));
      return id;
    }
  }

  /// All pending writes, oldest first (drain order).
  Future<List<OutboxItem>> pending() async {
    final db = await _open();
    if (db == null) {
      final list = [..._memOutbox]..sort((a, b) => a.id.compareTo(b.id));
      return list;
    }
    try {
      final rows = await db.query('outbox', orderBy: 'id ASC');
      return rows.map(OutboxItem.fromRow).toList();
    } catch (_) {
      final list = [..._memOutbox]..sort((a, b) => a.id.compareTo(b.id));
      return list;
    }
  }

  Future<int> pendingCount() async => (await pending()).length;

  /// Count of pending writes that touch a given invoice (for a per-row badge).
  Future<int> pendingCountFor(String invoiceId) async =>
      (await pending()).where((o) => o.invoiceId == invoiceId).length;

  Future<void> remove(int id) async {
    final db = await _open();
    if (db == null) { _memOutbox.removeWhere((o) => o.id == id); return; }
    try {
      await db.delete('outbox', where: 'id = ?', whereArgs: [id]);
    } catch (_) {
      _memOutbox.removeWhere((o) => o.id == id);
    }
  }

  int _now() => DateTime.now().millisecondsSinceEpoch;
}

/// A queued offline write.
class OutboxItem {
  final int id;
  final String action; // check_in | check_out | payment | walk_in
  final String? invoiceId;
  final Map<String, dynamic> payload;
  final String? ref; // idempotency ref echoed to the server where supported
  final String label; // human line for the sync list
  final int created;

  OutboxItem({
    this.id = 0,
    required this.action,
    this.invoiceId,
    required this.payload,
    this.ref,
    required this.label,
    int? created,
  }) : created = created ?? DateTime.now().millisecondsSinceEpoch;

  OutboxItem copyWith({int? id}) => OutboxItem(
        id: id ?? this.id,
        action: action,
        invoiceId: invoiceId,
        payload: payload,
        ref: ref,
        label: label,
        created: created,
      );

  Map<String, dynamic> toRow() => {
        'action': action,
        'invoice_id': invoiceId,
        'payload': jsonEncode(payload),
        'ref': ref,
        'label': label,
        'created': created,
      };

  static OutboxItem fromRow(Map<String, Object?> r) => OutboxItem(
        id: (r['id'] as int?) ?? 0,
        action: r['action'] as String,
        invoiceId: r['invoice_id'] as String?,
        payload: (jsonDecode(r['payload'] as String) as Map).cast<String, dynamic>(),
        ref: r['ref'] as String?,
        label: (r['label'] as String?) ?? '',
        created: (r['created'] as int?) ?? 0,
      );
}
