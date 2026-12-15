import 'package:flutter/material.dart';
import 'package:intl/intl.dart';
import '../core/theme.dart';
import '../data/models.dart';

/// A colour-coded chip for a reservation's stay state / status.
class StayStateChip extends StatelessWidget {
  final ResvSummary r;
  const StayStateChip(this.r, {super.key});

  @override
  Widget build(BuildContext context) {
    late Color bg, fg;
    late String label;
    final bs = r.bookingStatus.toLowerCase();
    if (r.noShow) {
      bg = const Color(0xFFfef2f2); fg = const Color(0xFFb91c1c); label = 'No-show';
    } else if (bs == 'cancelled') {
      bg = const Color(0xFFf3f4f6); fg = GsColors.ink3; label = 'Cancelled';
    } else {
      switch (r.stayState) {
        case 'checked_in':
          bg = const Color(0xFFecfdf5); fg = const Color(0xFF15803d); label = 'In-house'; break;
        case 'checked_out':
          bg = const Color(0xFFf3f4f6); fg = GsColors.ink3; label = 'Checked out'; break;
        default:
          bg = const Color(0xFFeff6ff); fg = GsColors.brandDark; label = 'Confirmed';
      }
    }
    return _chip(label, bg, fg);
  }
}

class PayChip extends StatelessWidget {
  final String paymentStatus;
  const PayChip(this.paymentStatus, {super.key});
  @override
  Widget build(BuildContext context) {
    final p = paymentStatus.toLowerCase();
    late Color bg, fg; late String label;
    if (p == 'paid') { bg = const Color(0xFFecfdf5); fg = const Color(0xFF15803d); label = 'Paid'; }
    else if (p == 'partially_paid') { bg = const Color(0xFFfffbeb); fg = const Color(0xFFb45309); label = 'Part-paid'; }
    else if (p == 'refunded') { bg = const Color(0xFFf3f4f6); fg = GsColors.ink3; label = 'Refunded'; }
    else { bg = const Color(0xFFfef2f2); fg = const Color(0xFFb91c1c); label = 'Unpaid'; }
    return _chip(label, bg, fg);
  }
}

Widget _chip(String label, Color bg, Color fg) => Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3),
      decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(999)),
      child: Text(label, style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w700, color: fg)),
    );

String fmtMoney(double amount, String currency) {
  final f = NumberFormat.currency(
      symbol: currency.isEmpty ? '' : '$currency ', decimalDigits: amount == amount.roundToDouble() ? 0 : 2);
  return f.format(amount).trim();
}

String fmtDate(String iso) {
  if (iso.isEmpty) return '—';
  try {
    final d = DateTime.parse(iso);
    return DateFormat('d MMM').format(d);
  } catch (_) {
    return iso;
  }
}
