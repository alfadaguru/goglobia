import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../core/theme.dart';
import '../data/models.dart';
import '../state/providers.dart';
import 'widgets.dart';

/// Owner 360° — the portfolio view across all the owner's properties: today's
/// movement + occupancy, and earnings by currency (what's pending, what's
/// available to withdraw, what's been paid out). Read-only; data comes from
/// supplier_earning_summary + the front-desk aggregates on the server.
class OwnerDashboardScreen extends ConsumerWidget {
  const OwnerDashboardScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final a = ref.watch(analyticsProvider);
    return Scaffold(
      appBar: AppBar(title: const Text('Owner 360°')),
      body: RefreshIndicator(
        onRefresh: () async {
          ref.invalidate(analyticsProvider);
          await ref.read(analyticsProvider.future);
        },
        child: a.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (e, _) => _error(context, ref, e.toString()),
          data: (d) => ListView(
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 28),
            children: [
              _portfolioLine(d),
              const SizedBox(height: 16),
              _sectionTitle('Today across your properties'),
              const SizedBox(height: 10),
              _todayGrid(d),
              const SizedBox(height: 10),
              Align(
                alignment: Alignment.centerLeft,
                child: Text('${d.available} of ${d.sellable} rooms available · ${d.held} held',
                    style: const TextStyle(fontSize: 12.5, color: GsColors.ink3)),
              ),
              const SizedBox(height: 22),
              _sectionTitle('Earnings'),
              const SizedBox(height: 10),
              if (d.earnings.isEmpty)
                _emptyEarnings()
              else
                ...d.earnings.map(_earningCard),
            ],
          ),
        ),
      ),
    );
  }

  Widget _portfolioLine(OwnerAnalytics d) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
        decoration: BoxDecoration(
          color: GsColors.brandWash, borderRadius: BorderRadius.circular(12),
          border: Border.all(color: const Color(0xFFbfdbfe)),
        ),
        child: Row(children: [
          const Icon(Icons.apartment, size: 20, color: GsColors.brand700),
          const SizedBox(width: 10),
          Text('${d.properties} ${d.properties == 1 ? 'property' : 'properties'}',
              style: const TextStyle(fontSize: 14.5, fontWeight: FontWeight.w800, color: GsColors.brand700)),
          const Spacer(),
          Text('${d.occupancyPct}% occupancy',
              style: const TextStyle(fontSize: 13.5, fontWeight: FontWeight.w700, color: GsColors.brand700)),
        ]),
      );

  Widget _todayGrid(OwnerAnalytics d) {
    final tiles = [
      _Stat('Arrivals', '${d.arrivals}', Icons.login, GsColors.brand),
      _Stat('Departures', '${d.departures}', Icons.logout, const Color(0xFF7c3aed)),
      _Stat('In-house', '${d.inHouse}', Icons.hotel, GsColors.ok),
      _Stat('Occupancy', '${d.occupancyPct}%', Icons.donut_large, GsColors.warn),
    ];
    return GridView.count(
      crossAxisCount: 2,
      shrinkWrap: true,
      physics: const NeverScrollableScrollPhysics(),
      mainAxisSpacing: 12, crossAxisSpacing: 12, childAspectRatio: 1.9,
      children: tiles.map(_statTile).toList(),
    );
  }

  Widget _statTile(_Stat s) => Container(
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(
          color: GsColors.paper, borderRadius: BorderRadius.circular(14), border: Border.all(color: GsColors.line)),
        child: Row(children: [
          Container(
            width: 38, height: 38,
            decoration: BoxDecoration(color: s.color.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(10)),
            child: Icon(s.icon, color: s.color, size: 20),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                Text(s.value, style: const TextStyle(fontSize: 21, fontWeight: FontWeight.w800, color: GsColors.ink)),
                Text(s.label, style: const TextStyle(fontSize: 12, color: GsColors.ink3)),
              ],
            ),
          ),
        ]),
      );

  Widget _earningCard(EarningLine e) => Container(
        margin: const EdgeInsets.only(bottom: 10),
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(
          color: GsColors.paper, borderRadius: BorderRadius.circular(14), border: Border.all(color: GsColors.line)),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(children: [
              Text(e.currency, style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w800, color: GsColors.ink)),
              const SizedBox(width: 8),
              Text('${e.count} ${e.count == 1 ? 'booking' : 'bookings'}',
                  style: const TextStyle(fontSize: 12, color: GsColors.ink3)),
            ]),
            const Divider(height: 20),
            _money('Available to withdraw', e.available, e.currency, GsColors.ok, bold: true),
            const SizedBox(height: 6),
            _money('Pending (not yet checked out)', e.pending, e.currency, GsColors.warn),
            const SizedBox(height: 6),
            _money('Paid out', e.paid, e.currency, GsColors.ink3),
          ],
        ),
      );

  Widget _money(String label, double amount, String ccy, Color color, {bool bold = false}) => Row(
        mainAxisAlignment: MainAxisAlignment.spaceBetween,
        children: [
          Text(label, style: TextStyle(fontSize: 13, fontWeight: bold ? FontWeight.w700 : FontWeight.w500, color: GsColors.ink2)),
          Text(fmtMoney(amount, ccy),
              style: TextStyle(fontSize: bold ? 16 : 14, fontWeight: FontWeight.w800, color: color)),
        ],
      );

  Widget _sectionTitle(String t) =>
      Text(t, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w800, color: GsColors.ink));

  Widget _emptyEarnings() => Container(
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          color: GsColors.paper, borderRadius: BorderRadius.circular(14), border: Border.all(color: GsColors.line)),
        child: const Text('No earnings yet — they accrue as guests check out.',
            style: TextStyle(fontSize: 13.5, color: GsColors.ink3)),
      );

  Widget _error(BuildContext context, WidgetRef ref, String msg) => ListView(children: [
        const SizedBox(height: 80),
        const Icon(Icons.wifi_off, size: 44, color: GsColors.ink3),
        const SizedBox(height: 12),
        Padding(padding: const EdgeInsets.symmetric(horizontal: 30),
            child: Text(msg, textAlign: TextAlign.center, style: const TextStyle(fontSize: 14, color: GsColors.ink2))),
        const SizedBox(height: 14),
        Center(child: OutlinedButton(onPressed: () => ref.invalidate(analyticsProvider), child: const Text('Try again'))),
      ]);
}

class _Stat {
  final String label, value;
  final IconData icon;
  final Color color;
  _Stat(this.label, this.value, this.icon, this.color);
}
