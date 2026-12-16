import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../core/receipt_printer.dart';
import '../core/theme.dart';
import '../data/models.dart';
import '../data/supplier_repository.dart';
import '../state/providers.dart';
import 'widgets.dart';

/// Shows a snackbar and, when a Sunmi printer is present, offers to print.
void _toast(BuildContext context, String msg, {bool good = true}) {
  if (!context.mounted) return;
  ScaffoldMessenger.of(context).showSnackBar(SnackBar(
    content: Text(msg),
    backgroundColor: good ? GsColors.ok : GsColors.crit,
    behavior: SnackBarBehavior.floating,
  ));
}

// ============================================================================
// CHECK-IN sheet — pick a room (from the assignable list) then check in.
// ============================================================================
Future<bool?> showCheckInSheet(BuildContext context, WidgetRef ref, ResvDetail d) {
  return showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    backgroundColor: GsColors.paper,
    shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(20))),
    builder: (_) => _CheckInSheet(detail: d),
  );
}

class _CheckInSheet extends ConsumerStatefulWidget {
  final ResvDetail detail;
  const _CheckInSheet({required this.detail});
  @override
  ConsumerState<_CheckInSheet> createState() => _CheckInSheetState();
}

class _CheckInSheetState extends ConsumerState<_CheckInSheet> {
  int? _roomId;
  bool _busy = false;

  @override
  Widget build(BuildContext context) {
    final d = widget.detail;
    final rooms = ref.watch(assignableRoomsProvider(d.invoiceId));
    return _SheetScaffold(
      title: 'Check in',
      subtitle: d.guestName,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          const Text('Assign a room', style: TextStyle(fontSize: 13.5, fontWeight: FontWeight.w700, color: GsColors.ink2)),
          const SizedBox(height: 8),
          rooms.when(
            loading: () => const Padding(padding: EdgeInsets.all(14), child: Center(child: CircularProgressIndicator())),
            error: (e, _) => Text('Could not load rooms: $e', style: const TextStyle(fontSize: 13, color: GsColors.crit)),
            data: (list) {
              if (list.isEmpty) {
                return const Text('No assignable rooms right now — you can still check in without one and assign later.',
                    style: TextStyle(fontSize: 13, color: GsColors.ink3));
              }
              return Wrap(
                spacing: 8, runSpacing: 8,
                children: list.map((r) => _roomChip(r)).toList(),
              );
            },
          ),
          const SizedBox(height: 20),
          _PrimaryButton(
            label: _roomId == null ? 'Check in' : 'Check in & assign room',
            busy: _busy,
            onTap: () => _submit(d),
          ),
        ],
      ),
    );
  }

  Widget _roomChip(AssignableRoom r) {
    final sel = _roomId == r.id;
    return ChoiceChip(
      selected: sel,
      onSelected: (_) => setState(() => _roomId = sel ? null : r.id),
      label: Text('${r.roomNumber}${r.floor.isNotEmpty ? ' · F${r.floor}' : ''}'),
      labelStyle: TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: sel ? Colors.white : GsColors.ink),
      selectedColor: GsColors.brand,
      backgroundColor: GsColors.paper2,
      shape: StadiumBorder(side: BorderSide(color: sel ? GsColors.brand : GsColors.line)),
    );
  }

  Future<void> _submit(ResvDetail d) async {
    setState(() => _busy = true);
    try {
      final res = await ref.read(frontDeskActionsProvider)
          .checkIn(d.invoiceId, physicalRoomId: _roomId, guestName: d.guestName);
      if (!mounted) return;
      Navigator.of(context).pop(true);
      _toast(context, res.message, good: res.ok);
      // Offer a check-in slip on a Sunmi printer (no-op elsewhere).
      final room = _roomId == null ? d.roomNumber : null;
      await ReceiptPrinter.instance.printCheckInSlip(
        hotelName: d.hotelName, invoiceId: d.invoiceId, guestName: d.guestName,
        checkin: d.checkin, checkout: d.checkout, roomNumber: room,
      );
    } on ApiException catch (e) {
      if (mounted) { setState(() => _busy = false); _toast(context, e.message, good: false); }
    }
  }
}

// ============================================================================
// PAYMENT sheet — amount (defaults to outstanding) + tender, then post.
// ============================================================================
Future<bool?> showPaymentSheet(BuildContext context, WidgetRef ref, ResvDetail d) {
  return showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    backgroundColor: GsColors.paper,
    shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(20))),
    builder: (ctx) => Padding(
      padding: EdgeInsets.only(bottom: MediaQuery.of(ctx).viewInsets.bottom),
      child: _PaymentSheet(detail: d),
    ),
  );
}

class _PaymentSheet extends ConsumerStatefulWidget {
  final ResvDetail detail;
  const _PaymentSheet({required this.detail});
  @override
  ConsumerState<_PaymentSheet> createState() => _PaymentSheetState();
}

class _PaymentSheetState extends ConsumerState<_PaymentSheet> {
  late final TextEditingController _amount;
  String _tender = 'cash';
  bool _busy = false;

  static const _tenders = [
    ('cash', 'Cash', Icons.payments_outlined),
    ('card', 'Card', Icons.credit_card),
    ('transfer', 'Transfer', Icons.account_balance_outlined),
    ('pos', 'POS', Icons.point_of_sale_outlined),
  ];

  @override
  void initState() {
    super.initState();
    final due = widget.detail.folioBalance > 0 ? widget.detail.folioBalance : widget.detail.amount;
    _amount = TextEditingController(text: due <= 0 ? '' : (due == due.roundToDouble() ? due.toStringAsFixed(0) : due.toStringAsFixed(2)));
  }

  @override
  void dispose() {
    _amount.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final d = widget.detail;
    return _SheetScaffold(
      title: 'Take payment',
      subtitle: '${d.guestName} · balance ${fmtMoney(d.folioBalance, d.currency)}',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          TextField(
            controller: _amount,
            keyboardType: const TextInputType.numberWithOptions(decimal: true),
            style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800, color: GsColors.ink),
            decoration: InputDecoration(
              prefixText: d.currency.isEmpty ? '' : '${d.currency} ',
              prefixStyle: const TextStyle(fontSize: 18, color: GsColors.ink3, fontWeight: FontWeight.w600),
              labelText: 'Amount',
            ),
          ),
          const SizedBox(height: 16),
          const Text('Tender', style: TextStyle(fontSize: 13.5, fontWeight: FontWeight.w700, color: GsColors.ink2)),
          const SizedBox(height: 8),
          Wrap(
            spacing: 8, runSpacing: 8,
            children: _tenders.map((t) {
              final sel = _tender == t.$1;
              return ChoiceChip(
                selected: sel,
                onSelected: (_) => setState(() => _tender = t.$1),
                avatar: Icon(t.$3, size: 17, color: sel ? Colors.white : GsColors.ink3),
                label: Text(t.$2),
                labelStyle: TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: sel ? Colors.white : GsColors.ink),
                selectedColor: GsColors.brand,
                backgroundColor: GsColors.paper2,
                shape: StadiumBorder(side: BorderSide(color: sel ? GsColors.brand : GsColors.line)),
              );
            }).toList(),
          ),
          const SizedBox(height: 20),
          _PrimaryButton(label: 'Record payment', busy: _busy, onTap: () => _submit(d)),
        ],
      ),
    );
  }

  Future<void> _submit(ResvDetail d) async {
    final amt = double.tryParse(_amount.text.trim());
    if (amt == null || amt <= 0) {
      _toast(context, 'Enter a valid amount.', good: false);
      return;
    }
    setState(() => _busy = true);
    try {
      final res = await ref.read(frontDeskActionsProvider)
          .takePayment(d.invoiceId, amount: amt, tender: _tender, guestName: d.guestName);
      if (!mounted) return;
      Navigator.of(context).pop(true);
      _toast(context, res.message, good: res.ok);
      await ReceiptPrinter.instance.printPaymentReceipt(
        hotelName: d.hotelName, invoiceId: d.invoiceId, guestName: d.guestName,
        amountPaid: amt, tender: _tender, currency: d.currency, balance: res.balance, roomNumber: d.roomNumber,
      );
    } on ApiException catch (e) {
      if (mounted) { setState(() => _busy = false); _toast(context, e.message, good: false); }
    }
  }
}

// ============================================================================
// CHECK-OUT — a confirm dialog; finalizes folio → prints a folio summary.
// ============================================================================
Future<bool> confirmAndCheckOut(BuildContext context, WidgetRef ref, ResvDetail d) async {
  final go = await showDialog<bool>(
    context: context,
    builder: (_) => AlertDialog(
      title: const Text('Check out?'),
      content: Text(d.folioBalance > 0
          ? 'This guest still owes ${fmtMoney(d.folioBalance, d.currency)}. Checking out will close the folio with that balance outstanding.'
          : 'Finalize ${d.guestName}’s folio and release the room.'),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Cancel')),
        FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Check out')),
      ],
    ),
  );
  if (go != true) return false;
  try {
    final res = await ref.read(frontDeskActionsProvider).checkOut(d.invoiceId, guestName: d.guestName);
    if (context.mounted) _toast(context, res.message, good: res.ok);
    await ReceiptPrinter.instance.printCheckOutSlip(
      hotelName: d.hotelName, invoiceId: d.invoiceId, guestName: d.guestName, detail: d,
    );
    return res.ok;
  } on ApiException catch (e) {
    if (context.mounted) _toast(context, e.message, good: false);
    return false;
  }
}

// ============================================================================
// Shared sheet chrome + primary button.
// ============================================================================
class _SheetScaffold extends StatelessWidget {
  final String title, subtitle;
  final Widget child;
  const _SheetScaffold({required this.title, required this.subtitle, required this.child});
  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.fromLTRB(20, 14, 20, 24),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Center(
              child: Container(width: 40, height: 4, margin: const EdgeInsets.only(bottom: 16),
                  decoration: BoxDecoration(color: GsColors.line, borderRadius: BorderRadius.circular(2))),
            ),
            Text(title, style: const TextStyle(fontSize: 19, fontWeight: FontWeight.w800, color: GsColors.ink)),
            const SizedBox(height: 2),
            Text(subtitle, style: const TextStyle(fontSize: 13.5, color: GsColors.ink3)),
            const SizedBox(height: 18),
            child,
          ],
        ),
      );
}

class _PrimaryButton extends StatelessWidget {
  final String label;
  final bool busy;
  final VoidCallback onTap;
  const _PrimaryButton({required this.label, required this.busy, required this.onTap});
  @override
  Widget build(BuildContext context) => SizedBox(
        width: double.infinity,
        height: 50,
        child: FilledButton(
          onPressed: busy ? null : onTap,
          style: FilledButton.styleFrom(backgroundColor: GsColors.brand),
          child: busy
              ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.5, color: Colors.white))
              : Text(label, style: const TextStyle(fontSize: 15.5, fontWeight: FontWeight.w700)),
        ),
      );
}
