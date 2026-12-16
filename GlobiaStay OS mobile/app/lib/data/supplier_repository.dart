import '../core/api_client.dart';
import '../core/local_store.dart';
import 'models.dart';

/// Thin repository over the /api/supplier/* endpoints. Throws [ApiException]
/// with a user-facing message on a business (non-success) response.
///
/// Offline-first: successful GETs are cached; when the network call *throws*
/// (no connectivity / server unreachable) reads fall back to the last cached
/// JSON, and front-desk writes are queued to the outbox to replay on reconnect.
/// A returned non-2xx with a JSON body is a business rejection — surfaced as an
/// [ApiException], never cached or queued.
class SupplierRepository {
  final ApiClient _api = ApiClient.instance;
  final LocalStore _store = LocalStore.instance;

  Future<void> login(String email, String password) async {
    final r = await _api.post('/auth/login', body: {'email': email, 'password': password});
    final data = r.data;
    if (r.statusCode == 200 && data?['status'] == true) {
      final d = data['data'] as Map;
      await _api.saveTokens(d['access_token'] as String, d['refresh_token'] as String);
      return;
    }
    throw ApiException(_msg(data, 'Could not log in. Check your email and password.'));
  }

  Future<void> logout() => _api.clearTokens();
  Future<bool> hasSession() => _api.hasSession();

  Future<SupplierMe> me() async {
    final r = await _api.get('/me');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return SupplierMe.fromJson(r.data['data'] as Map);
    }
    throw ApiException(_msg(r.data, 'Could not load your account.'));
  }

  Future<(List<Property>, PropertyQuota)> properties() async {
    final r = await _api.get('/properties');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      final d = r.data['data'] as Map;
      final list = ((d['properties'] as List?) ?? [])
          .map((e) => Property.fromJson(e as Map))
          .toList();
      final quota = PropertyQuota.fromJson((d['quota'] as Map?) ?? const {});
      return (list, quota);
    }
    throw ApiException(_msg(r.data, 'Could not load your hotels.'));
  }

  // ---- Phase 2: front desk + reservations ----

  Future<FrontDeskOverview> frontDeskOverview({int? stayId, String? date}) async {
    final key = 'overview:${stayId ?? 0}';
    final data = await _getCached(key, '/frontdesk/overview', {
      if (stayId != null && stayId > 0) 'stay_id': stayId,
      'date': ?date,
    }, 'Could not load the front desk.');
    return FrontDeskOverview.fromJson(data);
  }

  Future<List<ResvSummary>> reservations({int? stayId, String? status, String? q}) async {
    // Only the unfiltered list is cached (the offline fallback); a search query
    // still filters the cached list client-side when offline.
    final key = 'reservations:${stayId ?? 0}';
    final useCacheKey = (status == null || status.isEmpty);
    final data = await _getCached(
      useCacheKey ? key : null,
      '/reservations',
      {
        if (stayId != null && stayId > 0) 'stay_id': stayId,
        if (status != null && status.isNotEmpty) 'status': status,
        if (q != null && q.isNotEmpty) 'q': q,
      },
      'Could not load reservations.',
    );
    var list = ((data['reservations'] as List?) ?? []).map((e) => ResvSummary.fromJson(e as Map)).toList();
    // When served from cache (offline), apply the search text locally.
    if (q != null && q.trim().isNotEmpty) {
      final needle = q.trim().toLowerCase();
      list = list.where((r) =>
          ('${r.guestName} ${r.phone} ${r.invoiceId}').toLowerCase().contains(needle)).toList();
    }
    return list;
  }

  Future<ResvDetail> reservationDetail(String invoiceId) async {
    final data = await _getCached('detail:$invoiceId', '/reservations/$invoiceId', null,
        'Could not load this reservation.');
    return ResvDetail.fromJson(data);
  }

  /// GET that caches the `data` object on success and, if the request *throws*
  /// (offline / unreachable), returns the last cached `data` for [cacheKey].
  /// A returned non-2xx is a business error → [ApiException] (not cached).
  Future<Map> _getCached(String? cacheKey, String path, Map<String, dynamic>? query, String fallbackMsg) async {
    try {
      final r = await _api.get(path, query: query);
      if (r.statusCode == 200 && r.data?['status'] == true) {
        final data = r.data['data'] as Map;
        if (cacheKey != null) { await _store.putCache(cacheKey, data); }
        return data;
      }
      throw ApiException(_msg(r.data, fallbackMsg));
    } on ApiException {
      rethrow;
    } catch (_) {
      // Transport failure — try the cache.
      if (cacheKey != null) {
        final cached = await _store.getCache(cacheKey);
        if (cached is Map) return cached;
      }
      throw ApiException('You’re offline and this hasn’t been loaded yet.');
    }
  }

  // ---- Phase 3: front-desk write path ----

  /// The physical rooms a guest can be assigned for this booking's room type.
  Future<List<AssignableRoom>> assignableRooms(String invoiceId) async {
    final r = await _api.get('/reservations/$invoiceId/assignable-rooms');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      final list = (r.data['data']['rooms'] as List?) ?? [];
      return list.map((e) => AssignableRoom.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load assignable rooms.'));
  }

  /// Check a guest in, optionally assigning a physical room.
  Future<ActionResult> checkIn(String invoiceId, {int? physicalRoomId}) async {
    final r = await _api.post('/reservations/$invoiceId/check-in',
        body: {if (physicalRoomId != null && physicalRoomId > 0) 'physical_room_id': physicalRoomId});
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ActionResult.fromJson(r.data as Map);
    }
    throw ApiException(_msg(r.data, 'Could not check the guest in.'));
  }

  /// Check a guest out — finalizes the folio, posts to GL, releases the earning.
  Future<ActionResult> checkOut(String invoiceId) async {
    final r = await _api.post('/reservations/$invoiceId/check-out');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ActionResult.fromJson(r.data as Map);
    }
    throw ApiException(_msg(r.data, 'Could not check the guest out.'));
  }

  /// Record a desk payment against a reservation's folio.
  Future<ActionResult> takePayment(String invoiceId, {double? amount, required String tender}) async {
    final r = await _api.post('/reservations/$invoiceId/payment', body: {
      if (amount != null && amount > 0) 'amount': amount,
      'tender': tender,
    });
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ActionResult.fromJson(r.data as Map);
    }
    throw ApiException(_msg(r.data, 'Could not record the payment.'));
  }

  // ---- offline-aware write wrappers (used by the UI) ----
  // Each tries the live call; a *business* rejection (ApiException) propagates,
  // but a transport failure enqueues the write to the outbox and returns a
  // synthetic "queued" result so the desk can carry on. The SyncService later
  // replays the raw methods above. Idempotency refs on the server make a replay
  // of a write that actually landed a safe no-op.

  Future<ActionResult> checkInQueued(String invoiceId, {int? physicalRoomId, String? guestName}) async {
    try {
      return await checkIn(invoiceId, physicalRoomId: physicalRoomId);
    } on ApiException {
      rethrow;
    } catch (_) {
      await _store.enqueue(OutboxItem(
        action: 'check_in', invoiceId: invoiceId,
        payload: {'physical_room_id': ?physicalRoomId},
        label: 'Check in${guestName != null ? ' · $guestName' : ''}',
      ));
      return ActionResult(ok: true, stayState: 'checked_in', message: 'Queued — will check in when back online.');
    }
  }

  Future<ActionResult> checkOutQueued(String invoiceId, {String? guestName}) async {
    try {
      return await checkOut(invoiceId);
    } on ApiException {
      rethrow;
    } catch (_) {
      await _store.enqueue(OutboxItem(
        action: 'check_out', invoiceId: invoiceId, payload: const {},
        label: 'Check out${guestName != null ? ' · $guestName' : ''}',
      ));
      return ActionResult(ok: true, stayState: 'checked_out', message: 'Queued — will check out when back online.');
    }
  }

  Future<ActionResult> takePaymentQueued(String invoiceId, {double? amount, required String tender, String? guestName}) async {
    try {
      return await takePayment(invoiceId, amount: amount, tender: tender);
    } on ApiException {
      rethrow;
    } catch (_) {
      await _store.enqueue(OutboxItem(
        action: 'payment', invoiceId: invoiceId,
        payload: {'amount': ?amount, 'tender': tender},
        ref: 'apipay:$invoiceId:${(amount ?? 0).toStringAsFixed(2)}:$tender',
        label: 'Payment${amount != null ? ' ${amount.toStringAsFixed(0)}' : ''} ($tender)',
      ));
      return ActionResult(ok: true, paymentStatus: 'partially_paid', message: 'Queued — payment will post when back online.');
    }
  }

  /// The sellable room types + rate options for a property (walk-in form).
  Future<List<SellableRoom>> sellableRooms(int stayId) async {
    final r = await _api.get('/stays/$stayId/sellable-rooms');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      final list = (r.data['data']['rooms'] as List?) ?? [];
      return list.map((e) => SellableRoom.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load rooms.'));
  }

  /// Assignable physical rooms for a room TYPE at a property (walk-in picker).
  Future<List<AssignableRoom>> walkinRoomsForType(int stayId, int roomTypeId) async {
    final r = await _api.get('/stays/$stayId/assignable-rooms', query: {'room_type_id': roomTypeId});
    if (r.statusCode == 200 && r.data?['status'] == true) {
      final list = (r.data['data']['rooms'] as List?) ?? [];
      return list.map((e) => AssignableRoom.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load rooms.'));
  }

  /// Create a walk-in booking. Returns the raw data map (invoice_id, stay_state…).
  Future<Map> createWalkIn(Map<String, dynamic> body) async {
    final r = await _api.post('/walk-in', body: body);
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return r.data['data'] as Map;
    }
    throw ApiException(_msg(r.data, 'Could not create the reservation.'));
  }

  // ---- tape chart + owner analytics ----

  Future<RoomBoard> roomBoard(int stayId) async {
    final data = await _getCached('roomboard:$stayId', '/stays/$stayId/room-board', null,
        'Could not load the room board.');
    return RoomBoard.fromJson(data);
  }

  Future<OwnerAnalytics> analytics() async {
    final data = await _getCached('analytics', '/analytics', null, 'Could not load analytics.');
    return OwnerAnalytics.fromJson(data);
  }

  // ---- outbox introspection (for the sync badge / list) ----
  Future<int> pendingWrites() => _store.pendingCount();
  Future<int> pendingWritesFor(String invoiceId) => _store.pendingCountFor(invoiceId);
  Future<List<OutboxItem>> pendingList() => _store.pending();

  String _msg(dynamic data, String fallback) {
    if (data is Map && data['message'] is String && (data['message'] as String).isNotEmpty) {
      return data['message'] as String;
    }
    return fallback;
  }
}

class ApiException implements Exception {
  final String message;
  ApiException(this.message);
  @override
  String toString() => message;
}
