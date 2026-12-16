import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../core/theme.dart';
import '../data/models.dart';
import '../state/providers.dart';
import 'housekeeping_sheets.dart';

/// The tape chart / room board: every physical room as a tile, grouped by floor,
/// colour-coded by state (occupied / reserved / vacant) with a housekeeping dot.
/// Tapping a room opens its housekeeping sheet — change status (clean/dirty/
/// inspected/OOO, only the legal transitions), open its reservation, or move an
/// in-house guest. The status machine is enforced server-side.
class TapeChartScreen extends ConsumerWidget {
  final int stayId;
  final String hotelName;
  const TapeChartScreen({super.key, required this.stayId, required this.hotelName});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (ref.read(activeStayProvider) != stayId) {
        ref.read(activeStayProvider.notifier).state = stayId;
      }
    });
    final board = ref.watch(roomBoardProvider);

    return Scaffold(
      appBar: AppBar(
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            const Text('Room board'),
            Text(hotelName,
                maxLines: 1, overflow: TextOverflow.ellipsis,
                style: const TextStyle(fontSize: 12, color: GsColors.ink3, fontWeight: FontWeight.w400)),
          ],
        ),
      ),
      body: RefreshIndicator(
        onRefresh: () async {
          ref.invalidate(roomBoardProvider);
          await ref.read(roomBoardProvider.future);
        },
        child: board.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (e, _) => _error(context, ref, e.toString()),
          data: (b) {
            if (b.rooms.isEmpty) return _empty();
            final floors = b.byFloor();
            return ListView(
              padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
              children: [
                _legend(b.tally),
                const SizedBox(height: 16),
                for (final entry in floors.entries) ...[
                  _floorHeader(entry.key, entry.value.length),
                  const SizedBox(height: 8),
                  _grid(context, ref, entry.value),
                  const SizedBox(height: 18),
                ],
              ],
            );
          },
        ),
      ),
    );
  }

  Widget _legend(Map<String, int> t) => Container(
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          color: GsColors.paper, borderRadius: BorderRadius.circular(12),
          border: Border.all(color: GsColors.line),
        ),
        child: Wrap(
          spacing: 14, runSpacing: 8,
          children: [
            _legendDot(_stateColor('occupied'), 'Occupied', t['occupied'] ?? 0),
            _legendDot(_stateColor('reserved'), 'Reserved', t['reserved'] ?? 0),
            _legendDot(_stateColor('vacant'), 'Vacant', (t['total'] ?? 0) - (t['occupied'] ?? 0) - (t['reserved'] ?? 0)),
            _legendDot(GsColors.warn, 'Dirty', t['dirty'] ?? 0),
            _legendDot(GsColors.crit, 'Out of order', t['out_of_order'] ?? 0),
          ],
        ),
      );

  Widget _legendDot(Color c, String label, int n) => Row(mainAxisSize: MainAxisSize.min, children: [
        Container(width: 10, height: 10, decoration: BoxDecoration(color: c, shape: BoxShape.circle)),
        const SizedBox(width: 5),
        Text('$label ($n)', style: const TextStyle(fontSize: 12, color: GsColors.ink2, fontWeight: FontWeight.w600)),
      ]);

  Widget _floorHeader(String floor, int n) => Row(children: [
        const Icon(Icons.layers_outlined, size: 17, color: GsColors.ink3),
        const SizedBox(width: 7),
        Text(floor, style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w800, color: GsColors.ink)),
        const SizedBox(width: 6),
        Text('· $n', style: const TextStyle(fontSize: 13, color: GsColors.ink3)),
      ]);

  Widget _grid(BuildContext context, WidgetRef ref, List<RoomTile> rooms) => GridView.count(
        crossAxisCount: 3,
        shrinkWrap: true,
        physics: const NeverScrollableScrollPhysics(),
        mainAxisSpacing: 10,
        crossAxisSpacing: 10,
        childAspectRatio: 1.35,
        children: rooms.map((r) => _tile(context, ref, r)).toList(),
      );

  Widget _tile(BuildContext context, WidgetRef ref, RoomTile r) {
    final c = _stateColor(r.state);
    final occupied = r.state == 'occupied';
    final reserved = r.state == 'reserved';
    final who = occupied ? r.occupantName : (reserved ? r.reservedName : '');
    // Every tile is tappable now — opens the housekeeping sheet (status / move /
    // view reservation), which adapts to whether the room is occupied.
    return InkWell(
      borderRadius: BorderRadius.circular(12),
      onTap: () => showRoomSheet(context, ref, stayId, r),
      child: Container(
        padding: const EdgeInsets.all(10),
        decoration: BoxDecoration(
          color: c.withValues(alpha: 0.10),
          borderRadius: BorderRadius.circular(12),
          border: Border.all(color: c.withValues(alpha: 0.55)),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(children: [
              Expanded(
                child: Text(r.roomNumber,
                    maxLines: 1, overflow: TextOverflow.ellipsis,
                    style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w800, color: GsColors.ink)),
              ),
              _hkDot(r.hkStatus),
            ]),
            const SizedBox(height: 2),
            Text(r.roomType.isEmpty ? '—' : r.roomType,
                maxLines: 1, overflow: TextOverflow.ellipsis,
                style: const TextStyle(fontSize: 11, color: GsColors.ink3)),
            const Spacer(),
            Text(occupied ? 'In-house' : (reserved ? 'Reserved' : 'Vacant'),
                style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w700, color: c)),
            if (who.isNotEmpty)
              Text(who, maxLines: 1, overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontSize: 11, color: GsColors.ink2)),
          ],
        ),
      ),
    );
  }

  Widget _hkDot(String hk) {
    final c = hk == 'dirty'
        ? GsColors.warn
        : hk == 'out_of_order'
            ? GsColors.crit
            : hk == 'inspected'
                ? GsColors.brand
                : GsColors.ok; // clean
    return Container(width: 9, height: 9, decoration: BoxDecoration(color: c, shape: BoxShape.circle));
  }

  Color _stateColor(String state) {
    switch (state) {
      case 'occupied': return GsColors.brand;
      case 'reserved': return const Color(0xFF7c3aed);
      default: return GsColors.ink3; // vacant
    }
  }

  Widget _empty() => ListView(children: const [
        SizedBox(height: 90),
        Icon(Icons.meeting_room_outlined, size: 46, color: GsColors.ink3),
        SizedBox(height: 12),
        Center(child: Text('No rooms configured for this property.',
            style: TextStyle(fontSize: 14, color: GsColors.ink3))),
      ]);

  Widget _error(BuildContext context, WidgetRef ref, String msg) => ListView(children: [
        const SizedBox(height: 80),
        const Icon(Icons.wifi_off, size: 44, color: GsColors.ink3),
        const SizedBox(height: 12),
        Padding(padding: const EdgeInsets.symmetric(horizontal: 30),
            child: Text(msg, textAlign: TextAlign.center, style: const TextStyle(fontSize: 14, color: GsColors.ink2))),
        const SizedBox(height: 14),
        Center(child: OutlinedButton(onPressed: () => ref.invalidate(roomBoardProvider), child: const Text('Try again'))),
      ]);
}
