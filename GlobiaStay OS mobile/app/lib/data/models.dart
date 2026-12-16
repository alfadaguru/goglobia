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

// ---- P1: housekeeping actions ----

/// The housekeeping status model + the legal manual transitions (server-driven,
/// so the UI only ever offers a button the engine will accept).
class HkStatusModel {
  final Map<String, String> labels;          // key -> label
  final Map<String, List<String>> transitions; // from -> [allowed to]
  HkStatusModel({required this.labels, required this.transitions});
  factory HkStatusModel.fromJson(Map d) => HkStatusModel(
        labels: ((d['statuses'] as Map?) ?? {}).map((k, v) => MapEntry('$k', '$v')),
        transitions: ((d['transitions'] as Map?) ?? {}).map(
            (k, v) => MapEntry('$k', ((v as List?) ?? []).map((e) => '$e').toList())),
      );
  String label(String key) => labels[key] ?? key;
  List<String> allowedFrom(String current) => transitions[current] ?? const [];
}

class HkTask {
  final int id, physicalRoomId;
  final String roomNumber, floor, invoiceId, taskType, status, priority, attendant, notes;
  final int checklistTotal, checklistDone;
  final int? minutes;
  HkTask({
    required this.id,
    required this.physicalRoomId,
    required this.roomNumber,
    required this.floor,
    required this.invoiceId,
    required this.taskType,
    required this.status,
    required this.priority,
    required this.attendant,
    required this.notes,
    required this.checklistTotal,
    required this.checklistDone,
    required this.minutes,
  });
  factory HkTask.fromJson(Map d) => HkTask(
        id: (d['id'] as num?)?.toInt() ?? 0,
        physicalRoomId: (d['physical_room_id'] as num?)?.toInt() ?? 0,
        roomNumber: '${d['room_number'] ?? ''}',
        floor: '${d['floor'] ?? ''}',
        invoiceId: '${d['invoice_id'] ?? ''}',
        taskType: '${d['task_type'] ?? ''}',
        status: '${d['status'] ?? ''}',
        priority: '${d['priority'] ?? ''}',
        attendant: '${d['attendant'] ?? ''}',
        notes: '${d['notes'] ?? ''}',
        checklistTotal: (d['checklist_total'] as num?)?.toInt() ?? 0,
        checklistDone: (d['checklist_done'] as num?)?.toInt() ?? 0,
        minutes: (d['minutes'] as num?)?.toInt(),
      );
}

// ---- P1: POS / F&B ----

class PosOutlet {
  final int id;
  final String name, type, typeLabel;
  final bool active;
  PosOutlet({required this.id, required this.name, required this.type, required this.typeLabel, required this.active});
  factory PosOutlet.fromJson(Map d) => PosOutlet(
        id: (d['id'] as num?)?.toInt() ?? 0,
        name: '${d['name'] ?? ''}',
        type: '${d['type'] ?? ''}',
        typeLabel: '${d['type_label'] ?? ''}',
        active: d['active'] == true,
      );
}

class PosMenuItem {
  final int id;
  final String category, name;
  final double price;
  PosMenuItem({required this.id, required this.category, required this.name, required this.price});
  factory PosMenuItem.fromJson(Map d) => PosMenuItem(
        id: (d['id'] as num?)?.toInt() ?? 0,
        category: '${d['category'] ?? ''}',
        name: '${d['name'] ?? ''}',
        price: (d['price'] as num?)?.toDouble() ?? 0,
      );
}

class PosOrderLine {
  final int id, qty;
  final String name;
  final double unitPrice, lineTotal;
  PosOrderLine({required this.id, required this.qty, required this.name, required this.unitPrice, required this.lineTotal});
  factory PosOrderLine.fromJson(Map d) => PosOrderLine(
        id: (d['id'] as num?)?.toInt() ?? 0,
        qty: (d['qty'] as num?)?.toInt() ?? 0,
        name: '${d['name'] ?? ''}',
        unitPrice: (d['unit_price'] as num?)?.toDouble() ?? 0,
        lineTotal: (d['line_total'] as num?)?.toDouble() ?? 0,
      );
}

class PosOrder {
  final int id, outletId;
  final String tableLabel, status, currency;
  final List<PosOrderLine> items;
  final double total;
  PosOrder({
    required this.id,
    required this.outletId,
    required this.tableLabel,
    required this.status,
    required this.currency,
    required this.items,
    required this.total,
  });
  factory PosOrder.fromJson(Map d) => PosOrder(
        id: (d['id'] as num?)?.toInt() ?? 0,
        outletId: (d['outlet_id'] as num?)?.toInt() ?? 0,
        tableLabel: '${d['table_label'] ?? ''}',
        status: '${d['status'] ?? ''}',
        currency: '${d['currency'] ?? ''}',
        items: ((d['items'] as List?) ?? []).map((e) => PosOrderLine.fromJson(e as Map)).toList(),
        total: (d['total'] as num?)?.toDouble() ?? 0,
      );
}

class ChargeTarget {
  final String invoiceId, label;
  ChargeTarget({required this.invoiceId, required this.label});
  factory ChargeTarget.fromJson(Map d) =>
      ChargeTarget(invoiceId: '${d['invoice_id'] ?? ''}', label: '${d['label'] ?? ''}');
}

// ---- P2: rates ----

class RateRule {
  final int id, priority;
  final String name, ruleType, typeLabel, adjustMode, weekdays;
  final double adjustValue;
  final double? threshold;
  final bool active;
  RateRule({
    required this.id,
    required this.name,
    required this.ruleType,
    required this.typeLabel,
    required this.adjustMode,
    required this.adjustValue,
    required this.threshold,
    required this.weekdays,
    required this.priority,
    required this.active,
  });
  factory RateRule.fromJson(Map d) => RateRule(
        id: (d['id'] as num?)?.toInt() ?? 0,
        name: '${d['name'] ?? ''}',
        ruleType: '${d['rule_type'] ?? ''}',
        typeLabel: '${d['type_label'] ?? ''}',
        adjustMode: '${d['adjust_mode'] ?? 'pct'}',
        adjustValue: (d['adjust_value'] as num?)?.toDouble() ?? 0,
        threshold: (d['threshold'] as num?)?.toDouble(),
        weekdays: '${d['weekdays'] ?? ''}',
        priority: (d['priority'] as num?)?.toInt() ?? 0,
        active: d['active'] == true,
      );
}

// ---- P2: calendar ----

class CalCell {
  final String date;
  final int base, held, consumed, remaining;
  final bool closed;
  final int? minStay;
  CalCell({required this.date, required this.base, required this.held, required this.consumed,
      required this.remaining, required this.closed, required this.minStay});
  factory CalCell.fromJson(String date, Map d) => CalCell(
        date: date,
        base: (d['base'] as num?)?.toInt() ?? 0,
        held: (d['held'] as num?)?.toInt() ?? 0,
        consumed: (d['consumed'] as num?)?.toInt() ?? 0,
        remaining: (d['remaining'] as num?)?.toInt() ?? 0,
        closed: d['closed'] == true,
        minStay: (d['min_stay'] as num?)?.toInt(),
      );
}

class CalOption {
  final int optionId, defaultQty;
  final String name;
  final double price;
  final List<CalCell> cells;
  CalOption({required this.optionId, required this.name, required this.price, required this.defaultQty, required this.cells});
  factory CalOption.fromJson(Map d) {
    final cellsRaw = (d['cells'] as Map?) ?? {};
    final cells = <CalCell>[];
    cellsRaw.forEach((k, v) => cells.add(CalCell.fromJson('$k', v as Map)));
    cells.sort((a, b) => a.date.compareTo(b.date));
    return CalOption(
      optionId: (d['option_id'] as num?)?.toInt() ?? 0,
      name: '${d['name'] ?? ''}',
      price: (d['price'] as num?)?.toDouble() ?? 0,
      defaultQty: (d['default_qty'] as num?)?.toInt() ?? 0,
      cells: cells,
    );
  }
}

class CalRoom {
  final int id;
  final String name;
  final List<CalOption> options;
  CalRoom({required this.id, required this.name, required this.options});
  factory CalRoom.fromJson(Map d) => CalRoom(
        id: (d['id'] as num?)?.toInt() ?? 0,
        name: '${d['name'] ?? ''}',
        options: ((d['options'] as List?) ?? []).map((e) => CalOption.fromJson(e as Map)).toList(),
      );
}

class CalendarGrid {
  final List<String> dates;
  final List<CalRoom> rooms;
  CalendarGrid({required this.dates, required this.rooms});
  factory CalendarGrid.fromJson(Map d) => CalendarGrid(
        dates: (((d['window'] as Map?) ?? {})['dates'] as List?)?.map((e) => '$e').toList() ?? const [],
        rooms: ((d['rooms'] as List?) ?? []).map((e) => CalRoom.fromJson(e as Map)).toList(),
      );
}

// ---- P2: RMS ----

class RmsDashboard {
  final Map<String, double> kpis;
  final int paceBookings;
  final double avgLeadDays, pacePerDay;
  final String competitor;
  final List<RmsForecastDay> forecast;
  RmsDashboard({required this.kpis, required this.paceBookings, required this.avgLeadDays,
      required this.pacePerDay, required this.competitor, required this.forecast});
  factory RmsDashboard.fromJson(Map d) {
    final k = (d['kpis'] as Map?) ?? {};
    final kpis = <String, double>{};
    k.forEach((key, v) => kpis['$key'] = (v as num?)?.toDouble() ?? 0);
    final pace = (d['pace'] as Map?) ?? {};
    return RmsDashboard(
      kpis: kpis,
      paceBookings: (pace['bookings'] as num?)?.toInt() ?? 0,
      avgLeadDays: (pace['avg_lead_days'] as num?)?.toDouble() ?? 0,
      pacePerDay: (pace['pace_per_day'] as num?)?.toDouble() ?? 0,
      competitor: '${d['competitor'] ?? ''}',
      forecast: ((d['forecast'] as List?) ?? []).map((e) => RmsForecastDay.fromJson(e as Map)).toList(),
    );
  }
}

class RmsForecastDay {
  final String date;
  final int committed, capacity;
  final double? occupancyPct;
  RmsForecastDay({required this.date, required this.committed, required this.capacity, required this.occupancyPct});
  factory RmsForecastDay.fromJson(Map d) => RmsForecastDay(
        date: '${d['date'] ?? ''}',
        committed: (d['committed'] as num?)?.toInt() ?? 0,
        capacity: (d['capacity'] as num?)?.toInt() ?? 0,
        occupancyPct: (d['occupancy_pct'] as num?)?.toDouble(),
      );
}

// ---- P2: channel ----

class ChannelMap {
  final int id, roomId;
  final String channel, remoteRoomId, icalImportUrl;
  final bool active;
  ChannelMap({required this.id, required this.channel, required this.roomId,
      required this.remoteRoomId, required this.icalImportUrl, required this.active});
  factory ChannelMap.fromJson(Map d) => ChannelMap(
        id: (d['id'] as num?)?.toInt() ?? 0,
        channel: '${d['channel'] ?? ''}',
        roomId: (d['room_id'] as num?)?.toInt() ?? 0,
        remoteRoomId: '${d['remote_room_id'] ?? ''}',
        icalImportUrl: '${d['ical_import_url'] ?? ''}',
        active: d['active'] == true,
      );
}

class ChannelInfo {
  final String icalUrl;
  final List<ChannelMap> mappings;
  ChannelInfo({required this.icalUrl, required this.mappings});
  factory ChannelInfo.fromJson(Map d) => ChannelInfo(
        icalUrl: '${d['ical_url'] ?? ''}',
        mappings: ((d['mappings'] as List?) ?? []).map((e) => ChannelMap.fromJson(e as Map)).toList(),
      );
}

// ---- P2: groups ----

class GroupSummary {
  final int id, members, held;
  final String reference, name, company, arrival, departure, currency, status;
  final double balance, pickupPct;
  GroupSummary({
    required this.id, required this.reference, required this.name, required this.company,
    required this.arrival, required this.departure, required this.currency, required this.status,
    required this.balance, required this.members, required this.held, required this.pickupPct,
  });
  factory GroupSummary.fromJson(Map d) => GroupSummary(
        id: (d['id'] as num?)?.toInt() ?? 0,
        reference: '${d['reference'] ?? ''}',
        name: '${d['name'] ?? ''}',
        company: '${d['company'] ?? ''}',
        arrival: '${d['arrival'] ?? ''}',
        departure: '${d['departure'] ?? ''}',
        currency: '${d['currency'] ?? ''}',
        status: '${d['status'] ?? ''}',
        balance: (d['balance'] as num?)?.toDouble() ?? 0,
        members: (d['members'] as num?)?.toInt() ?? 0,
        held: (d['held'] as num?)?.toInt() ?? 0,
        pickupPct: (d['pickup_pct'] as num?)?.toDouble() ?? 0,
      );
}

class GroupMember {
  final int id, blockId;
  final String guestName, roomNumber, invoiceId, paymentStatus, stayState;
  final bool booked;
  GroupMember({
    required this.id, required this.blockId, required this.guestName, required this.roomNumber,
    required this.invoiceId, required this.booked, required this.paymentStatus, required this.stayState,
  });
  factory GroupMember.fromJson(Map d) => GroupMember(
        id: (d['id'] as num?)?.toInt() ?? 0,
        blockId: (d['block_id'] as num?)?.toInt() ?? 0,
        guestName: '${d['guest_name'] ?? ''}',
        roomNumber: '${d['room_number'] ?? ''}',
        invoiceId: '${d['invoice_id'] ?? ''}',
        booked: d['booked'] == true,
        paymentStatus: '${d['payment_status'] ?? ''}',
        stayState: '${d['stay_state'] ?? ''}',
      );
}

class GroupBlock {
  final int id, qty;
  final String roomName, dateFrom, dateTo, state;
  final double? rate;
  GroupBlock({required this.id, required this.roomName, required this.dateFrom, required this.dateTo,
      required this.qty, required this.rate, required this.state});
  factory GroupBlock.fromJson(Map d) => GroupBlock(
        id: (d['id'] as num?)?.toInt() ?? 0,
        roomName: '${d['room_name'] ?? ''}',
        dateFrom: '${d['date_from'] ?? ''}',
        dateTo: '${d['date_to'] ?? ''}',
        qty: (d['qty'] as num?)?.toInt() ?? 0,
        rate: (d['rate'] as num?)?.toDouble(),
        state: '${d['state'] ?? ''}',
      );
}

class GroupDetail {
  final int id;
  final String reference, name, company, arrival, departure, currency, status;
  final double charges, payments, balance, pickupPct;
  final int heldTotal, membersTotal;
  final List<GroupBlock> blocks;
  final List<GroupMember> members;
  GroupDetail({
    required this.id, required this.reference, required this.name, required this.company,
    required this.arrival, required this.departure, required this.currency, required this.status,
    required this.charges, required this.payments, required this.balance,
    required this.pickupPct, required this.heldTotal, required this.membersTotal,
    required this.blocks, required this.members,
  });
  factory GroupDetail.fromJson(Map d) {
    final t = (d['totals'] as Map?) ?? {};
    final p = (d['pickup'] as Map?) ?? {};
    return GroupDetail(
      id: (d['id'] as num?)?.toInt() ?? 0,
      reference: '${d['reference'] ?? ''}',
      name: '${d['name'] ?? ''}',
      company: '${d['company'] ?? ''}',
      arrival: '${d['arrival'] ?? ''}',
      departure: '${d['departure'] ?? ''}',
      currency: '${d['currency'] ?? ''}',
      status: '${d['status'] ?? ''}',
      charges: (t['charges'] as num?)?.toDouble() ?? 0,
      payments: (t['payments'] as num?)?.toDouble() ?? 0,
      balance: (t['balance'] as num?)?.toDouble() ?? 0,
      pickupPct: (p['pickup_pct'] as num?)?.toDouble() ?? 0,
      heldTotal: (p['held_total'] as num?)?.toInt() ?? 0,
      membersTotal: (p['members_total'] as num?)?.toInt() ?? 0,
      blocks: ((d['blocks'] as List?) ?? []).map((e) => GroupBlock.fromJson(e as Map)).toList(),
      members: ((d['members'] as List?) ?? []).map((e) => GroupMember.fromJson(e as Map)).toList(),
    );
  }
}

// ---- P2: reviews + reputation ----

class Review {
  final int id, stayId, rating;
  final String invoiceId, guestName, comment, status, ownerReply, createdAt;
  Review({
    required this.id, required this.stayId, required this.rating, required this.invoiceId,
    required this.guestName, required this.comment, required this.status, required this.ownerReply, required this.createdAt,
  });
  factory Review.fromJson(Map d) => Review(
        id: (d['id'] as num?)?.toInt() ?? 0,
        stayId: (d['stay_id'] as num?)?.toInt() ?? 0,
        rating: (d['rating'] as num?)?.toInt() ?? 0,
        invoiceId: '${d['invoice_id'] ?? ''}',
        guestName: '${d['guest_name'] ?? ''}',
        comment: '${d['comment'] ?? ''}',
        status: '${d['status'] ?? ''}',
        ownerReply: '${d['owner_reply'] ?? ''}',
        createdAt: '${d['created_at'] ?? ''}',
      );
}

class Reputation {
  final double? reviewAvg;
  final int reviewN;
  final int? nps;
  final int npsN, promoters, passives, detractors;
  final Map<String, int> sentiment;
  Reputation({required this.reviewAvg, required this.reviewN, required this.nps, required this.npsN,
      required this.promoters, required this.passives, required this.detractors, required this.sentiment});
  factory Reputation.fromJson(Map d) {
    final s = (d['sentiment'] as Map?) ?? {};
    return Reputation(
      reviewAvg: (d['review_avg'] as num?)?.toDouble(),
      reviewN: (d['review_n'] as num?)?.toInt() ?? 0,
      nps: (d['nps'] as num?)?.toInt(),
      npsN: (d['nps_n'] as num?)?.toInt() ?? 0,
      promoters: (d['promoters'] as num?)?.toInt() ?? 0,
      passives: (d['passives'] as num?)?.toInt() ?? 0,
      detractors: (d['detractors'] as num?)?.toInt() ?? 0,
      sentiment: {
        'positive': (s['positive'] as num?)?.toInt() ?? 0,
        'neutral': (s['neutral'] as num?)?.toInt() ?? 0,
        'negative': (s['negative'] as num?)?.toInt() ?? 0,
      },
    );
  }
}

// ---- P3: service tickets ----

class ServiceTicket {
  final int id;
  final String subject, guestName, invoiceId, category, priority, status, detail, assignedTo, resolution, createdAt;
  ServiceTicket({
    required this.id, required this.subject, required this.guestName, required this.invoiceId,
    required this.category, required this.priority, required this.status, required this.detail,
    required this.assignedTo, required this.resolution, required this.createdAt,
  });
  factory ServiceTicket.fromJson(Map d) => ServiceTicket(
        id: (d['id'] as num?)?.toInt() ?? 0,
        subject: '${d['subject'] ?? ''}',
        guestName: '${d['guest_name'] ?? ''}',
        invoiceId: '${d['invoice_id'] ?? ''}',
        category: '${d['category'] ?? ''}',
        priority: '${d['priority'] ?? ''}',
        status: '${d['status'] ?? ''}',
        detail: '${d['detail'] ?? ''}',
        assignedTo: '${d['assigned_to'] ?? ''}',
        resolution: '${d['resolution'] ?? ''}',
        createdAt: '${d['created_at'] ?? ''}',
      );
}

// ---- P3: guests CRM ----

class GuestSummary {
  final int id, stays;
  final String name, phone, email, nationality, lastSeen;
  GuestSummary({required this.id, required this.name, required this.phone, required this.email,
      required this.nationality, required this.stays, required this.lastSeen});
  factory GuestSummary.fromJson(Map d) => GuestSummary(
        id: (d['id'] as num?)?.toInt() ?? 0,
        name: '${d['name'] ?? ''}',
        phone: '${d['phone'] ?? ''}',
        email: '${d['email'] ?? ''}',
        nationality: '${d['nationality'] ?? ''}',
        stays: (d['stays'] as num?)?.toInt() ?? 0,
        lastSeen: '${d['last_seen'] ?? ''}',
      );
}

class GuestStay {
  final String invoiceId, checkin, checkout, status;
  final double revenue;
  GuestStay({required this.invoiceId, required this.checkin, required this.checkout, required this.status, required this.revenue});
  factory GuestStay.fromJson(Map d) => GuestStay(
        invoiceId: '${d['invoice_id'] ?? ''}',
        checkin: '${d['checkin'] ?? ''}',
        checkout: '${d['checkout'] ?? ''}',
        status: '${d['status'] ?? ''}',
        revenue: (d['revenue'] as num?)?.toDouble() ?? 0,
      );
}

class GuestDetail {
  final int id;
  final String name, phone, email, nationality, note, tags;
  final bool vip;
  final double totalSpent;
  final List<GuestStay> stays;
  GuestDetail({
    required this.id, required this.name, required this.phone, required this.email, required this.nationality,
    required this.vip, required this.note, required this.tags, required this.totalSpent, required this.stays,
  });
  factory GuestDetail.fromJson(Map d) => GuestDetail(
        id: (d['id'] as num?)?.toInt() ?? 0,
        name: '${d['name'] ?? ''}',
        phone: '${d['phone'] ?? ''}',
        email: '${d['email'] ?? ''}',
        nationality: '${d['nationality'] ?? ''}',
        vip: d['vip'] == true,
        note: '${d['note'] ?? ''}',
        tags: '${d['tags'] ?? ''}',
        totalSpent: (d['total_spent'] as num?)?.toDouble() ?? 0,
        stays: ((d['stays'] as List?) ?? []).map((e) => GuestStay.fromJson(e as Map)).toList(),
      );
}

class GuestLoyalty {
  final int points, earned, redeemed;
  final String tier, name;
  GuestLoyalty({required this.name, required this.tier, required this.points, required this.earned, required this.redeemed});
  factory GuestLoyalty.fromJson(Map d) => GuestLoyalty(
        name: '${d['name'] ?? ''}',
        tier: '${d['tier'] ?? 'Member'}',
        points: (d['points'] as num?)?.toInt() ?? 0,
        earned: (d['earned'] as num?)?.toInt() ?? 0,
        redeemed: (d['redeemed'] as num?)?.toInt() ?? 0,
      );
}

// ---- P3: comms ----

class MsgTemplate {
  final int id;
  final String name, channel, subject, body;
  final bool active;
  MsgTemplate({required this.id, required this.name, required this.channel, required this.subject, required this.body, required this.active});
  factory MsgTemplate.fromJson(Map d) => MsgTemplate(
        id: (d['id'] as num?)?.toInt() ?? 0,
        name: '${d['name'] ?? ''}',
        channel: '${d['channel'] ?? ''}',
        subject: '${d['subject'] ?? ''}',
        body: '${d['body'] ?? ''}',
        active: d['active'] == true,
      );
}

class CommsTemplates {
  final List<MsgTemplate> templates;
  final Map<String, bool> channelsReady;
  CommsTemplates({required this.templates, required this.channelsReady});
  factory CommsTemplates.fromJson(Map d) => CommsTemplates(
        templates: ((d['templates'] as List?) ?? []).map((e) => MsgTemplate.fromJson(e as Map)).toList(),
        channelsReady: ((d['channels_ready'] as Map?) ?? {}).map((k, v) => MapEntry('$k', v == true)),
      );
}

// ---- P3: loyalty dashboard ----

class LoyaltyDashboard {
  final bool enabled;
  final int members, pointsOutstanding, earned, redeemed;
  final double cashLiability;
  LoyaltyDashboard({required this.enabled, required this.members, required this.pointsOutstanding,
      required this.earned, required this.redeemed, required this.cashLiability});
  factory LoyaltyDashboard.fromJson(Map d) {
    final a = (d['analytics'] as Map?) ?? {};
    return LoyaltyDashboard(
      enabled: d['enabled'] == true,
      members: (a['members'] as num?)?.toInt() ?? 0,
      pointsOutstanding: (a['points_outstanding'] as num?)?.toInt() ?? 0,
      earned: (a['earned'] as num?)?.toInt() ?? 0,
      redeemed: (a['redeemed'] as num?)?.toInt() ?? 0,
      cashLiability: (a['cash_liability'] as num?)?.toDouble() ?? 0,
    );
  }
}

// ---- P3: ancillary services + resources ----

class AncService {
  final int id, durationMin;
  final String kind, name;
  final double price;
  final bool active;
  AncService({required this.id, required this.kind, required this.name, required this.durationMin, required this.price, required this.active});
  factory AncService.fromJson(Map d) => AncService(
        id: (d['id'] as num?)?.toInt() ?? 0,
        kind: '${d['kind'] ?? ''}',
        name: '${d['name'] ?? ''}',
        durationMin: (d['duration_min'] as num?)?.toInt() ?? 0,
        price: (d['price'] as num?)?.toDouble() ?? 0,
        active: d['active'] == true,
      );
}

class AncBooking {
  final int id, serviceId;
  final String guestName, invoiceId, scheduledAt, status;
  final double price;
  AncBooking({required this.id, required this.serviceId, required this.guestName, required this.invoiceId,
      required this.scheduledAt, required this.status, required this.price});
  factory AncBooking.fromJson(Map d) => AncBooking(
        id: (d['id'] as num?)?.toInt() ?? 0,
        serviceId: (d['service_id'] as num?)?.toInt() ?? 0,
        guestName: '${d['guest_name'] ?? ''}',
        invoiceId: '${d['invoice_id'] ?? ''}',
        scheduledAt: '${d['scheduled_at'] ?? ''}',
        status: '${d['status'] ?? ''}',
        price: (d['price'] as num?)?.toDouble() ?? 0,
      );
}

class AncData {
  final List<AncService> services;
  final List<AncBooking> bookings;
  AncData({required this.services, required this.bookings});
  factory AncData.fromJson(Map d) => AncData(
        services: ((d['services'] as List?) ?? []).map((e) => AncService.fromJson(e as Map)).toList(),
        bookings: ((d['bookings'] as List?) ?? []).map((e) => AncBooking.fromJson(e as Map)).toList(),
      );
}

class ResourceItem {
  final int id, capacity, unitsHeld;
  final String kind, name, location, unitLabel;
  final double unitPrice;
  final bool active;
  ResourceItem({required this.id, required this.kind, required this.name, required this.location,
      required this.capacity, required this.unitPrice, required this.unitLabel, required this.active, required this.unitsHeld});
  factory ResourceItem.fromJson(Map d) => ResourceItem(
        id: (d['id'] as num?)?.toInt() ?? 0,
        kind: '${d['kind'] ?? ''}',
        name: '${d['name'] ?? ''}',
        location: '${d['location'] ?? ''}',
        capacity: (d['capacity'] as num?)?.toInt() ?? 0,
        unitPrice: (d['unit_price'] as num?)?.toDouble() ?? 0,
        unitLabel: '${d['unit_label'] ?? ''}',
        active: d['active'] == true,
        unitsHeld: (d['units_held'] as num?)?.toInt() ?? 0,
      );
}

// ---- P4: money back-office ----

class WalletBalance {
  final String currency, kind;
  final double balance;
  WalletBalance({required this.currency, required this.kind, required this.balance});
  factory WalletBalance.fromJson(Map d) => WalletBalance(
        currency: '${d['currency'] ?? ''}', kind: '${d['kind'] ?? ''}',
        balance: (d['balance'] as num?)?.toDouble() ?? 0);
}

class WalletLedgerRow {
  final String direction, currency, reason, createdAt;
  final double amount, balanceAfter;
  WalletLedgerRow({required this.direction, required this.amount, required this.balanceAfter,
      required this.currency, required this.reason, required this.createdAt});
  factory WalletLedgerRow.fromJson(Map d) => WalletLedgerRow(
        direction: '${d['direction'] ?? ''}',
        amount: (d['amount'] as num?)?.toDouble() ?? 0,
        balanceAfter: (d['balance_after'] as num?)?.toDouble() ?? 0,
        currency: '${d['currency'] ?? ''}', reason: '${d['reason'] ?? ''}', createdAt: '${d['created_at'] ?? ''}');
}

class WalletData {
  final List<WalletBalance> wallets;
  final List<WalletLedgerRow> ledger;
  WalletData({required this.wallets, required this.ledger});
  factory WalletData.fromJson(Map d) => WalletData(
        wallets: ((d['wallets'] as List?) ?? []).map((e) => WalletBalance.fromJson(e as Map)).toList(),
        ledger: ((d['ledger'] as List?) ?? []).map((e) => WalletLedgerRow.fromJson(e as Map)).toList());
}

class PayoutRequest {
  final int id;
  final String currency, state, bank, createdAt;
  final double amount, fee;
  PayoutRequest({required this.id, required this.amount, required this.fee, required this.currency,
      required this.state, required this.bank, required this.createdAt});
  factory PayoutRequest.fromJson(Map d) => PayoutRequest(
        id: (d['id'] as num?)?.toInt() ?? 0,
        amount: (d['amount'] as num?)?.toDouble() ?? 0,
        fee: (d['fee'] as num?)?.toDouble() ?? 0,
        currency: '${d['currency'] ?? ''}', state: '${d['state'] ?? ''}',
        bank: '${d['bank'] ?? ''}', createdAt: '${d['created_at'] ?? ''}');
}

class PayoutBankAccount {
  final int id;
  final String bankName, accountNumber, accountName;
  final bool isDefault;
  PayoutBankAccount({required this.id, required this.bankName, required this.accountNumber, required this.accountName, required this.isDefault});
  factory PayoutBankAccount.fromJson(Map d) => PayoutBankAccount(
        id: (d['id'] as num?)?.toInt() ?? 0,
        bankName: '${d['bank_name'] ?? ''}', accountNumber: '${d['account_number'] ?? ''}',
        accountName: '${d['account_name'] ?? ''}', isDefault: d['is_default'] == true);
}

class PayoutsData {
  final bool enabled;
  final List<({String currency, double available})> payable;
  final List<PayoutBankAccount> accounts;
  final List<PayoutRequest> requests;
  PayoutsData({required this.enabled, required this.payable, required this.accounts, required this.requests});
  factory PayoutsData.fromJson(Map d) => PayoutsData(
        enabled: d['enabled'] == true,
        payable: ((d['payable'] as List?) ?? []).map((e) {
          final m = e as Map;
          return (currency: '${m['currency'] ?? ''}', available: (m['available'] as num?)?.toDouble() ?? 0.0);
        }).toList(),
        accounts: ((d['accounts'] as List?) ?? []).map((e) => PayoutBankAccount.fromJson(e as Map)).toList(),
        requests: ((d['requests'] as List?) ?? []).map((e) => PayoutRequest.fromJson(e as Map)).toList());
}

/// A generic key→number section used for the finance read screens (TB / P&L / BS
/// / AR ageing / tax report) — rendered as labelled rows without a bespoke model
/// per report. Values are coerced to display strings.
class KeyedReport {
  final Map<String, dynamic> raw;
  KeyedReport(this.raw);
}

class ApInvoice {
  final int id;
  final String reference, vendor, currency, status, issueDate, dueDate;
  final double amount;
  ApInvoice({required this.id, required this.reference, required this.vendor, required this.amount,
      required this.currency, required this.status, required this.issueDate, required this.dueDate});
  factory ApInvoice.fromJson(Map d) => ApInvoice(
        id: (d['id'] as num?)?.toInt() ?? 0,
        reference: '${d['reference'] ?? ''}', vendor: '${d['vendor'] ?? ''}',
        amount: (d['amount'] as num?)?.toDouble() ?? 0, currency: '${d['currency'] ?? ''}',
        status: '${d['status'] ?? ''}', issueDate: '${d['issue_date'] ?? ''}', dueDate: '${d['due_date'] ?? ''}');
}

class TreasuryAccount {
  final int id;
  final String name, kind, currency;
  final double balance;
  TreasuryAccount({required this.id, required this.name, required this.kind, required this.currency, required this.balance});
  factory TreasuryAccount.fromJson(Map d) => TreasuryAccount(
        id: (d['id'] as num?)?.toInt() ?? 0, name: '${d['name'] ?? ''}', kind: '${d['kind'] ?? ''}',
        currency: '${d['currency'] ?? ''}', balance: (d['balance'] as num?)?.toDouble() ?? 0);
}

class CorporateAccount {
  final int id;
  final String name, type, status;
  final double balance, creditLimit;
  CorporateAccount({required this.id, required this.name, required this.type, required this.status, required this.balance, required this.creditLimit});
  factory CorporateAccount.fromJson(Map d) => CorporateAccount(
        id: (d['id'] as num?)?.toInt() ?? 0, name: '${d['name'] ?? ''}', type: '${d['type'] ?? ''}',
        status: '${d['status'] ?? ''}', balance: (d['balance'] as num?)?.toDouble() ?? 0,
        creditLimit: (d['credit_limit'] as num?)?.toDouble() ?? 0);
}

class TaxProfile {
  final int id;
  final String name, mode;
  final double rate;
  final bool active;
  TaxProfile({required this.id, required this.name, required this.mode, required this.rate, required this.active});
  factory TaxProfile.fromJson(Map d) => TaxProfile(
        id: (d['id'] as num?)?.toInt() ?? 0, name: '${d['name'] ?? ''}', mode: '${d['mode'] ?? ''}',
        rate: (d['rate'] as num?)?.toDouble() ?? 0, active: d['active'] == true);
}
