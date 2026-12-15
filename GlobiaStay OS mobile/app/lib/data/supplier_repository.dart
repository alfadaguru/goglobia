import '../core/api_client.dart';
import 'models.dart';

/// Thin repository over the /api/supplier/* endpoints. Throws [ApiException]
/// with a user-facing message on any non-success response.
class SupplierRepository {
  final ApiClient _api = ApiClient.instance;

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
    final r = await _api.get('/frontdesk/overview', query: {
      if (stayId != null && stayId > 0) 'stay_id': stayId,
      'date': ?date,
    });
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return FrontDeskOverview.fromJson(r.data['data'] as Map);
    }
    throw ApiException(_msg(r.data, 'Could not load the front desk.'));
  }

  Future<List<ResvSummary>> reservations({int? stayId, String? status, String? q}) async {
    final r = await _api.get('/reservations', query: {
      if (stayId != null && stayId > 0) 'stay_id': stayId,
      if (status != null && status.isNotEmpty) 'status': status,
      if (q != null && q.isNotEmpty) 'q': q,
    });
    if (r.statusCode == 200 && r.data?['status'] == true) {
      final list = (r.data['data']['reservations'] as List?) ?? [];
      return list.map((e) => ResvSummary.fromJson(e as Map)).toList();
    }
    throw ApiException(_msg(r.data, 'Could not load reservations.'));
  }

  Future<ResvDetail> reservationDetail(String invoiceId) async {
    final r = await _api.get('/reservations/$invoiceId');
    if (r.statusCode == 200 && r.data?['status'] == true) {
      return ResvDetail.fromJson(r.data['data'] as Map);
    }
    throw ApiException(_msg(r.data, 'Could not load this reservation.'));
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
