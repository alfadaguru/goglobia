import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../core/theme.dart';
import '../data/models.dart';
import '../state/providers.dart';
import 'widgets.dart';
import 'reservation_detail_screen.dart';
import 'reservations_screen.dart';
import 'walkin_screen.dart';
import 'tape_chart_screen.dart';
import 'hk_tasks_screen.dart';
import 'pos_screen.dart';
import 'pricing_screens.dart';
import 'groups_reviews_screens.dart';
import 'guest_experience_screens.dart';
import 'loyalty_services_screens.dart';

/// Phase 2 — the front-desk "run the day" board: today's KPIs + arrivals /
/// departures / in-house. Opened from a property; reads only in this phase.
class FrontDeskScreen extends ConsumerWidget {
  final int stayId;
  final String hotelName;
  const FrontDeskScreen({super.key, required this.stayId, required this.hotelName});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    // Pin the active property so the overview/reservations providers scope to it.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (ref.read(activeStayProvider) != stayId) {
        ref.read(activeStayProvider.notifier).state = stayId;
      }
    });
    // When connectivity returns, drain the offline write outbox automatically.
    ref.listen(connectivityProvider, (prev, next) {
      final wasOffline = prev?.value == false;
      final nowOnline = next.value == true;
      if (wasOffline && nowOnline) {
        drainOutbox(ref).then((n) {
          if (n > 0 && context.mounted) {
            ScaffoldMessenger.of(context).showSnackBar(SnackBar(
              content: Text('Back online — synced $n queued ${n == 1 ? 'action' : 'actions'}.'),
              behavior: SnackBarBehavior.floating, backgroundColor: GsColors.ok));
          }
        });
      }
    });
    final overview = ref.watch(overviewProvider);
    final online = ref.watch(isOnlineProvider);
    final pending = ref.watch(pendingWritesProvider).value ?? 0;

    return Scaffold(
      appBar: AppBar(
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            const Text('Front desk'),
            Text(hotelName,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(fontSize: 12, color: GsColors.ink3, fontWeight: FontWeight.w400)),
          ],
        ),
        actions: [
          if (pending > 0)
            _SyncBadge(count: pending, onTap: () => drainOutbox(ref)),
          IconButton(
            tooltip: 'Room board',
            icon: const Icon(Icons.grid_view_outlined, size: 22),
            onPressed: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => TapeChartScreen(stayId: stayId, hotelName: hotelName))),
          ),
          IconButton(
            tooltip: 'All reservations',
            icon: const Icon(Icons.receipt_long_outlined, size: 22),
            onPressed: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => ReservationsScreen(stayId: stayId, hotelName: hotelName))),
          ),
          PopupMenuButton<String>(
            tooltip: 'More',
            icon: const Icon(Icons.more_vert, size: 22),
            onSelected: (v) {
              final nav = Navigator.of(context);
              MaterialPageRoute route;
              switch (v) {
                case 'hk': route = MaterialPageRoute(builder: (_) => HkTasksScreen(stayId: stayId, hotelName: hotelName)); break;
                case 'pos': route = MaterialPageRoute(builder: (_) => PosScreen(stayId: stayId, hotelName: hotelName)); break;
                case 'calendar': route = MaterialPageRoute(builder: (_) => CalendarScreen(stayId: stayId, hotelName: hotelName)); break;
                case 'rates': route = MaterialPageRoute(builder: (_) => RateRulesScreen(stayId: stayId, hotelName: hotelName)); break;
                case 'rms': route = MaterialPageRoute(builder: (_) => RmsScreen(stayId: stayId, hotelName: hotelName)); break;
                case 'channel': route = MaterialPageRoute(builder: (_) => ChannelScreen(stayId: stayId, hotelName: hotelName)); break;
                case 'groups': route = MaterialPageRoute(builder: (_) => GroupsScreen(stayId: stayId, hotelName: hotelName)); break;
                case 'reviews': route = MaterialPageRoute(builder: (_) => ReviewsScreen(hotelName: hotelName)); break;
                case 'tickets': route = MaterialPageRoute(builder: (_) => ServiceTicketsScreen(stayId: stayId, hotelName: hotelName)); break;
                case 'guests': route = MaterialPageRoute(builder: (_) => GuestsCrmScreen(hotelName: hotelName)); break;
                case 'comms': route = MaterialPageRoute(builder: (_) => CommsScreen(stayId: stayId, hotelName: hotelName)); break;
                case 'loyalty': route = MaterialPageRoute(builder: (_) => LoyaltyScreen(hotelName: hotelName)); break;
                case 'services': route = MaterialPageRoute(builder: (_) => ServicesResourcesScreen(stayId: stayId, hotelName: hotelName)); break;
                default: return;
              }
              nav.push(route);
            },
            itemBuilder: (_) => const [
              PopupMenuItem(value: 'hk', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.cleaning_services_outlined, size: 20), title: Text('Housekeeping tasks'))),
              PopupMenuItem(value: 'pos', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.restaurant_outlined, size: 20), title: Text('Restaurants & POS'))),
              PopupMenuDivider(),
              PopupMenuItem(value: 'calendar', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.calendar_month_outlined, size: 20), title: Text('Calendar & availability'))),
              PopupMenuItem(value: 'rates', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.tune, size: 20), title: Text('Rate rules'))),
              PopupMenuItem(value: 'rms', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.insights_outlined, size: 20), title: Text('Revenue (RMS)'))),
              PopupMenuItem(value: 'channel', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.hub_outlined, size: 20), title: Text('Channel manager'))),
              PopupMenuDivider(),
              PopupMenuItem(value: 'groups', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.groups_outlined, size: 20), title: Text('Group bookings'))),
              PopupMenuItem(value: 'reviews', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.star_outline, size: 20), title: Text('Reviews'))),
              PopupMenuDivider(),
              PopupMenuItem(value: 'tickets', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.support_agent_outlined, size: 20), title: Text('Service tickets'))),
              PopupMenuItem(value: 'guests', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.people_outline, size: 20), title: Text('Guests'))),
              PopupMenuItem(value: 'comms', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.forum_outlined, size: 20), title: Text('Guest messages'))),
              PopupMenuItem(value: 'loyalty', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.workspace_premium_outlined, size: 20), title: Text('Loyalty'))),
              PopupMenuItem(value: 'services', child: ListTile(contentPadding: EdgeInsets.zero, dense: true,
                  leading: Icon(Icons.spa_outlined, size: 20), title: Text('Services & resources'))),
            ],
          ),
        ],
      ),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => Navigator.of(context).push(MaterialPageRoute(
            builder: (_) => WalkInScreen(stayId: stayId, hotelName: hotelName))),
        backgroundColor: GsColors.brand,
        foregroundColor: Colors.white,
        icon: const Icon(Icons.person_add_alt_1),
        label: const Text('Walk-in'),
      ),
      body: Column(children: [
        if (!online || pending > 0) _offlineBanner(online, pending),
        Expanded(
          child: RefreshIndicator(
        onRefresh: () async {
          ref.invalidate(overviewProvider);
          await ref.read(overviewProvider.future);
        },
        child: overview.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (e, _) => _error(context, ref, e.toString()),
          data: (o) => ListView(
            padding: const EdgeInsets.all(16),
            children: [
              _kpiGrid(o),
              const SizedBox(height: 20),
              _sectionHeader(context, stayId, hotelName, 'Arrivals', o.arrivals, Icons.login),
              ..._list(context, o.arrivalsList, emptyLabel: 'No arrivals due today.'),
              const SizedBox(height: 16),
              _sectionHeader(context, stayId, hotelName, 'Departures', o.departures, Icons.logout),
              ..._list(context, o.departuresList, emptyLabel: 'No departures today.'),
              const SizedBox(height: 16),
              _sectionHeader(context, stayId, hotelName, 'In-house', o.inHouse, Icons.hotel),
              ..._list(context, o.inHouseList, emptyLabel: 'No guests in-house tonight.'),
            ],
          ),
        ),
          ),
        ),
      ]),
    );
  }

  Widget _offlineBanner(bool online, int pending) {
    final offline = !online;
    final bg = offline ? const Color(0xFFfff7ed) : GsColors.brandWash;
    final fg = offline ? const Color(0xFF9a3412) : GsColors.brand700;
    final text = offline
        ? (pending > 0
            ? 'Offline — $pending ${pending == 1 ? 'action' : 'actions'} queued, will sync when back online.'
            : 'Offline — showing the last loaded data.')
        : '$pending ${pending == 1 ? 'action' : 'actions'} waiting to sync…';
    return Container(
      width: double.infinity,
      color: bg,
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
      child: Row(children: [
        Icon(offline ? Icons.cloud_off_outlined : Icons.sync, size: 16, color: fg),
        const SizedBox(width: 8),
        Expanded(child: Text(text, style: TextStyle(fontSize: 12.5, fontWeight: FontWeight.w600, color: fg))),
      ]),
    );
  }

  Widget _kpiGrid(FrontDeskOverview o) {
    final tiles = [
      _Kpi('Arrivals', '${o.arrivals}', Icons.login, GsColors.brand),
      _Kpi('Departures', '${o.departures}', Icons.logout, const Color(0xFF7c3aed)),
      _Kpi('In-house', '${o.inHouse}', Icons.hotel, GsColors.ok),
      _Kpi('Occupancy', '${o.occupancyPct}%', Icons.donut_large, GsColors.warn),
    ];
    return Column(children: [
      GridView.count(
        crossAxisCount: 2,
        shrinkWrap: true,
        physics: const NeverScrollableScrollPhysics(),
        mainAxisSpacing: 12,
        crossAxisSpacing: 12,
        childAspectRatio: 1.9,
        children: tiles.map((t) => _kpiTile(t)).toList(),
      ),
      const SizedBox(height: 10),
      Align(
        alignment: Alignment.centerLeft,
        child: Text('${o.available} of ${o.sellable} rooms available · ${o.held} held',
            style: const TextStyle(fontSize: 12.5, color: GsColors.ink3)),
      ),
    ]);
  }

  Widget _kpiTile(_Kpi t) => Container(
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(
          color: GsColors.paper,
          borderRadius: BorderRadius.circular(14),
          border: Border.all(color: GsColors.line),
        ),
        child: Row(children: [
          Container(
            width: 38, height: 38,
            decoration: BoxDecoration(color: t.color.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(10)),
            child: Icon(t.icon, color: t.color, size: 20),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                Text(t.value, style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800, color: GsColors.ink)),
                Text(t.label, style: const TextStyle(fontSize: 12, color: GsColors.ink3)),
              ],
            ),
          ),
        ]),
      );

  Widget _sectionHeader(BuildContext context, int stayId, String name, String title, int n, IconData icon) => Padding(
        padding: const EdgeInsets.fromLTRB(2, 2, 2, 8),
        child: Row(children: [
          Icon(icon, size: 18, color: GsColors.ink3),
          const SizedBox(width: 8),
          Text(title, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w800, color: GsColors.ink)),
          const SizedBox(width: 6),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 7, vertical: 1),
            decoration: BoxDecoration(color: GsColors.brandWash, borderRadius: BorderRadius.circular(999)),
            child: Text('$n', style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w700, color: GsColors.brand700)),
          ),
        ]),
      );

  List<Widget> _list(BuildContext context, List<ResvSummary> items, {required String emptyLabel}) {
    if (items.isEmpty) {
      return [
        Padding(
          padding: const EdgeInsets.only(left: 2, bottom: 4),
          child: Text(emptyLabel, style: const TextStyle(fontSize: 13.5, color: GsColors.ink3)),
        ),
      ];
    }
    return items.map((r) => _resvRow(context, r)).toList();
  }

  Widget _resvRow(BuildContext context, ResvSummary r) => Card(
        margin: const EdgeInsets.only(bottom: 8),
        child: InkWell(
          borderRadius: BorderRadius.circular(14),
          onTap: () => Navigator.of(context).push(
              MaterialPageRoute(builder: (_) => ReservationDetailScreen(invoiceId: r.invoiceId))),
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Row(children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(r.guestName,
                        maxLines: 1, overflow: TextOverflow.ellipsis,
                        style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700, color: GsColors.ink)),
                    const SizedBox(height: 2),
                    Text('${fmtDate(r.checkin)} → ${fmtDate(r.checkout)} · ${r.adults}+${r.children} · ${fmtMoney(r.amount, r.currency)}',
                        style: const TextStyle(fontSize: 12.5, color: GsColors.ink3)),
                    const SizedBox(height: 7),
                    Row(children: [StayStateChip(r), const SizedBox(width: 6), PayChip(r.paymentStatus)]),
                  ],
                ),
              ),
              const Icon(Icons.chevron_right, color: GsColors.ink3),
            ]),
          ),
        ),
      );

  Widget _error(BuildContext context, WidgetRef ref, String msg) => ListView(children: [
        const SizedBox(height: 80),
        const Icon(Icons.wifi_off, size: 44, color: GsColors.ink3),
        const SizedBox(height: 12),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 30),
          child: Text(msg, textAlign: TextAlign.center, style: const TextStyle(fontSize: 14, color: GsColors.ink2)),
        ),
        const SizedBox(height: 14),
        Center(child: OutlinedButton(onPressed: () => ref.invalidate(overviewProvider), child: const Text('Try again'))),
      ]);
}

class _Kpi {
  final String label, value;
  final IconData icon;
  final Color color;
  _Kpi(this.label, this.value, this.icon, this.color);
}

/// App-bar badge showing the count of queued offline writes; tap to force a sync.
class _SyncBadge extends StatelessWidget {
  final int count;
  final VoidCallback onTap;
  const _SyncBadge({required this.count, required this.onTap});
  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(right: 4),
        child: InkWell(
          borderRadius: BorderRadius.circular(999),
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
            child: Row(children: [
              const Icon(Icons.sync, size: 18, color: GsColors.warn),
              const SizedBox(width: 4),
              Text('$count', style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w800, color: GsColors.warn)),
            ]),
          ),
        ),
      );
}
