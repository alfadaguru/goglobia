import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../core/theme.dart';
import '../data/models.dart';
import '../state/providers.dart';
import 'frontdesk_action_sheets.dart';
import 'widgets.dart';

/// Phase 2 — a single reservation: guest, stay, assigned room, folio + balance.
/// Read-only in this phase; actions (check-in/out, payment) land in Phase 3.
class ReservationDetailScreen extends ConsumerWidget {
  final String invoiceId;
  const ReservationDetailScreen({super.key, required this.invoiceId});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final detail = ref.watch(reservationDetailProvider(invoiceId));
    return Scaffold(
      appBar: AppBar(title: Text('Booking #$invoiceId')),
      body: detail.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (e, _) => _error(context, ref, e.toString()),
        data: (d) => RefreshIndicator(
          onRefresh: () async {
            ref.invalidate(reservationDetailProvider(invoiceId));
            await ref.read(reservationDetailProvider(invoiceId).future);
          },
          child: ListView(
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 24),
            children: [
              _guestCard(d),
              const SizedBox(height: 14),
              _stayCard(d),
              const SizedBox(height: 14),
              _folioCard(d),
            ],
          ),
        ),
      ),
      bottomNavigationBar: detail.maybeWhen(
        data: (d) => _ActionBar(detail: d),
        orElse: () => null,
      ),
    );
  }

  Widget _guestCard(ResvDetail d) => _card(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(children: [
              CircleAvatar(
                radius: 22,
                backgroundColor: GsColors.brandWash,
                child: Text(
                  d.guestName.isEmpty ? '?' : d.guestName.characters.first.toUpperCase(),
                  style: const TextStyle(color: GsColors.brand700, fontWeight: FontWeight.w800, fontSize: 18),
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(d.guestName,
                        style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w800, color: GsColors.ink)),
                    Text('${d.adults} adult${d.adults == 1 ? '' : 's'}${d.children > 0 ? ' · ${d.children} child' : ''}',
                        style: const TextStyle(fontSize: 13, color: GsColors.ink3)),
                  ],
                ),
              ),
            ]),
            if (d.phone.isNotEmpty || d.email.isNotEmpty) ...[
              const SizedBox(height: 12),
              if (d.phone.isNotEmpty) _kv(Icons.phone_outlined, d.phone),
              if (d.email.isNotEmpty) _kv(Icons.mail_outline, d.email),
            ],
          ],
        ),
      );

  Widget _stayCard(ResvDetail d) => _card(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(children: [
              const Icon(Icons.hotel_outlined, size: 18, color: GsColors.ink3),
              const SizedBox(width: 8),
              Expanded(
                child: Text(d.hotelName,
                    style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700, color: GsColors.ink)),
              ),
              _bookingStateChip(d),
            ]),
            const Divider(height: 22),
            Row(children: [
              Expanded(child: _dateBlock('Check-in', d.checkin)),
              const Icon(Icons.arrow_forward, size: 18, color: GsColors.ink3),
              Expanded(child: _dateBlock('Check-out', d.checkout)),
            ]),
            if (d.roomNumber != null && d.roomNumber!.isNotEmpty) ...[
              const SizedBox(height: 14),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                decoration: BoxDecoration(color: GsColors.paper2, borderRadius: BorderRadius.circular(10)),
                child: Row(children: [
                  const Icon(Icons.meeting_room_outlined, size: 18, color: GsColors.brand700),
                  const SizedBox(width: 8),
                  Text('Room ${d.roomNumber}${d.roomFloor!.isNotEmpty ? ' · Floor ${d.roomFloor}' : ''}',
                      style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w600, color: GsColors.ink)),
                  const Spacer(),
                  if (d.roomHkStatus != null && d.roomHkStatus!.isNotEmpty)
                    Text(d.roomHkStatus!.toUpperCase(),
                        style: TextStyle(
                            fontSize: 11, fontWeight: FontWeight.w700,
                            color: d.roomHkStatus == 'clean' ? GsColors.ok : GsColors.warn)),
                ]),
              ),
            ],
          ],
        ),
      );

  Widget _folioCard(ResvDetail d) => _card(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text('Folio', style: TextStyle(fontSize: 15, fontWeight: FontWeight.w800, color: GsColors.ink)),
            const SizedBox(height: 10),
            if (d.folioItems.isEmpty)
              const Padding(
                padding: EdgeInsets.symmetric(vertical: 6),
                child: Text('No folio lines yet.', style: TextStyle(fontSize: 13.5, color: GsColors.ink3)),
              )
            else
              ...d.folioItems.map((it) => _folioRow(it, d.currency)),
            const Divider(height: 22),
            _totalRow('Charges', d.folioCharges, d.currency, GsColors.ink2),
            _totalRow('Payments', d.folioPayments, d.currency, GsColors.ok),
            const SizedBox(height: 4),
            _totalRow('Balance', d.folioBalance, d.currency, d.folioBalance > 0 ? GsColors.crit : GsColors.ink,
                bold: true),
          ],
        ),
      );

  Widget _folioRow(FolioItem it, String ccy) {
    final isPay = it.type == 'payment' || it.type == 'refund';
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 5),
      child: Row(children: [
        Expanded(
          child: Text(it.description.isEmpty ? it.type : it.description,
              style: const TextStyle(fontSize: 14, color: GsColors.ink2)),
        ),
        Text('${isPay ? '−' : ''}${fmtMoney(it.amount, ccy)}',
            style: TextStyle(
                fontSize: 14, fontWeight: FontWeight.w600,
                fontFeatures: const [], color: isPay ? GsColors.ok : GsColors.ink)),
      ]),
    );
  }

  Widget _totalRow(String label, double amount, String ccy, Color color, {bool bold = false}) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 2),
        child: Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
          Text(label,
              style: TextStyle(fontSize: bold ? 15 : 13.5, fontWeight: bold ? FontWeight.w800 : FontWeight.w600, color: color)),
          Text(fmtMoney(amount, ccy),
              style: TextStyle(fontSize: bold ? 16 : 14, fontWeight: bold ? FontWeight.w800 : FontWeight.w700, color: color)),
        ]),
      );

  Widget _bookingStateChip(ResvDetail d) {
    late Color bg, fg; late String label;
    if (d.noShow) { bg = const Color(0xFFfef2f2); fg = const Color(0xFFb91c1c); label = 'No-show'; }
    else if (d.bookingStatus.toLowerCase() == 'cancelled') { bg = const Color(0xFFf3f4f6); fg = GsColors.ink3; label = 'Cancelled'; }
    else { switch (d.stayState) {
      case 'checked_in': bg = const Color(0xFFecfdf5); fg = const Color(0xFF15803d); label = 'In-house'; break;
      case 'checked_out': bg = const Color(0xFFf3f4f6); fg = GsColors.ink3; label = 'Checked out'; break;
      default: bg = const Color(0xFFeff6ff); fg = GsColors.brandDark; label = 'Confirmed';
    } }
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3),
      decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(999)),
      child: Text(label, style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w700, color: fg)),
    );
  }

  Widget _dateBlock(String label, String iso) => Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(label, style: const TextStyle(fontSize: 11.5, color: GsColors.ink3, fontWeight: FontWeight.w600)),
          const SizedBox(height: 2),
          Text(fmtDate(iso), style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700, color: GsColors.ink)),
        ],
      );

  Widget _kv(IconData icon, String value) => Padding(
        padding: const EdgeInsets.only(top: 6),
        child: Row(children: [
          Icon(icon, size: 16, color: GsColors.ink3),
          const SizedBox(width: 8),
          Text(value, style: const TextStyle(fontSize: 13.5, color: GsColors.ink2)),
        ]),
      );

  Widget _card({required Widget child}) => Container(
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          color: GsColors.paper,
          borderRadius: BorderRadius.circular(14),
          border: Border.all(color: GsColors.line),
        ),
        child: child,
      );

  Widget _error(BuildContext context, WidgetRef ref, String msg) => Center(
        child: Padding(
          padding: const EdgeInsets.all(30),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            const Icon(Icons.error_outline, size: 44, color: GsColors.ink3),
            const SizedBox(height: 12),
            Text(msg, textAlign: TextAlign.center, style: const TextStyle(fontSize: 14, color: GsColors.ink2)),
            const SizedBox(height: 14),
            OutlinedButton(
                onPressed: () => ref.invalidate(reservationDetailProvider(invoiceId)),
                child: const Text('Try again')),
          ]),
        ),
      );
}

/// The context-aware action bar: what the desk can do next on this reservation.
/// Only shown when the login can edit (owner / permitted staff). Actions map to
/// the stay state — Confirmed → check in; In-house → payment + check out.
class _ActionBar extends ConsumerWidget {
  final ResvDetail detail;
  const _ActionBar({required this.detail});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final d = detail;
    if (!d.canEdit) return const SizedBox.shrink();
    final cancelled = d.bookingStatus.toLowerCase() == 'cancelled';
    if (cancelled) return const SizedBox.shrink();

    final buttons = <Widget>[];
    final isIn = d.stayState == 'checked_in';
    final isOut = d.stayState == 'checked_out';

    if (!isIn && !isOut) {
      buttons.add(_fill('Check in', Icons.login, () async {
        await showCheckInSheet(context, ref, d);
      }));
    }
    if (isIn) {
      if (d.folioBalance > 0) {
        buttons.add(_tonal('Take payment', Icons.payments_outlined, () async {
          await showPaymentSheet(context, ref, d);
        }));
      }
      buttons.add(_fill('Check out', Icons.logout, () async {
        await confirmAndCheckOut(context, ref, d);
      }));
    }
    // A clear-the-balance action is available whenever money is owed and the
    // guest isn't already in-house (where it's shown above).
    if (!isIn && !isOut && d.folioBalance > 0) {
      buttons.insert(0, _tonal('Take payment', Icons.payments_outlined, () async {
        await showPaymentSheet(context, ref, d);
      }));
    }

    if (buttons.isEmpty) return const SizedBox.shrink();
    return SafeArea(
      minimum: const EdgeInsets.fromLTRB(16, 8, 16, 12),
      child: Row(
        children: [
          for (int i = 0; i < buttons.length; i++) ...[
            if (i > 0) const SizedBox(width: 10),
            Expanded(child: buttons[i]),
          ],
        ],
      ),
    );
  }

  Widget _fill(String label, IconData icon, VoidCallback onTap) => SizedBox(
        height: 50,
        child: FilledButton.icon(
          onPressed: onTap,
          style: FilledButton.styleFrom(backgroundColor: GsColors.brand),
          icon: Icon(icon, size: 19),
          label: Text(label, style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700)),
        ),
      );

  Widget _tonal(String label, IconData icon, VoidCallback onTap) => SizedBox(
        height: 50,
        child: OutlinedButton.icon(
          onPressed: onTap,
          style: OutlinedButton.styleFrom(
            foregroundColor: GsColors.brand700,
            side: const BorderSide(color: GsColors.brand),
          ),
          icon: Icon(icon, size: 19),
          label: Text(label, style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700)),
        ),
      );
}
