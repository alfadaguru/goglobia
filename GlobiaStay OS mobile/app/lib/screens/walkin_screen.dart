import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../data/models.dart';
import '../data/supplier_repository.dart';
import '../state/providers.dart';
import '../core/theme.dart';
import 'id_scan_screen.dart';
import 'reservation_detail_screen.dart';
import 'widgets.dart';

/// Create a walk-in: pick room + rate + physical room, dates, guest (optionally
/// prefilled from an ID scan), then Reserve / Reserve & check in / Hold. All
/// pricing, tax and settlement are computed server-side by the booking engine.
class WalkInScreen extends ConsumerStatefulWidget {
  final int stayId;
  final String hotelName;
  const WalkInScreen({super.key, required this.stayId, required this.hotelName});
  @override
  ConsumerState<WalkInScreen> createState() => _WalkInScreenState();
}

class _WalkInScreenState extends ConsumerState<WalkInScreen> {
  final _form = GlobalKey<FormState>();
  final _first = TextEditingController();
  final _last = TextEditingController();
  final _phone = TextEditingController();
  final _email = TextEditingController();

  SellableRoom? _room;
  RateOption? _rate;
  int? _physicalRoomId;
  DateTime _checkin = DateTime.now();
  DateTime _checkout = DateTime.now().add(const Duration(days: 1));
  int _adults = 1;
  int _children = 0;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      ref.read(activeStayProvider.notifier).state = widget.stayId;
    });
  }

  @override
  void dispose() {
    _first.dispose(); _last.dispose(); _phone.dispose(); _email.dispose();
    super.dispose();
  }

  int get _nights => _checkout.difference(_checkin).inDays.clamp(1, 365);
  double get _estimate => (_rate?.price ?? 0) * _nights;

  @override
  Widget build(BuildContext context) {
    final rooms = ref.watch(sellableRoomsProvider);
    return Scaffold(
      appBar: AppBar(
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            const Text('New walk-in'),
            Text(widget.hotelName,
                maxLines: 1, overflow: TextOverflow.ellipsis,
                style: const TextStyle(fontSize: 12, color: GsColors.ink3, fontWeight: FontWeight.w400)),
          ],
        ),
      ),
      body: rooms.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (e, _) => _err(e.toString()),
        data: (list) => Form(
          key: _form,
          child: ListView(
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 120),
            children: [
              _label('Room & rate'),
              _roomDropdown(list),
              if (_room != null) ...[const SizedBox(height: 10), _rateDropdown()],
              if (_room != null && _rate != null) ...[const SizedBox(height: 10), _physicalRoomPicker()],
              const SizedBox(height: 18),
              _label('Dates'),
              Row(children: [
                Expanded(child: _dateField('Check-in', _checkin, (d) => setState(() {
                  _checkin = d;
                  if (!_checkout.isAfter(_checkin)) _checkout = _checkin.add(const Duration(days: 1));
                }))),
                const SizedBox(width: 10),
                Expanded(child: _dateField('Check-out', _checkout, (d) => setState(() => _checkout = d))),
              ]),
              const SizedBox(height: 18),
              Row(children: [
                Expanded(child: _counter('Adults', _adults, 1, (v) => setState(() => _adults = v))),
                const SizedBox(width: 10),
                Expanded(child: _counter('Children', _children, 0, (v) => setState(() => _children = v))),
              ]),
              const SizedBox(height: 18),
              Row(children: [
                _label('Guest'),
                const Spacer(),
                TextButton.icon(
                  onPressed: _scanId,
                  icon: const Icon(Icons.document_scanner_outlined, size: 18),
                  label: const Text('Scan ID'),
                ),
              ]),
              Row(children: [
                Expanded(child: _text(_first, 'First name', validator: _req)),
                const SizedBox(width: 10),
                Expanded(child: _text(_last, 'Last name')),
              ]),
              const SizedBox(height: 10),
              _text(_phone, 'Phone', keyboard: TextInputType.phone, validator: _req),
              const SizedBox(height: 10),
              _text(_email, 'Email (optional)', keyboard: TextInputType.emailAddress),
            ],
          ),
        ),
      ),
      bottomNavigationBar: rooms.maybeWhen(
        data: (_) => _bottomBar(),
        orElse: () => null,
      ),
    );
  }

  // ---- fields ----

  Widget _roomDropdown(List<SellableRoom> list) => DropdownButtonFormField<SellableRoom>(
        initialValue: _room,
        isExpanded: true,
        decoration: const InputDecoration(labelText: 'Room'),
        items: list.map((r) => DropdownMenuItem(
              value: r,
              child: Text('${r.roomName.isEmpty ? r.roomType : r.roomName} · ${r.roomType}',
                  maxLines: 1, overflow: TextOverflow.ellipsis),
            )).toList(),
        validator: (v) => v == null ? 'Pick a room' : null,
        onChanged: (r) => setState(() {
          _room = r;
          _rate = (r != null && r.options.isNotEmpty) ? r.options.first : null;
          _physicalRoomId = null;
        }),
      );

  Widget _rateDropdown() => DropdownButtonFormField<RateOption>(
        initialValue: _rate,
        isExpanded: true,
        decoration: const InputDecoration(labelText: 'Rate'),
        items: _room!.options.map((o) => DropdownMenuItem(
              value: o,
              child: Text('${o.name} — ${fmtMoney(o.price, '')}${o.board.isNotEmpty ? ' · ${o.board}' : ''}',
                  maxLines: 1, overflow: TextOverflow.ellipsis),
            )).toList(),
        validator: (v) => v == null ? 'Pick a rate' : null,
        onChanged: (o) => setState(() => _rate = o),
      );

  Widget _physicalRoomPicker() {
    final asyncRooms = ref.watch(walkinRoomsProvider((widget.stayId, _room!.roomId)));
    return asyncRooms.when(
      loading: () => const Padding(padding: EdgeInsets.all(8), child: LinearProgressIndicator()),
      error: (e, _) => Text('Rooms: $e', style: const TextStyle(fontSize: 12.5, color: GsColors.crit)),
      data: (rooms) {
        if (rooms.isEmpty) {
          return const Text('No rooms of this type are ready right now.',
              style: TextStyle(fontSize: 12.5, color: GsColors.warn));
        }
        return Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const SizedBox(height: 4),
            const Text('Room number (required)', style: TextStyle(fontSize: 12.5, color: GsColors.ink3)),
            const SizedBox(height: 6),
            Wrap(
              spacing: 8, runSpacing: 8,
              children: rooms.map((r) {
                final sel = _physicalRoomId == r.id;
                return ChoiceChip(
                  selected: sel,
                  onSelected: (_) => setState(() => _physicalRoomId = sel ? null : r.id),
                  label: Text('${r.roomNumber}${r.floor.isNotEmpty ? ' · F${r.floor}' : ''}'),
                  labelStyle: TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: sel ? Colors.white : GsColors.ink),
                  selectedColor: GsColors.brand,
                  backgroundColor: GsColors.paper2,
                  shape: StadiumBorder(side: BorderSide(color: sel ? GsColors.brand : GsColors.line)),
                );
              }).toList(),
            ),
          ],
        );
      },
    );
  }

  Widget _dateField(String label, DateTime value, ValueChanged<DateTime> onPick) => InkWell(
        borderRadius: BorderRadius.circular(12),
        onTap: () async {
          final picked = await showDatePicker(
            context: context,
            initialDate: value,
            firstDate: DateTime.now().subtract(const Duration(days: 1)),
            lastDate: DateTime.now().add(const Duration(days: 365)),
          );
          if (picked != null) onPick(picked);
        },
        child: InputDecorator(
          decoration: InputDecoration(labelText: label),
          child: Text(fmtDate(value.toIso8601String()), style: const TextStyle(fontSize: 15, color: GsColors.ink)),
        ),
      );

  Widget _counter(String label, int value, int min, ValueChanged<int> onChange) => InputDecorator(
        decoration: InputDecoration(labelText: label, contentPadding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6)),
        child: Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
          IconButton(icon: const Icon(Icons.remove_circle_outline), onPressed: value > min ? () => onChange(value - 1) : null),
          Text('$value', style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700, color: GsColors.ink)),
          IconButton(icon: const Icon(Icons.add_circle_outline), onPressed: () => onChange(value + 1)),
        ]),
      );

  Widget _text(TextEditingController c, String label, {TextInputType? keyboard, String? Function(String?)? validator}) =>
      TextFormField(controller: c, keyboardType: keyboard, validator: validator,
          decoration: InputDecoration(labelText: label));

  Widget _label(String t) => Padding(
        padding: const EdgeInsets.only(bottom: 8),
        child: Text(t, style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w800, color: GsColors.ink)),
      );

  String? _req(String? v) => (v == null || v.trim().isEmpty) ? 'Required' : null;

  Widget _bottomBar() => SafeArea(
        minimum: const EdgeInsets.fromLTRB(16, 8, 16, 12),
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          if (_rate != null)
            Padding(
              padding: const EdgeInsets.only(bottom: 8),
              child: Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
                Text('$_nights night${_nights == 1 ? '' : 's'} · est.',
                    style: const TextStyle(fontSize: 13, color: GsColors.ink3)),
                Text(fmtMoney(_estimate, ''),
                    style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w800, color: GsColors.ink)),
              ]),
            ),
          Row(children: [
            Expanded(
              child: OutlinedButton(
                onPressed: _busy ? null : () => _submit('hold'),
                style: OutlinedButton.styleFrom(
                    foregroundColor: GsColors.brand700, side: const BorderSide(color: GsColors.brand),
                    minimumSize: const Size.fromHeight(50)),
                child: const Text('Hold'),
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              flex: 2,
              child: FilledButton(
                onPressed: _busy ? null : () => _submit('reserve_checkin'),
                style: FilledButton.styleFrom(backgroundColor: GsColors.brand, minimumSize: const Size.fromHeight(50)),
                child: _busy
                    ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.5, color: Colors.white))
                    : const Text('Reserve & check in', style: TextStyle(fontSize: 15, fontWeight: FontWeight.w700)),
              ),
            ),
          ]),
        ]),
      );

  // ---- actions ----

  Future<void> _scanId() async {
    final scanned = await Navigator.of(context).push<ScannedId>(
        MaterialPageRoute(builder: (_) => const IdScanScreen()));
    if (scanned == null || scanned.isEmpty || !mounted) return;
    setState(() {
      if (scanned.firstName.isNotEmpty) _first.text = scanned.firstName;
      if (scanned.lastName.isNotEmpty) _last.text = scanned.lastName;
    });
    ScaffoldMessenger.of(context).showSnackBar(const SnackBar(
      content: Text('Guest details filled from ID.'), behavior: SnackBarBehavior.floating));
  }

  Future<void> _submit(String action) async {
    if (!(_form.currentState?.validate() ?? false)) return;
    if (action != 'hold' && _physicalRoomId == null) {
      _snack('Pick a room number — every walk-in must be assigned a room.', good: false);
      return;
    }
    setState(() => _busy = true);
    final body = <String, dynamic>{
      'stay_id': widget.stayId,
      'room_id': _room!.roomId,
      'option_id': _rate!.id,
      if (_physicalRoomId != null) 'physical_room_id': _physicalRoomId,
      'checkin': _ymd(_checkin),
      'checkout': _ymd(_checkout),
      'first_name': _first.text.trim(),
      'last_name': _last.text.trim(),
      'phone': _phone.text.trim(),
      'email': _email.text.trim(),
      'adults': _adults,
      'children': _children,
      'submit_action': action,
      if (action == 'reserve_checkin') ...{'tender': 'cash', 'pay_type': 'full'},
    };
    try {
      final data = await ref.read(frontDeskActionsProvider).createWalkIn(body);
      if (!mounted) return;
      final inv = '${data['invoice_id'] ?? ''}';
      _snack('${data['message'] ?? 'Reservation created.'}', good: true);
      // Replace this screen with the new booking's detail.
      Navigator.of(context).pushReplacement(
          MaterialPageRoute(builder: (_) => ReservationDetailScreen(invoiceId: inv)));
    } on ApiException catch (e) {
      if (mounted) { setState(() => _busy = false); _snack(e.message, good: false); }
    }
  }

  void _snack(String msg, {required bool good}) {
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(
      content: Text(msg), behavior: SnackBarBehavior.floating,
      backgroundColor: good ? GsColors.ok : GsColors.crit));
  }

  String _ymd(DateTime d) =>
      '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

  Widget _err(String msg) => Center(
        child: Padding(
          padding: const EdgeInsets.all(30),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            const Icon(Icons.wifi_off, size: 44, color: GsColors.ink3),
            const SizedBox(height: 12),
            Text(msg, textAlign: TextAlign.center, style: const TextStyle(fontSize: 14, color: GsColors.ink2)),
          ]),
        ),
      );
}
