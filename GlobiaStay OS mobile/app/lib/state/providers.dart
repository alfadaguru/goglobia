import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../data/supplier_repository.dart';
import '../data/models.dart';

final repoProvider = Provider<SupplierRepository>((ref) => SupplierRepository());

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

/// Performs front-desk WRITES, then invalidates the reads they affect so the
/// UI reflects the new state. Each method returns the [ActionResult] (or walk-in
/// data) so the caller can print a receipt / show a message.
class FrontDeskActions {
  FrontDeskActions(this.ref);
  final Ref ref;

  void _refreshAround(String invoiceId) {
    ref.invalidate(reservationDetailProvider(invoiceId));
    ref.invalidate(overviewProvider);
    ref.invalidate(reservationsProvider);
  }

  Future<ActionResult> checkIn(String invoiceId, {int? physicalRoomId}) async {
    final r = await ref.read(repoProvider).checkIn(invoiceId, physicalRoomId: physicalRoomId);
    _refreshAround(invoiceId);
    return r;
  }

  Future<ActionResult> checkOut(String invoiceId) async {
    final r = await ref.read(repoProvider).checkOut(invoiceId);
    _refreshAround(invoiceId);
    return r;
  }

  Future<ActionResult> takePayment(String invoiceId, {double? amount, required String tender}) async {
    final r = await ref.read(repoProvider).takePayment(invoiceId, amount: amount, tender: tender);
    _refreshAround(invoiceId);
    return r;
  }

  Future<Map> createWalkIn(Map<String, dynamic> body) async {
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
