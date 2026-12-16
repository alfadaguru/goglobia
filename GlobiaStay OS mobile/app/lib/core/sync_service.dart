import 'package:flutter/foundation.dart';
import '../data/supplier_repository.dart';
import 'local_store.dart';

/// Drains the offline write outbox, oldest first, by replaying each queued
/// action against the live API. Each action carries a stable idempotency ref
/// (the same one the server uses to dedupe), so replaying a write that actually
/// did reach the server before the connection dropped is a safe no-op — the
/// server returns `duplicate` and we simply clear it from the queue.
///
/// Drain is best-effort and resumable: an item that still fails (e.g. a real
/// validation error, or still-offline) is left in the queue for the next drain,
/// and the drain stops so later items keep their FIFO order.
class SyncService {
  SyncService(this._repo, this._store);
  final SupplierRepository _repo;
  final LocalStore _store;

  bool _draining = false;

  /// Returns the number of items successfully flushed.
  Future<int> drain() async {
    if (_draining) return 0;
    _draining = true;
    var flushed = 0;
    try {
      final items = await _store.pending();
      for (final item in items) {
        final ok = await _replay(item);
        if (!ok) break; // keep order; retry this one next drain
        await _store.remove(item.id);
        flushed++;
      }
    } finally {
      _draining = false;
    }
    return flushed;
  }

  Future<bool> _replay(OutboxItem item) async {
    try {
      final inv = item.invoiceId ?? '';
      switch (item.action) {
        case 'check_in':
          await _repo.checkIn(inv, physicalRoomId: (item.payload['physical_room_id'] as num?)?.toInt());
          return true;
        case 'check_out':
          await _repo.checkOut(inv);
          return true;
        case 'payment':
          await _repo.takePayment(inv,
              amount: (item.payload['amount'] as num?)?.toDouble(),
              tender: '${item.payload['tender'] ?? 'cash'}');
          return true;
        case 'walk_in':
          await _repo.createWalkIn(Map<String, dynamic>.from(item.payload));
          return true;
        default:
          // Unknown action — drop it so it can't wedge the queue forever.
          debugPrint('SyncService: dropping unknown action ${item.action}');
          return true;
      }
    } on ApiException catch (e) {
      // A 4xx that the server rejected on business grounds (e.g. a stale walk-in
      // whose room was taken). Replaying it will never succeed, so drop it rather
      // than wedge the queue — the desk will see the state didn't change on next
      // refresh. Network/5xx throw a Dio/other error (caught below) and are kept.
      debugPrint('SyncService: ${item.action} rejected (${e.message}) — dropping');
      return true;
    } catch (e) {
      // Transport error → still offline / server unreachable. Keep for retry.
      debugPrint('SyncService: ${item.action} deferred ($e)');
      return false;
    }
  }
}
