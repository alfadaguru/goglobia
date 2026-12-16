import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../core/local_store.dart';
import '../core/sync_service.dart';
import '../data/supplier_repository.dart';
import '../data/models.dart';

final repoProvider = Provider<SupplierRepository>((ref) => SupplierRepository());

// ---- offline-first: connectivity + outbox sync ----

/// Live connectivity. `true` = at least one usable transport is up.
/// Starts optimistic (true) so the first read hits the network.
final connectivityProvider = StreamProvider<bool>((ref) async* {
  final conn = Connectivity();
  bool up(List<ConnectivityResult> r) => r.any((c) => c != ConnectivityResult.none);
  yield up(await conn.checkConnectivity());
  yield* conn.onConnectivityChanged.map(up);
});

/// Simple sync-of-truth bool for the UI (defaults online while loading).
final isOnlineProvider = Provider<bool>((ref) =>
    ref.watch(connectivityProvider).maybeWhen(data: (v) => v, orElse: () => true));

final syncServiceProvider = Provider<SyncService>(
    (ref) => SyncService(ref.read(repoProvider), LocalStore.instance));

/// Number of writes waiting in the offline outbox (drives the sync badge).
class PendingWrites extends AsyncNotifier<int> {
  @override
  Future<int> build() => ref.read(repoProvider).pendingWrites();
  Future<void> refresh() async {
    state = AsyncData(await ref.read(repoProvider).pendingWrites());
  }
}
final pendingWritesProvider = AsyncNotifierProvider<PendingWrites, int>(PendingWrites.new);

/// Drain the outbox; returns how many flushed. Refreshes the badge + reads.
/// Takes a [WidgetRef] since it's driven from the UI (tap / reconnect listener).
Future<int> drainOutbox(WidgetRef ref) async {
  final flushed = await ref.read(syncServiceProvider).drain();
  if (flushed > 0) {
    ref.invalidate(overviewProvider);
    ref.invalidate(reservationsProvider);
  }
  await ref.read(pendingWritesProvider.notifier).refresh();
  return flushed;
}

/// Whether a refresh-token session exists on device (decides login vs home on boot).
final sessionProvider = FutureProvider<bool>((ref) async {
  return ref.read(repoProvider).hasSession();
});

/// The authenticated supplier identity + permissions.
final meProvider = FutureProvider<SupplierMe>((ref) async {
  return ref.read(repoProvider).me();
});

/// The supplier's hotels + quota.
final propertiesProvider =
    FutureProvider<(List<Property>, PropertyQuota)>((ref) async {
  return ref.read(repoProvider).properties();
});

// ---- Phase 2: front desk + reservations ----
// Riverpod 3 removed StateProvider — use a Notifier with a `state` setter.

/// The property currently in focus for the front desk (null = all / auto).
class ActiveStay extends Notifier<int?> {
  @override
  int? build() => null;
  @override
  set state(int? v) => super.state = v;
}
final activeStayProvider = NotifierProvider<ActiveStay, int?>(ActiveStay.new);

/// Today's front-desk overview for the active property.
final overviewProvider = FutureProvider<FrontDeskOverview>((ref) async {
  final stay = ref.watch(activeStayProvider);
  return ref.read(repoProvider).frontDeskOverview(stayId: stay);
});

/// A text search filter for the reservations list.
class ResvSearch extends Notifier<String> {
  @override
  String build() => '';
  @override
  set state(String v) => super.state = v;
}
final resvSearchProvider = NotifierProvider<ResvSearch, String>(ResvSearch.new);

/// The reservations list for the active property (+ search).
final reservationsProvider = FutureProvider<List<ResvSummary>>((ref) async {
  final stay = ref.watch(activeStayProvider);
  final q = ref.watch(resvSearchProvider);
  return ref.read(repoProvider).reservations(stayId: stay, q: q);
});

/// Detail for one reservation (family keyed by invoice id).
final reservationDetailProvider =
    FutureProvider.family<ResvDetail, String>((ref, invoiceId) async {
  return ref.read(repoProvider).reservationDetail(invoiceId);
});

/// Assignable physical rooms for a reservation (check-in room picker).
final assignableRoomsProvider =
    FutureProvider.family<List<AssignableRoom>, String>((ref, invoiceId) async {
  return ref.read(repoProvider).assignableRooms(invoiceId);
});

/// Sellable room types + rate options for the active property (walk-in form).
final sellableRoomsProvider = FutureProvider<List<SellableRoom>>((ref) async {
  final stay = ref.watch(activeStayProvider);
  if (stay == null || stay <= 0) return const [];
  return ref.read(repoProvider).sellableRooms(stay);
});

/// Assignable physical rooms for a (stayId, roomTypeId) pair — walk-in picker.
final walkinRoomsProvider =
    FutureProvider.family<List<AssignableRoom>, (int, int)>((ref, key) async {
  final (stayId, roomTypeId) = key;
  if (stayId <= 0 || roomTypeId <= 0) return const [];
  return ref.read(repoProvider).walkinRoomsForType(stayId, roomTypeId);
});

/// The tape chart / room board for the active property.
final roomBoardProvider = FutureProvider<RoomBoard>((ref) async {
  final stay = ref.watch(activeStayProvider);
  if (stay == null || stay <= 0) {
    return RoomBoard(stayId: 0, tally: const {}, rooms: const []);
  }
  return ref.read(repoProvider).roomBoard(stay);
});

/// Owner 360° portfolio analytics (earnings + today, across all owned stays).
final analyticsProvider = FutureProvider<OwnerAnalytics>((ref) async {
  return ref.read(repoProvider).analytics();
});

// ---- P1: housekeeping ----

/// The HK status model + transitions for the active property (cached once).
final hkStatusModelProvider = FutureProvider.family<HkStatusModel, int>((ref, stayId) async {
  return ref.read(repoProvider).hkStatusModel(stayId);
});

/// The housekeeping task board for the active property (today).
final hkTasksProvider = FutureProvider<List<HkTask>>((ref) async {
  final stay = ref.watch(activeStayProvider);
  if (stay == null || stay <= 0) return const [];
  return ref.read(repoProvider).hkTasks(stay);
});

// ---- P1: POS ----

final posOutletsProvider = FutureProvider<List<PosOutlet>>((ref) async {
  final stay = ref.watch(activeStayProvider);
  if (stay == null || stay <= 0) return const [];
  return ref.read(repoProvider).posOutlets(stay);
});

final posMenuProvider = FutureProvider.family<List<PosMenuItem>, int>((ref, outletId) async {
  final stay = ref.watch(activeStayProvider);
  if (stay == null || stay <= 0) return const [];
  return ref.read(repoProvider).posMenu(stay, outletId);
});

final posChargeTargetsProvider = FutureProvider<List<ChargeTarget>>((ref) async {
  final stay = ref.watch(activeStayProvider);
  if (stay == null || stay <= 0) return const [];
  return ref.read(repoProvider).posChargeTargets(stay);
});

/// Housekeeping + POS write actions, invalidating the reads they affect.
class HkPosActions {
  HkPosActions(this.ref);
  final Ref ref;

  int get _stay => ref.read(activeStayProvider) ?? 0;

  Future<ActionResult> setRoomStatus(int physicalRoomId, String to) async {
    final r = await ref.read(repoProvider).hkSetRoomStatus(_stay, physicalRoomId, to);
    ref.invalidate(roomBoardProvider);
    return r;
  }

  Future<ActionResult> roomMove(String invoiceId, int toRoomId) async {
    final r = await ref.read(repoProvider).roomMove(invoiceId, toRoomId);
    ref.invalidate(roomBoardProvider);
    ref.invalidate(reservationDetailProvider(invoiceId));
    return r;
  }

  Future<ActionResult> taskAssign(int taskId, String attendant) async {
    final r = await ref.read(repoProvider).hkTaskAssign(_stay, taskId, attendant);
    ref.invalidate(hkTasksProvider);
    return r;
  }

  Future<ActionResult> taskStatus(int taskId, String to) async {
    final r = await ref.read(repoProvider).hkTaskStatus(_stay, taskId, to);
    ref.invalidate(hkTasksProvider);
    return r;
  }

  Future<ActionResult> taskInspect(int taskId, {required bool pass, String failReason = ''}) async {
    final r = await ref.read(repoProvider).hkTaskInspect(_stay, taskId, pass: pass, failReason: failReason);
    ref.invalidate(hkTasksProvider);
    ref.invalidate(roomBoardProvider); // a pass flips the room to inspected
    return r;
  }

  Future<PosOrder> posOpenOrder(int outletId, {String tableLabel = '', String currency = 'USD'}) =>
      ref.read(repoProvider).posOpenOrder(_stay, outletId, tableLabel: tableLabel, currency: currency);

  Future<PosOrder> posAddItem(int orderId, int menuItemId, {int qty = 1}) =>
      ref.read(repoProvider).posAddItem(_stay, orderId, menuItemId, qty: qty);

  Future<ActionResult> posSettle(int orderId, {required String tender, String? invoiceId}) async {
    final r = await ref.read(repoProvider).posSettle(_stay, orderId, tender: tender, invoiceId: invoiceId);
    // A charge-to-room lands on a folio; refresh that reservation's detail if open.
    if (invoiceId != null) ref.invalidate(reservationDetailProvider(invoiceId));
    return r;
  }
}

final hkPosActionsProvider = Provider<HkPosActions>((ref) => HkPosActions(ref));

// ---- P2: pricing / inventory / groups / reviews ----

final rateRulesProvider = FutureProvider.family<(List<RateRule>, Map<String, String>), int>((ref, stayId) async {
  return ref.read(repoProvider).rateRules(stayId);
});

/// Calendar window start (null = today) + the grid for the active property.
class CalStart extends Notifier<String?> {
  @override
  String? build() => null;
  @override
  set state(String? v) => super.state = v;
}
final calStartProvider = NotifierProvider<CalStart, String?>(CalStart.new);

final calendarProvider = FutureProvider<CalendarGrid>((ref) async {
  final stay = ref.watch(activeStayProvider);
  if (stay == null || stay <= 0) return CalendarGrid(dates: const [], rooms: const []);
  return ref.read(repoProvider).calendarGrid(stay, start: ref.watch(calStartProvider));
});

final rmsProvider = FutureProvider.family<RmsDashboard, int>((ref, stayId) async {
  return ref.read(repoProvider).rms(stayId);
});

final channelsProvider = FutureProvider.family<ChannelInfo, int>((ref, stayId) async {
  return ref.read(repoProvider).channels(stayId);
});

final groupsProvider = FutureProvider<List<GroupSummary>>((ref) async {
  final stay = ref.watch(activeStayProvider);
  if (stay == null || stay <= 0) return const [];
  return ref.read(repoProvider).groups(stay);
});

final groupDetailProvider = FutureProvider.family<GroupDetail, int>((ref, groupId) async {
  return ref.read(repoProvider).groupDetail(groupId);
});

/// Review moderation filter + list.
class ReviewFilter extends Notifier<String> {
  @override
  String build() => '';
  @override
  set state(String v) => super.state = v;
}
final reviewFilterProvider = NotifierProvider<ReviewFilter, String>(ReviewFilter.new);

final reviewsProvider = FutureProvider<List<Review>>((ref) async {
  final f = ref.watch(reviewFilterProvider);
  return ref.read(repoProvider).reviews(status: f.isEmpty ? null : f);
});

final reputationProvider = FutureProvider<Reputation>((ref) async {
  return ref.read(repoProvider).reputation();
});

/// P2 write actions (pricing / calendar / channel / groups / reviews).
class P2Actions {
  P2Actions(this.ref);
  final Ref ref;
  int get _stay => ref.read(activeStayProvider) ?? 0;

  Future<ActionResult> rateAdd(Map<String, dynamic> body) async {
    final r = await ref.read(repoProvider).rateRuleAdd(_stay, body);
    ref.invalidate(rateRulesProvider(_stay));
    return r;
  }

  Future<ActionResult> rateToggle(int ruleId) async {
    final r = await ref.read(repoProvider).rateRuleToggle(_stay, ruleId);
    ref.invalidate(rateRulesProvider(_stay));
    return r;
  }

  Future<ActionResult> rateDelete(int ruleId) async {
    final r = await ref.read(repoProvider).rateRuleDelete(_stay, ruleId);
    ref.invalidate(rateRulesProvider(_stay));
    return r;
  }

  Future<ActionResult> calendarSet(Map<String, dynamic> body) async {
    final r = await ref.read(repoProvider).calendarSet(_stay, body);
    ref.invalidate(calendarProvider);
    return r;
  }

  Future<ActionResult> bulkPrice(int roomId, Map<String, dynamic> body) async {
    final r = await ref.read(repoProvider).bulkPrice(_stay, roomId, body);
    ref.invalidate(calendarProvider);
    return r;
  }

  Future<ActionResult> channelMapAdd(Map<String, dynamic> body) async {
    final r = await ref.read(repoProvider).channelMapAdd(_stay, body);
    ref.invalidate(channelsProvider(_stay));
    return r;
  }

  Future<ActionResult> channelMapDelete(int mapId) async {
    final r = await ref.read(repoProvider).channelMapDelete(_stay, mapId);
    ref.invalidate(channelsProvider(_stay));
    return r;
  }

  Future<ActionResult> groupStatus(int groupId, String to) async {
    final r = await ref.read(repoProvider).groupStatus(groupId, to);
    ref.invalidate(groupDetailProvider(groupId));
    ref.invalidate(groupsProvider);
    return r;
  }

  Future<ActionResult> groupMemberAction(int groupId, int memberId, String action) async {
    final r = await ref.read(repoProvider).groupMemberAction(memberId, action);
    ref.invalidate(groupDetailProvider(groupId));
    return r;
  }

  Future<ActionResult> reviewStatus(int reviewId, String to) async {
    final r = await ref.read(repoProvider).reviewStatus(reviewId, to);
    ref.invalidate(reviewsProvider);
    ref.invalidate(reputationProvider);
    return r;
  }

  Future<ActionResult> reviewReply(int reviewId, String reply) async {
    final r = await ref.read(repoProvider).reviewReply(reviewId, reply);
    ref.invalidate(reviewsProvider);
    return r;
  }

  Future<String> reputationSuggest(int rating, String? comment) =>
      ref.read(repoProvider).reputationSuggest(rating: rating, comment: comment);
}

final p2ActionsProvider = Provider<P2Actions>((ref) => P2Actions(ref));

// ---- P3: guest experience ----

final ticketsProvider = FutureProvider.family<List<ServiceTicket>, int>((ref, stayId) async {
  return ref.read(repoProvider).tickets(stayId);
});

/// Guests CRM search text + list.
class GuestSearch extends Notifier<String> {
  @override
  String build() => '';
  @override
  set state(String v) => super.state = v;
}
final guestSearchProvider = NotifierProvider<GuestSearch, String>(GuestSearch.new);

final guestsCrmProvider = FutureProvider<List<GuestSummary>>((ref) async {
  final q = ref.watch(guestSearchProvider);
  return ref.read(repoProvider).guestsCrm(q: q.isEmpty ? null : q);
});

final guestDetailProvider = FutureProvider.family<GuestDetail, int>((ref, guestId) async {
  return ref.read(repoProvider).guestDetail(guestId);
});

final commsTemplatesProvider = FutureProvider.family<CommsTemplates, int>((ref, stayId) async {
  return ref.read(repoProvider).commsTemplates(stayId);
});

final loyaltyProvider = FutureProvider<LoyaltyDashboard>((ref) async {
  return ref.read(repoProvider).loyalty();
});

final servicesProvider = FutureProvider<AncData>((ref) async {
  final stay = ref.watch(activeStayProvider);
  if (stay == null || stay <= 0) return AncData(services: const [], bookings: const []);
  return ref.read(repoProvider).services(stay);
});

final resourcesProvider = FutureProvider<List<ResourceItem>>((ref) async {
  final stay = ref.watch(activeStayProvider);
  if (stay == null || stay <= 0) return const [];
  return ref.read(repoProvider).resources(stay);
});

/// P3 write actions (tickets / guests / comms / services / resources).
class P3Actions {
  P3Actions(this.ref);
  final Ref ref;
  int get _stay => ref.read(activeStayProvider) ?? 0;

  Future<ActionResult> ticketAdd(int stayId, Map<String, dynamic> body) async {
    final r = await ref.read(repoProvider).ticketAdd(stayId, body);
    ref.invalidate(ticketsProvider(stayId));
    return r;
  }

  Future<ActionResult> ticketAction(int stayId, int ticketId, String action, {Map<String, dynamic>? body}) async {
    final r = await ref.read(repoProvider).ticketAction(stayId, ticketId, action, body: body);
    ref.invalidate(ticketsProvider(stayId));
    return r;
  }

  Future<ActionResult> guestNote(int guestId, {required bool vip, String note = '', String tags = ''}) async {
    final r = await ref.read(repoProvider).guestNote(guestId, vip: vip, note: note, tags: tags);
    ref.invalidate(guestDetailProvider(guestId));
    ref.invalidate(guestsCrmProvider);
    return r;
  }

  Future<ActionResult> commsTemplateAdd(int stayId, Map<String, dynamic> body) async {
    final r = await ref.read(repoProvider).commsTemplateAdd(stayId, body);
    ref.invalidate(commsTemplatesProvider(stayId));
    return r;
  }

  Future<ActionResult> commsTemplateDelete(int stayId, int templateId) async {
    final r = await ref.read(repoProvider).commsTemplateDelete(stayId, templateId);
    ref.invalidate(commsTemplatesProvider(stayId));
    return r;
  }

  Future<ActionResult> commsSend(int stayId, Map<String, dynamic> body) =>
      ref.read(repoProvider).commsSend(stayId, body);

  Future<ActionResult> serviceAdd(Map<String, dynamic> body) async {
    final r = await ref.read(repoProvider).serviceAdd(_stay, body);
    ref.invalidate(servicesProvider);
    return r;
  }

  Future<ActionResult> serviceBook(Map<String, dynamic> body) async {
    final r = await ref.read(repoProvider).serviceBook(_stay, body);
    ref.invalidate(servicesProvider);
    return r;
  }

  Future<ActionResult> serviceBookingStatus(int bookingId, String status) async {
    final r = await ref.read(repoProvider).serviceBookingStatus(_stay, bookingId, status);
    ref.invalidate(servicesProvider);
    return r;
  }

  Future<ActionResult> resourceReserve(Map<String, dynamic> body) async {
    final r = await ref.read(repoProvider).resourceReserve(_stay, body);
    ref.invalidate(resourcesProvider);
    return r;
  }
}

final p3ActionsProvider = Provider<P3Actions>((ref) => P3Actions(ref));

// ---- P4: money back-office ----

final walletProvider = FutureProvider<WalletData>((ref) async => ref.read(repoProvider).wallet());
final payoutsProvider = FutureProvider<PayoutsData>((ref) async => ref.read(repoProvider).payouts());
final apInvoicesProvider = FutureProvider<List<ApInvoice>>((ref) async => ref.read(repoProvider).apInvoices());
final treasuryProvider = FutureProvider<List<TreasuryAccount>>((ref) async => ref.read(repoProvider).treasury());
final corporateProvider = FutureProvider<List<CorporateAccount>>((ref) async => ref.read(repoProvider).corporate());
final taxProvider = FutureProvider<(List<TaxProfile>, Map)>((ref) async => ref.read(repoProvider).tax());
final financeReportProvider = FutureProvider<Map>((ref) async => ref.read(repoProvider).financeReport());
final settlementReportProvider = FutureProvider<Map>((ref) async => ref.read(repoProvider).settlementReport());
final arReportProvider = FutureProvider<Map>((ref) async => ref.read(repoProvider).arReport());

class P4Actions {
  P4Actions(this.ref);
  final Ref ref;

  Future<ActionResult> payoutRequest({required double amount, required String currency, int? accountId}) async {
    final r = await ref.read(repoProvider).payoutRequest(amount: amount, currency: currency, accountId: accountId);
    ref.invalidate(payoutsProvider);
    ref.invalidate(walletProvider);
    return r;
  }

  Future<ActionResult> apApprove(int invoiceId) async {
    final r = await ref.read(repoProvider).apApprove(invoiceId);
    ref.invalidate(apInvoicesProvider);
    ref.invalidate(financeReportProvider);
    return r;
  }
}

final p4ActionsProvider = Provider<P4Actions>((ref) => P4Actions(ref));

/// Performs front-desk WRITES, then invalidates the reads they affect so the
/// UI reflects the new state. Each method returns the [ActionResult] (or walk-in
/// data) so the caller can print a receipt / show a message.
class FrontDeskActions {
  FrontDeskActions(this.ref);
  final Ref ref;

  Future<void> _refreshAround(String invoiceId) async {
    ref.invalidate(reservationDetailProvider(invoiceId));
    ref.invalidate(overviewProvider);
    ref.invalidate(reservationsProvider);
    await ref.read(pendingWritesProvider.notifier).refresh();
  }

  Future<ActionResult> checkIn(String invoiceId, {int? physicalRoomId, String? guestName}) async {
    final r = await ref.read(repoProvider)
        .checkInQueued(invoiceId, physicalRoomId: physicalRoomId, guestName: guestName);
    await _refreshAround(invoiceId);
    return r;
  }

  Future<ActionResult> checkOut(String invoiceId, {String? guestName}) async {
    final r = await ref.read(repoProvider).checkOutQueued(invoiceId, guestName: guestName);
    await _refreshAround(invoiceId);
    return r;
  }

  Future<ActionResult> takePayment(String invoiceId, {double? amount, required String tender, String? guestName}) async {
    final r = await ref.read(repoProvider)
        .takePaymentQueued(invoiceId, amount: amount, tender: tender, guestName: guestName);
    await _refreshAround(invoiceId);
    return r;
  }

  Future<Map> createWalkIn(Map<String, dynamic> body) async {
    // Walk-in is not queued offline: it needs the engine's server-side pricing,
    // oversell hold and invoice id, none of which can be produced on-device. The
    // repository throws when offline and the UI surfaces that honestly.
    final data = await ref.read(repoProvider).createWalkIn(body);
    ref.invalidate(overviewProvider);
    ref.invalidate(reservationsProvider);
    return data;
  }
}

final frontDeskActionsProvider = Provider<FrontDeskActions>((ref) => FrontDeskActions(ref));

/// Login action state (idle / loading / error), driving the login button.
/// Riverpod 3 uses AsyncNotifier (StateNotifier was removed).
class LoginController extends AsyncNotifier<void> {
  @override
  Future<void> build() async {}

  Future<bool> submit(String email, String password) async {
    state = const AsyncLoading();
    try {
      await ref.read(repoProvider).login(email.trim(), password);
      ref.invalidate(meProvider);
      ref.invalidate(propertiesProvider);
      ref.invalidate(sessionProvider);
      state = const AsyncData(null);
      return true;
    } catch (e, st) {
      state = AsyncError(e, st);
      return false;
    }
  }
}

final loginControllerProvider =
    AsyncNotifierProvider<LoginController, void>(LoginController.new);
