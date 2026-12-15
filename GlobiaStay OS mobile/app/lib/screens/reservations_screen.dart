import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../core/theme.dart';
import '../data/models.dart';
import '../state/providers.dart';
import 'widgets.dart';
import 'reservation_detail_screen.dart';

/// Phase 2 — the full reservation list for a property, with a text search.
class ReservationsScreen extends ConsumerStatefulWidget {
  final int stayId;
  final String hotelName;
  const ReservationsScreen({super.key, required this.stayId, required this.hotelName});
  @override
  ConsumerState<ReservationsScreen> createState() => _ReservationsScreenState();
}

class _ReservationsScreenState extends ConsumerState<ReservationsScreen> {
  final _search = TextEditingController();

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      ref.read(activeStayProvider.notifier).state = widget.stayId;
    });
  }

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final resv = ref.watch(reservationsProvider);
    return Scaffold(
      appBar: AppBar(
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            const Text('Reservations'),
            Text(widget.hotelName,
                maxLines: 1, overflow: TextOverflow.ellipsis,
                style: const TextStyle(fontSize: 12, color: GsColors.ink3, fontWeight: FontWeight.w400)),
          ],
        ),
        bottom: PreferredSize(
          preferredSize: const Size.fromHeight(60),
          child: Padding(
            padding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
            child: TextField(
              controller: _search,
              textInputAction: TextInputAction.search,
              onSubmitted: (v) => ref.read(resvSearchProvider.notifier).state = v.trim(),
              decoration: InputDecoration(
                hintText: 'Search guest, phone or booking ref',
                prefixIcon: const Icon(Icons.search, size: 20),
                isDense: true,
                suffixIcon: _search.text.isEmpty
                    ? null
                    : IconButton(
                        icon: const Icon(Icons.close, size: 18),
                        onPressed: () {
                          _search.clear();
                          ref.read(resvSearchProvider.notifier).state = '';
                        }),
              ),
            ),
          ),
        ),
      ),
      body: RefreshIndicator(
        onRefresh: () async {
          ref.invalidate(reservationsProvider);
          await ref.read(reservationsProvider.future);
        },
        child: resv.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (e, _) => _error(e.toString()),
          data: (list) {
            if (list.isEmpty) return _empty();
            return ListView.builder(
              padding: const EdgeInsets.all(16),
              itemCount: list.length,
              itemBuilder: (_, i) => _row(list[i]),
            );
          },
        ),
      ),
    );
  }

  Widget _row(ResvSummary r) => Card(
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
                    Row(children: [
                      Expanded(
                        child: Text(r.guestName,
                            maxLines: 1, overflow: TextOverflow.ellipsis,
                            style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700, color: GsColors.ink)),
                      ),
                      Text('#${r.invoiceId}', style: const TextStyle(fontSize: 11.5, color: GsColors.ink3)),
                    ]),
                    const SizedBox(height: 2),
                    Text('${fmtDate(r.checkin)} → ${fmtDate(r.checkout)} · ${fmtMoney(r.amount, r.currency)}',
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

  Widget _empty() => ListView(children: const [
        SizedBox(height: 90),
        Icon(Icons.receipt_long_outlined, size: 46, color: GsColors.ink3),
        SizedBox(height: 12),
        Center(child: Text('No reservations found', style: TextStyle(fontSize: 15, fontWeight: FontWeight.w700, color: GsColors.ink))),
      ]);

  Widget _error(String msg) => ListView(children: [
        const SizedBox(height: 80),
        const Icon(Icons.wifi_off, size: 44, color: GsColors.ink3),
        const SizedBox(height: 12),
        Padding(padding: const EdgeInsets.symmetric(horizontal: 30),
            child: Text(msg, textAlign: TextAlign.center, style: const TextStyle(fontSize: 14, color: GsColors.ink2))),
        const SizedBox(height: 14),
        Center(child: OutlinedButton(onPressed: () => ref.invalidate(reservationsProvider), child: const Text('Try again'))),
      ]);
}
