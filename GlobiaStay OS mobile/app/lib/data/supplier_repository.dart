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

  // ---- P1: housekeeping actions ----

  Future<HkStatusModel> hkStatusModel(int stayId) async {
    final r = await _api.get('/stays/$stayId/hk/statuses');
    if (r.statusCode == 200 && r.data?['status'] == true) return HkStatusModel.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load housekeeping statuses.'));
  }

  Future<ActionResult> hkSetRoomStatus(int stayId, int physicalRoomId, String to) async {
    final r = await _api.post('/stays/$stayId/hk/room/$physicalRoomId/status', body: {'to': to});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not change the room status.'));
  }

  Future<ActionResult> roomMove(String invoiceId, int toRoomId) async {
    final r = await _api.post('/reservations/$invoiceId/room-move', body: {'to_room_id': toRoomId});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not move the guest.'));
  }

  Future<List<HkTask>> hkTasks(int stayId, {String? date}) async {
    final r = await _api.get('/stays/$stayId/hk/tasks', query: {'date': ?date});
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ((r.data['data']['tasks'] as List?) ?? []).map((e) => HkTask.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load housekeeping tasks.'));
  }

  Future<ActionResult> hkTaskAssign(int stayId, int taskId, String attendant) async {
    final r = await _api.post('/stays/$stayId/hk/tasks/$taskId/assign', body: {'attendant': attendant});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not assign the task.'));
  }

  Future<ActionResult> hkTaskStatus(int stayId, int taskId, String to) async {
    final r = await _api.post('/stays/$stayId/hk/tasks/$taskId/status', body: {'to': to});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not update the task.'));
  }

  Future<ActionResult> hkTaskInspect(int stayId, int taskId, {required bool pass, String failReason = ''}) async {
    final r = await _api.post('/stays/$stayId/hk/tasks/$taskId/inspect',
        body: {'result': pass ? 'pass' : 'fail', 'fail_reason': failReason});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not record the inspection.'));
  }

  // ---- P1: POS / F&B ----

  Future<List<PosOutlet>> posOutlets(int stayId) async {
    final r = await _api.get('/stays/$stayId/pos/outlets');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ((r.data['data']['outlets'] as List?) ?? []).map((e) => PosOutlet.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load outlets.'));
  }

  Future<List<PosMenuItem>> posMenu(int stayId, int outletId) async {
    final r = await _api.get('/stays/$stayId/pos/outlets/$outletId/menu');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ((r.data['data']['menu'] as List?) ?? []).map((e) => PosMenuItem.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load the menu.'));
  }

  Future<List<ChargeTarget>> posChargeTargets(int stayId) async {
    final r = await _api.get('/stays/$stayId/pos/charge-targets');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ((r.data['data']['targets'] as List?) ?? []).map((e) => ChargeTarget.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load in-house guests.'));
  }

  Future<PosOrder> posOpenOrder(int stayId, int outletId, {String tableLabel = '', String currency = 'USD'}) async {
    final r = await _api.post('/stays/$stayId/pos/orders',
        body: {'outlet_id': outletId, 'table_label': tableLabel, 'currency': currency});
    if (r.statusCode == 200 && r.data?['status'] == true) return PosOrder.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not open the order.'));
  }

  Future<PosOrder> posAddItem(int stayId, int orderId, int menuItemId, {int qty = 1}) async {
    final r = await _api.post('/stays/$stayId/pos/orders/$orderId/items', body: {'menu_item_id': menuItemId, 'qty': qty});
    if (r.statusCode == 200 && r.data?['status'] == true) return PosOrder.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not add the item.'));
  }

  Future<ActionResult> posSettle(int stayId, int orderId, {required String tender, String? invoiceId}) async {
    final r = await _api.post('/stays/$stayId/pos/orders/$orderId/settle',
        body: {'tender': tender, 'invoice_id': ?invoiceId});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not settle the order.'));
  }

  // ---- P2: rates ----

  Future<(List<RateRule>, Map<String, String>)> rateRules(int stayId) async {
    final r = await _api.get('/stays/$stayId/rate-rules');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      final d = r.data['data'] as Map;
      final rules = ((d['rules'] as List?) ?? []).map((e) => RateRule.fromJson(e as Map)).toList();
      final types = ((d['types'] as Map?) ?? {}).map((k, v) => MapEntry('$k', '$v')).cast<String, String>();
      return (rules, types);
    }
    throw ApiException(_msg(r.data, 'Could not load rate rules.'));
  }

  Future<ActionResult> rateRuleAdd(int stayId, Map<String, dynamic> body) async {
    final r = await _api.post('/stays/$stayId/rate-rules', body: body);
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not add the rate rule.'));
  }

  Future<ActionResult> rateRuleToggle(int stayId, int ruleId) async {
    final r = await _api.post('/stays/$stayId/rate-rules/$ruleId/toggle');
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not toggle the rule.'));
  }

  Future<ActionResult> rateRuleDelete(int stayId, int ruleId) async {
    final r = await _api.post('/stays/$stayId/rate-rules/$ruleId/delete');
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not delete the rule.'));
  }

  // ---- P2: calendar ----

  Future<CalendarGrid> calendarGrid(int stayId, {String? start, int nights = 14}) async {
    final r = await _api.get('/stays/$stayId/calendar', query: {'start': ?start, 'nights': nights});
    if (r.statusCode == 200 && r.data?['status'] == true) return CalendarGrid.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load the calendar.'));
  }

  Future<ActionResult> calendarSet(int stayId, Map<String, dynamic> body) async {
    final r = await _api.post('/stays/$stayId/calendar/set', body: body);
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not update the calendar.'));
  }

  Future<ActionResult> bulkPrice(int stayId, int roomId, Map<String, dynamic> body) async {
    final r = await _api.post('/stays/$stayId/rooms/$roomId/bulk-price', body: body);
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not set the price.'));
  }

  // ---- P2: RMS ----

  Future<RmsDashboard> rms(int stayId) async {
    final r = await _api.get('/stays/$stayId/rms');
    if (r.statusCode == 200 && r.data?['status'] == true) return RmsDashboard.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load revenue management.'));
  }

  // ---- P2: channel ----

  Future<ChannelInfo> channels(int stayId) async {
    final r = await _api.get('/stays/$stayId/channels');
    if (r.statusCode == 200 && r.data?['status'] == true) return ChannelInfo.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load channels.'));
  }

  Future<ActionResult> channelMapAdd(int stayId, Map<String, dynamic> body) async {
    final r = await _api.post('/stays/$stayId/channels/map', body: body);
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not add the mapping.'));
  }

  Future<ActionResult> channelMapDelete(int stayId, int mapId) async {
    final r = await _api.post('/stays/$stayId/channels/map/$mapId/delete');
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not remove the mapping.'));
  }

  // ---- P2: groups ----

  Future<List<GroupSummary>> groups(int stayId) async {
    final r = await _api.get('/stays/$stayId/groups');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ((r.data['data']['groups'] as List?) ?? []).map((e) => GroupSummary.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load groups.'));
  }

  Future<GroupDetail> groupDetail(int groupId) async {
    final r = await _api.get('/groups/$groupId');
    if (r.statusCode == 200 && r.data?['status'] == true) return GroupDetail.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load the group.'));
  }

  Future<ActionResult> groupStatus(int groupId, String to) async {
    final r = await _api.post('/groups/$groupId/status', body: {'to': to});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not change the group status.'));
  }

  Future<ActionResult> groupMemberAction(int memberId, String action) async {
    // action ∈ mark-paid | check-in | check-out
    final r = await _api.post('/groups/members/$memberId/$action');
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not complete that action.'));
  }

  // ---- P2: reviews + reputation ----

  Future<List<Review>> reviews({String? status}) async {
    final r = await _api.get('/reviews', query: {'status': ?status});
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ((r.data['data']['reviews'] as List?) ?? []).map((e) => Review.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load reviews.'));
  }

  Future<ActionResult> reviewStatus(int reviewId, String to) async {
    final r = await _api.post('/reviews/$reviewId/status', body: {'to': to});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not update the review.'));
  }

  Future<ActionResult> reviewReply(int reviewId, String reply) async {
    final r = await _api.post('/reviews/$reviewId/reply', body: {'reply': reply});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not save the reply.'));
  }

  Future<Reputation> reputation() async {
    final r = await _api.get('/reputation');
    if (r.statusCode == 200 && r.data?['status'] == true) return Reputation.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load reputation.'));
  }

  Future<String> reputationSuggest({required int rating, String? comment}) async {
    final r = await _api.post('/reputation/suggest', body: {'rating': rating, 'comment': ?comment});
    if (r.statusCode == 200 && r.data?['status'] == true) return '${r.data['data']['text'] ?? ''}';
    throw ApiException(_msg(r.data, 'Could not get a suggestion.'));
  }

  // ---- P3: service tickets ----

  Future<List<ServiceTicket>> tickets(int stayId, {String? status}) async {
    final r = await _api.get('/stays/$stayId/tickets', query: {'status': ?status});
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ((r.data['data']['tickets'] as List?) ?? []).map((e) => ServiceTicket.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load tickets.'));
  }

  Future<ActionResult> ticketAdd(int stayId, Map<String, dynamic> body) async {
    final r = await _api.post('/stays/$stayId/tickets', body: body);
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not create the ticket.'));
  }

  Future<ActionResult> ticketAction(int stayId, int ticketId, String action, {Map<String, dynamic>? body}) async {
    // action ∈ update | respond | escalate | recovery
    final r = await _api.post('/stays/$stayId/tickets/$ticketId/$action', body: body ?? const {});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not complete that action.'));
  }

  // ---- P3: guests CRM ----

  Future<List<GuestSummary>> guestsCrm({String? q}) async {
    final r = await _api.get('/guests', query: {'q': ?q});
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ((r.data['data']['guests'] as List?) ?? []).map((e) => GuestSummary.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load guests.'));
  }

  Future<GuestDetail> guestDetail(int guestId) async {
    final r = await _api.get('/guests/$guestId');
    if (r.statusCode == 200 && r.data?['status'] == true) return GuestDetail.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load the guest.'));
  }

  Future<ActionResult> guestNote(int guestId, {required bool vip, String note = '', String tags = ''}) async {
    final r = await _api.post('/guests/$guestId/note', body: {'vip': vip, 'note': note, 'tags': tags});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not save the profile.'));
  }

  Future<GuestLoyalty> guestLoyalty(int guestId) async {
    final r = await _api.get('/guests/$guestId/loyalty');
    if (r.statusCode == 200 && r.data?['status'] == true) return GuestLoyalty.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load loyalty.'));
  }

  // ---- P3: comms ----

  Future<CommsTemplates> commsTemplates(int stayId) async {
    final r = await _api.get('/stays/$stayId/comms/templates');
    if (r.statusCode == 200 && r.data?['status'] == true) return CommsTemplates.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load templates.'));
  }

  Future<ActionResult> commsTemplateAdd(int stayId, Map<String, dynamic> body) async {
    final r = await _api.post('/stays/$stayId/comms/templates', body: body);
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not add the template.'));
  }

  Future<ActionResult> commsTemplateDelete(int stayId, int templateId) async {
    final r = await _api.post('/stays/$stayId/comms/templates/$templateId/delete');
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not delete the template.'));
  }

  Future<ActionResult> commsSend(int stayId, Map<String, dynamic> body) async {
    final r = await _api.post('/stays/$stayId/comms/send', body: body);
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not send the message.'));
  }

  // ---- P3: loyalty + services + resources ----

  Future<LoyaltyDashboard> loyalty() async {
    final r = await _api.get('/loyalty');
    if (r.statusCode == 200 && r.data?['status'] == true) return LoyaltyDashboard.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load loyalty.'));
  }

  Future<AncData> services(int stayId) async {
    final r = await _api.get('/stays/$stayId/services');
    if (r.statusCode == 200 && r.data?['status'] == true) return AncData.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load services.'));
  }

  Future<ActionResult> serviceAdd(int stayId, Map<String, dynamic> body) async {
    final r = await _api.post('/stays/$stayId/services', body: body);
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not add the service.'));
  }

  Future<ActionResult> serviceBook(int stayId, Map<String, dynamic> body) async {
    final r = await _api.post('/stays/$stayId/services/book', body: body);
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not book the service.'));
  }

  Future<ActionResult> serviceBookingStatus(int stayId, int bookingId, String status) async {
    final r = await _api.post('/stays/$stayId/services/bookings/$bookingId/status', body: {'status': status});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not update the booking.'));
  }

  Future<List<ResourceItem>> resources(int stayId) async {
    final r = await _api.get('/stays/$stayId/resources');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ((r.data['data']['resources'] as List?) ?? []).map((e) => ResourceItem.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load resources.'));
  }

  Future<ActionResult> resourceReserve(int stayId, Map<String, dynamic> body) async {
    final r = await _api.post('/stays/$stayId/resources/reserve', body: body);
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not reserve.'));
  }

  // ---- P4: money back-office ----

  Future<WalletData> wallet() async {
    final r = await _api.get('/wallet');
    if (r.statusCode == 200 && r.data?['status'] == true) return WalletData.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load your wallet.'));
  }

  Future<PayoutsData> payouts() async {
    final r = await _api.get('/payouts');
    if (r.statusCode == 200 && r.data?['status'] == true) return PayoutsData.fromJson(r.data['data'] as Map);
    throw ApiException(_msg(r.data, 'Could not load payouts.'));
  }

  Future<ActionResult> payoutRequest({required double amount, required String currency, int? accountId}) async {
    final r = await _api.post('/payouts/request',
        body: {'amount': amount, 'currency': currency, 'account_id': ?accountId});
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not request a payout.'));
  }

  Future<List<ApInvoice>> apInvoices() async {
    final r = await _api.get('/ap');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ((r.data['data']['invoices'] as List?) ?? []).map((e) => ApInvoice.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load vendor invoices.'));
  }

  Future<ActionResult> apApprove(int invoiceId) async {
    final r = await _api.post('/ap/invoices/$invoiceId/approve');
    if (r.statusCode == 200 && r.data?['status'] == true) return ActionResult.fromJson(r.data as Map);
    throw ApiException(_msg(r.data, 'Could not approve the invoice.'));
  }

  Future<List<TreasuryAccount>> treasury() async {
    final r = await _api.get('/treasury');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ((r.data['data']['accounts'] as List?) ?? []).map((e) => TreasuryAccount.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load treasury.'));
  }

  Future<List<CorporateAccount>> corporate() async {
    final r = await _api.get('/corporate');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ((r.data['data']['accounts'] as List?) ?? []).map((e) => CorporateAccount.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load corporate accounts.'));
  }

  Future<(List<TaxProfile>, Map)> tax() async {
    final r = await _api.get('/tax');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      final d = r.data['data'] as Map;
      final profiles = ((d['profiles'] as List?) ?? []).map((e) => TaxProfile.fromJson(e as Map)).toList();
      return (profiles, (d['report'] as Map?) ?? const {});
    }
    throw ApiException(_msg(r.data, 'Could not load tax.'));
  }

  /// The read-only report screens (finance / settlement / AR) return the engine
  /// map verbatim; the UI renders it generically.
  Future<Map> financeReport() async => _getReport('/finance', 'Could not load finance.');
  Future<Map> settlementReport() async => _getReport('/settlement', 'Could not load settlement.');
  Future<Map> arReport() async => _getReport('/ar', 'Could not load receivables.');

  Future<Map> _getReport(String path, String fallback) async {
    final r = await _api.get(path);
    if (r.statusCode == 200 && r.data?['status'] == true) return r.data['data'] as Map;
    throw ApiException(_msg(r.data, fallback));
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
