// GlobiaStay OS — data models (Phase 1).

class SupplierMe {
  final String userId;
  final String firstName;
  final String lastName;
  final String email;
  final String accountStatus; // active | pending | …
  final bool isOwner;
  final bool isStaff;
  final bool ownerActive;
  final bool canWrite;
  final Map<String, Map<String, bool>> permissions;

  SupplierMe({
    required this.userId,
    required this.firstName,
    required this.lastName,
    required this.email,
    required this.accountStatus,
    required this.isOwner,
    required this.isStaff,
    required this.ownerActive,
    required this.canWrite,
    required this.permissions,
  });

  String get displayName {
    final n = '$firstName $lastName'.trim();
    return n.isEmpty ? email : n;
  }

  bool can(String module, String action) =>
      permissions[module]?[action] ?? false;

  factory SupplierMe.fromJson(Map d) {
    final perms = <String, Map<String, bool>>{};
    final raw = (d['permissions'] as Map?) ?? {};
    raw.forEach((k, v) {
      perms[k as String] = {
        for (final e in (v as Map).entries) e.key as String: e.value == true,
      };
    });
    return SupplierMe(
      userId: '${d['user_id'] ?? ''}',
      firstName: '${d['first_name'] ?? ''}',
      lastName: '${d['last_name'] ?? ''}',
      email: '${d['email'] ?? ''}',
      accountStatus: '${d['account_status'] ?? ''}',
      isOwner: d['is_owner'] == true,
      isStaff: d['is_staff'] == true,
      ownerActive: d['owner_active'] == true,
      canWrite: d['can_write'] == true,
      permissions: perms,
    );
  }
}

class Property {
  final int id;
  final String name;
  final String location;
  final String address;
  final int stars;
  final String type;
  final String currency;
  final String image;
  final String logo;
  final String listingStatus;
  final bool isLive;

  Property({
    required this.id,
    required this.name,
    required this.location,
    required this.address,
    required this.stars,
    required this.type,
    required this.currency,
    required this.image,
    required this.logo,
    required this.listingStatus,
    required this.isLive,
  });

  factory Property.fromJson(Map d) => Property(
        id: (d['id'] as num).toInt(),
        name: '${d['name'] ?? ''}',
        location: '${d['location'] ?? ''}',
        address: '${d['address'] ?? ''}',
        stars: (d['stars'] as num?)?.toInt() ?? 0,
        type: '${d['type'] ?? ''}',
        currency: '${d['currency'] ?? ''}',
        image: '${d['image'] ?? ''}',
        logo: '${d['logo'] ?? ''}',
        listingStatus: '${d['listing_status'] ?? 'draft'}',
        isLive: d['is_live'] == true,
      );
}

class PropertyQuota {
  final bool approved;
  final int? max;
  final int used;
  PropertyQuota({required this.approved, required this.max, required this.used});
  factory PropertyQuota.fromJson(Map d) => PropertyQuota(
        approved: d['approved'] == true,
        max: (d['max'] as num?)?.toInt(),
        used: (d['used'] as num?)?.toInt() ?? 0,
      );
}

// ---- Phase 2: front desk + reservations ----

class ResvSummary {
  final String invoiceId;
  final String guestName;
  final String phone;
  final String checkin;
  final String checkout;
  final double amount;
  final String currency;
  final String bookingStatus;
  final String paymentStatus;
  final String stayState; // '', confirmed, checked_in, checked_out
  final bool noShow;
  final int hotelId;
  final String hotelName;
  final int adults;
  final int children;

  ResvSummary({
    required this.invoiceId,
    required this.guestName,
    required this.phone,
    required this.checkin,
    required this.checkout,
    required this.amount,
    required this.currency,
    required this.bookingStatus,
    required this.paymentStatus,
    required this.stayState,
    required this.noShow,
    required this.hotelId,
    required this.hotelName,
    required this.adults,
    required this.children,
  });

  factory ResvSummary.fromJson(Map d) => ResvSummary(
        invoiceId: '${d['invoice_id'] ?? ''}',
        guestName: '${d['guest_name'] ?? 'Guest'}',
        phone: '${d['phone'] ?? ''}',
        checkin: '${d['checkin'] ?? ''}',
        checkout: '${d['checkout'] ?? ''}',
        amount: (d['amount'] as num?)?.toDouble() ?? 0,
        currency: '${d['currency'] ?? ''}',
        bookingStatus: '${d['booking_status'] ?? ''}',
        paymentStatus: '${d['payment_status'] ?? ''}',
        stayState: '${d['stay_state'] ?? ''}',
        noShow: d['no_show'] == true,
        hotelId: (d['hotel_id'] as num?)?.toInt() ?? 0,
        hotelName: '${d['hotel_name'] ?? ''}',
        adults: (d['adults'] as num?)?.toInt() ?? 0,
        children: (d['children'] as num?)?.toInt() ?? 0,
      );
}

class FrontDeskOverview {
  final String date;
  final int stayId;
  final int arrivals, departures, inHouse, held, occupancyPct, sellable, available;
  final List<ResvSummary> arrivalsList, departuresList, inHouseList;

  FrontDeskOverview({
    required this.date,
    required this.stayId,
    required this.arrivals,
    required this.departures,
    required this.inHouse,
    required this.held,
    required this.occupancyPct,
    required this.sellable,
    required this.available,
    required this.arrivalsList,
    required this.departuresList,
    required this.inHouseList,
  });

  factory FrontDeskOverview.fromJson(Map d) {
    List<ResvSummary> list(String k) =>
        ((d[k] as List?) ?? []).map((e) => ResvSummary.fromJson(e as Map)).toList();
    final kpi = (d['kpi'] as Map?) ?? {};
    int n(String k) => (kpi[k] as num?)?.toInt() ?? 0;
    return FrontDeskOverview(
      date: '${d['date'] ?? ''}',
      stayId: (d['stay_id'] as num?)?.toInt() ?? 0,
      arrivals: n('arrivals'),
      departures: n('departures'),
      inHouse: n('in_house'),
      held: n('held'),
      occupancyPct: n('occupancy_pct'),
      sellable: n('sellable'),
      available: n('available'),
      arrivalsList: list('arrivals'),
      departuresList: list('departures'),
      inHouseList: list('in_house'),
    );
  }
}

class FolioItem {
  final String type, description, createdAt;
  final double amount;
  FolioItem({required this.type, required this.description, required this.amount, required this.createdAt});
  factory FolioItem.fromJson(Map d) => FolioItem(
        type: '${d['type'] ?? ''}',
        description: '${d['description'] ?? ''}',
        amount: (d['amount'] as num?)?.toDouble() ?? 0,
        createdAt: '${d['created_at'] ?? ''}',
      );
}

class ResvDetail {
  final String invoiceId, guestName, email, phone, checkin, checkout, stayState;
  final String bookingStatus, paymentStatus, currency, hotelName, hotelLocation;
  final double amount, folioCharges, folioPayments, folioBalance;
  final bool canEdit, noShow;
  final int adults, children;
  final String? roomNumber, roomFloor, roomHkStatus;
  final List<FolioItem> folioItems;

  ResvDetail({
    required this.invoiceId,
    required this.guestName,
    required this.email,
    required this.phone,
    required this.checkin,
    required this.checkout,
    required this.stayState,
    required this.bookingStatus,
    required this.paymentStatus,
    required this.currency,
    required this.hotelName,
    required this.hotelLocation,
    required this.amount,
    required this.folioCharges,
    required this.folioPayments,
    required this.folioBalance,
    required this.canEdit,
    required this.noShow,
    required this.adults,
    required this.children,
    required this.roomNumber,
    required this.roomFloor,
    required this.roomHkStatus,
    required this.folioItems,
  });

  /// A copy with the stay state / payment swapped — used to optimistically
  /// reflect a check-in/out or payment while the detail provider refetches.
  ResvDetail copyWith({String? stayState, String? paymentStatus}) => ResvDetail(
        invoiceId: invoiceId,
        guestName: guestName,
        email: email,
        phone: phone,
        checkin: checkin,
        checkout: checkout,
        stayState: stayState ?? this.stayState,
        bookingStatus: bookingStatus,
        paymentStatus: paymentStatus ?? this.paymentStatus,
        currency: currency,
        hotelName: hotelName,
        hotelLocation: hotelLocation,
        amount: amount,
        folioCharges: folioCharges,
        folioPayments: folioPayments,
        folioBalance: folioBalance,
        canEdit: canEdit,
        noShow: noShow,
        adults: adults,
        children: children,
        roomNumber: roomNumber,
        roomFloor: roomFloor,
        roomHkStatus: roomHkStatus,
        folioItems: folioItems,
      );

  factory ResvDetail.fromJson(Map d) {
    final guest = (d['guest'] as Map?) ?? {};
    final hotel = (d['hotel'] as Map?) ?? {};
    final room = d['assigned_room'] as Map?;
    final folio = (d['folio'] as Map?) ?? {};
    return ResvDetail(
      invoiceId: '${d['invoice_id'] ?? ''}',
      guestName: '${guest['name'] ?? 'Guest'}',
      email: '${guest['email'] ?? ''}',
      phone: '${guest['phone'] ?? ''}',
      adults: (guest['adults'] as num?)?.toInt() ?? 0,
      children: (guest['children'] as num?)?.toInt() ?? 0,
      checkin: '${d['checkin'] ?? ''}',
      checkout: '${d['checkout'] ?? ''}',
      stayState: '${d['stay_state'] ?? ''}',
      bookingStatus: '${d['booking_status'] ?? ''}',
      paymentStatus: '${d['payment_status'] ?? ''}',
      currency: '${d['currency'] ?? ''}',
      hotelName: '${hotel['name'] ?? ''}',
      hotelLocation: '${hotel['location'] ?? ''}',
      amount: (d['amount'] as num?)?.toDouble() ?? 0,
      canEdit: d['can_edit'] == true,
      noShow: d['no_show'] == true,
      roomNumber: room == null ? null : '${room['room_number'] ?? ''}',
      roomFloor: room == null ? null : '${room['floor'] ?? ''}',
      roomHkStatus: room == null ? null : '${room['hk_status'] ?? ''}',
      folioCharges: (folio['charges'] as num?)?.toDouble() ?? 0,
      folioPayments: (folio['payments'] as num?)?.toDouble() ?? 0,
      folioBalance: (folio['balance'] as num?)?.toDouble() ?? 0,
      folioItems: ((folio['items'] as List?) ?? []).map((e) => FolioItem.fromJson(e as Map)).toList(),
    );
  }
}

// ---- Phase 3: write path (check-in / out / payment / walk-in) ----

/// A physical room that can be assigned to a guest at check-in.
class AssignableRoom {
  final int id;
  final String roomNumber, floor, hkStatus;
  AssignableRoom({required this.id, required this.roomNumber, required this.floor, required this.hkStatus});
  factory AssignableRoom.fromJson(Map d) => AssignableRoom(
        id: (d['id'] as num?)?.toInt() ?? 0,
        roomNumber: '${d['room_number'] ?? ''}',
        floor: '${d['floor'] ?? ''}',
        hkStatus: '${d['hk_status'] ?? ''}',
      );
}

/// Generic result of a front-desk write (check-in/out/payment).
class ActionResult {
  final bool ok;
  final String message;
  final String? stayState, paymentStatus;
  final double? balance;
  final bool duplicate;
  ActionResult({
    required this.ok,
    required this.message,
    this.stayState,
    this.paymentStatus,
    this.balance,
    this.duplicate = false,
  });
  factory ActionResult.fromJson(Map d) {
    final data = (d['data'] as Map?) ?? {};
    return ActionResult(
      ok: d['status'] == true,
      message: '${data['message'] ?? d['message'] ?? ''}',
      stayState: data['stay_state'] == null ? null : '${data['stay_state']}',
      paymentStatus: data['payment_status'] == null ? null : '${data['payment_status']}',
      balance: (data['balance'] as num?)?.toDouble(),
      duplicate: data['duplicate'] == true,
    );
  }
}

/// A sellable room type + its rate options, for the walk-in form.
class SellableRoom {
  final int roomId;
  final String roomName, roomType, bedConfig, viewType;
  final List<RateOption> options;
  SellableRoom({
    required this.roomId,
    required this.roomName,
    required this.roomType,
    required this.bedConfig,
    required this.viewType,
    required this.options,
  });
  factory SellableRoom.fromJson(Map d) => SellableRoom(
        roomId: (d['room_id'] as num?)?.toInt() ?? 0,
        roomName: '${d['room_name'] ?? ''}',
        roomType: '${d['room_type'] ?? ''}',
        bedConfig: '${d['bed_config'] ?? ''}',
        viewType: '${d['view_type'] ?? ''}',
        options: ((d['options'] as List?) ?? []).map((e) => RateOption.fromJson(e as Map)).toList(),
      );
}

class RateOption {
  final int id;
  final String name, board;
  final double price;
  RateOption({required this.id, required this.name, required this.board, required this.price});
  factory RateOption.fromJson(Map d) => RateOption(
        id: (d['id'] as num?)?.toInt() ?? 0,
        name: '${d['name'] ?? 'Rate'}',
        board: '${d['board'] ?? ''}',
        price: (d['price'] as num?)?.toDouble() ?? 0,
      );
}

// ---- Tape chart (room board) ----

class RoomTile {
  final int id;
  final String roomNumber, roomType, roomName, floor, hkStatus, state;
  final String occupantName, occupantInvoice, reservedName, reservedInvoice;
  RoomTile({
    required this.id,
    required this.roomNumber,
    required this.roomType,
    required this.roomName,
    required this.floor,
    required this.hkStatus,
    required this.state, // occupied | reserved | vacant
    required this.occupantName,
    required this.occupantInvoice,
    required this.reservedName,
    required this.reservedInvoice,
  });
  factory RoomTile.fromJson(Map d) => RoomTile(
        id: (d['id'] as num?)?.toInt() ?? 0,
        roomNumber: '${d['room_number'] ?? ''}',
        roomType: '${d['room_type'] ?? ''}',
        roomName: '${d['room_name'] ?? ''}',
        floor: '${d['floor'] ?? ''}',
        hkStatus: '${d['hk_status'] ?? ''}',
        state: '${d['state'] ?? 'vacant'}',
        occupantName: '${d['occupant_name'] ?? ''}',
        occupantInvoice: '${d['occupant_invoice'] ?? ''}',
        reservedName: '${d['reserved_name'] ?? ''}',
        reservedInvoice: '${d['reserved_invoice'] ?? ''}',
      );
}

class RoomBoard {
  final int stayId;
  final Map<String, int> tally;
  final List<RoomTile> rooms;
  RoomBoard({required this.stayId, required this.tally, required this.rooms});
  factory RoomBoard.fromJson(Map d) => RoomBoard(
        stayId: (d['stay_id'] as num?)?.toInt() ?? 0,
        tally: ((d['tally'] as Map?) ?? {}).map((k, v) => MapEntry('$k', (v as num?)?.toInt() ?? 0)),
        rooms: ((d['rooms'] as List?) ?? []).map((e) => RoomTile.fromJson(e as Map)).toList(),
      );

  /// Rooms grouped by floor, preserving the server's floor→number ordering.
  Map<String, List<RoomTile>> byFloor() {
    final out = <String, List<RoomTile>>{};
    for (final r in rooms) {
      (out[r.floor.isEmpty ? '—' : r.floor] ??= []).add(r);
    }
    return out;
  }
}

// ---- Owner 360° analytics ----

class EarningLine {
  final String currency;
  final double pending, available, paid;
  final int count;
  EarningLine({required this.currency, required this.pending, required this.available, required this.paid, required this.count});
  factory EarningLine.fromJson(Map d) => EarningLine(
        currency: '${d['currency'] ?? ''}',
        pending: (d['pending'] as num?)?.toDouble() ?? 0,
        available: (d['available'] as num?)?.toDouble() ?? 0,
        paid: (d['paid'] as num?)?.toDouble() ?? 0,
        count: (d['count'] as num?)?.toInt() ?? 0,
      );
}

class OwnerAnalytics {
  final String date;
  final int properties;
  final List<EarningLine> earnings;
  final int arrivals, departures, inHouse, held, occupancyPct, sellable, available;
  OwnerAnalytics({
    required this.date,
    required this.properties,
    required this.earnings,
    required this.arrivals,
    required this.departures,
    required this.inHouse,
    required this.held,
    required this.occupancyPct,
    required this.sellable,
    required this.available,
  });
  factory OwnerAnalytics.fromJson(Map d) {
    final t = (d['today'] as Map?) ?? {};
    int n(String k) => (t[k] as num?)?.toInt() ?? 0;
    return OwnerAnalytics(
      date: '${d['date'] ?? ''}',
      properties: (d['properties'] as num?)?.toInt() ?? 0,
      earnings: ((d['earnings'] as List?) ?? []).map((e) => EarningLine.fromJson(e as Map)).toList(),
      arrivals: n('arrivals'),
      departures: n('departures'),
      inHouse: n('in_house'),
      held: n('held'),
      occupancyPct: n('occupancy_pct'),
      sellable: n('sellable'),
      available: n('available'),
    );
  }
}

/// Guest identity fields extracted from an ID/passport scan (on-device MRZ).
class ScannedId {
  final String firstName, lastName, documentNumber, nationality, dateOfBirth, expiry, sex;
  ScannedId({
    this.firstName = '',
    this.lastName = '',
    this.documentNumber = '',
    this.nationality = '',
    this.dateOfBirth = '',
    this.expiry = '',
    this.sex = '',
  });
  bool get isEmpty => firstName.isEmpty && lastName.isEmpty && documentNumber.isEmpty;
}
