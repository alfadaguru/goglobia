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
