import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../core/theme.dart';
import '../data/models.dart';
import '../state/providers.dart';
import 'login_screen.dart';
import 'frontdesk_screen.dart';
import 'owner_dashboard_screen.dart';
import 'finance_screens.dart';

/// Phase 1 home — the supplier's hotels. Future phases open each property into
/// its front desk; here it's the picker + account state.
class PropertiesScreen extends ConsumerWidget {
  const PropertiesScreen({super.key});

  Future<void> _logout(BuildContext context, WidgetRef ref) async {
    await ref.read(repoProvider).logout();
    ref.invalidate(meProvider);
    ref.invalidate(propertiesProvider);
    if (context.mounted) {
      Navigator.of(context).pushAndRemoveUntil(
        MaterialPageRoute(builder: (_) => const LoginScreen()), (_) => false);
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final me = ref.watch(meProvider);
    final props = ref.watch(propertiesProvider);

    return Scaffold(
      appBar: AppBar(
        titleSpacing: 16,
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Row(children: const [
              Text('GlobiaStay OS'),
              SizedBox(width: 6),
              _ByChip(),
            ]),
            me.maybeWhen(
              data: (m) => Text('Welcome, ${m.displayName}',
                  style: const TextStyle(fontSize: 12, color: GsColors.ink3, fontWeight: FontWeight.w400)),
              orElse: () => const SizedBox.shrink(),
            ),
          ],
        ),
        actions: [
          IconButton(
            tooltip: 'Owner 360°',
            icon: const Icon(Icons.insights_outlined, size: 22),
            onPressed: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const OwnerDashboardScreen())),
          ),
          IconButton(
            tooltip: 'Money',
            icon: const Icon(Icons.account_balance_wallet_outlined, size: 22),
            onPressed: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const MoneyHubScreen())),
          ),
          IconButton(
            tooltip: 'Sign out',
            icon: const Icon(Icons.logout, size: 20),
            onPressed: () => _logout(context, ref),
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () async {
          ref.invalidate(meProvider);
          ref.invalidate(propertiesProvider);
          await ref.read(propertiesProvider.future);
        },
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            me.when(
              data: (m) => _accountBanner(m),
              loading: () => const SizedBox.shrink(),
              error: (err, stack) => const SizedBox.shrink(),
            ),
            const SizedBox(height: 8),
            const Padding(
              padding: EdgeInsets.fromLTRB(4, 8, 4, 10),
              child: Text('My hotels',
                  style: TextStyle(fontSize: 18, fontWeight: FontWeight.w800, color: GsColors.ink)),
            ),
            props.when(
              loading: () => const Padding(
                  padding: EdgeInsets.only(top: 40), child: Center(child: CircularProgressIndicator())),
              error: (e, _) => _errorState(context, ref, e.toString()),
              data: (data) {
                final (list, quota) = data;
                if (list.isEmpty) return _emptyState(quota);
                final canOpen = me.maybeWhen(data: (m) => m.ownerActive, orElse: () => false);
                return Column(children: [
                  for (final p in list) _propertyCard(context, p, canOpen),
                  const SizedBox(height: 10),
                  _quotaLine(quota),
                ]);
              },
            ),
          ],
        ),
      ),
    );
  }

  Widget _accountBanner(SupplierMe m) {
    final active = m.ownerActive;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      decoration: BoxDecoration(
        color: active ? const Color(0xFFecfdf5) : const Color(0xFFfffbeb),
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: active ? const Color(0xFFbbf7d0) : const Color(0xFFfde68a)),
      ),
      child: Row(children: [
        Icon(active ? Icons.verified : Icons.hourglass_top,
            size: 20, color: active ? GsColors.ok : GsColors.warn),
        const SizedBox(width: 10),
        Expanded(
          child: Text(
            active
                ? 'Account approved${m.isStaff ? ' · staff access' : ''}.'
                : 'Your supplier account is awaiting approval. You can look around; management unlocks once an admin approves you.',
            style: TextStyle(
                fontSize: 13.5,
                color: active ? const Color(0xFF065f46) : const Color(0xFF92400e),
                fontWeight: FontWeight.w600),
          ),
        ),
      ]),
    );
  }

  Widget _propertyCard(BuildContext context, Property p, bool canOpen) {
    final openable = canOpen && p.isLive;
    final inner = Padding(
      padding: const EdgeInsets.all(12),
      child: Row(children: [
        ClipRRect(
          borderRadius: BorderRadius.circular(10),
          child: SizedBox(
            width: 64,
            height: 64,
            child: p.image.isNotEmpty
                ? Image.network(p.image, fit: BoxFit.cover,
                    errorBuilder: (ctx, err, stack) => _imgFallback())
                : _imgFallback(),
          ),
        ),
        const SizedBox(width: 14),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(p.name,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontSize: 15.5, fontWeight: FontWeight.w700, color: GsColors.ink)),
              const SizedBox(height: 2),
              Text([p.location, if (p.type.isNotEmpty) p.type].where((s) => s.isNotEmpty).join(' · '),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontSize: 13, color: GsColors.ink3)),
              const SizedBox(height: 8),
              Row(children: [
                _statusChip(p),
                if (openable) ...[
                  const SizedBox(width: 6),
                  const Text('Front desk', style: TextStyle(fontSize: 11.5, color: GsColors.brand700, fontWeight: FontWeight.w700)),
                ],
              ]),
            ],
          ),
        ),
        Icon(openable ? Icons.chevron_right : Icons.lock_outline,
            color: openable ? GsColors.ink3 : GsColors.line),
      ]),
    );

    return Card(
      margin: const EdgeInsets.only(bottom: 12),
      child: openable
          ? InkWell(
              borderRadius: BorderRadius.circular(14),
              onTap: () => Navigator.of(context).push(MaterialPageRoute(
                  builder: (_) => FrontDeskScreen(stayId: p.id, hotelName: p.name))),
              child: inner,
            )
          : inner,
    );
  }

  Widget _statusChip(Property p) {
    late Color bg, fg;
    late String label;
    if (p.isLive) {
      bg = const Color(0xFFecfdf5); fg = const Color(0xFF15803d); label = 'Live';
    } else if (p.listingStatus == 'submitted') {
      bg = const Color(0xFFeff6ff); fg = GsColors.brandDark; label = 'In review';
    } else if (p.listingStatus == 'rejected') {
      bg = const Color(0xFFfef2f2); fg = const Color(0xFFb91c1c); label = 'Rejected';
    } else {
      bg = const Color(0xFFf3f4f6); fg = GsColors.ink3; label = 'Draft';
    }
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3),
      decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(999)),
      child: Text(label, style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w700, color: fg)),
    );
  }

  Widget _imgFallback() => Container(
      color: GsColors.brandWash,
      alignment: Alignment.center,
      child: const Icon(Icons.hotel, color: GsColors.brand, size: 26));

  Widget _quotaLine(PropertyQuota q) {
    final max = q.max == null ? '∞' : '${q.max}';
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 4),
      child: Text('${q.used} of $max properties used',
          style: const TextStyle(fontSize: 12.5, color: GsColors.ink3)),
    );
  }

  Widget _emptyState(PropertyQuota q) => Padding(
        padding: const EdgeInsets.only(top: 30),
        child: Column(children: [
          const Icon(Icons.add_business_outlined, size: 48, color: GsColors.ink3),
          const SizedBox(height: 12),
          const Text('No hotels yet',
              style: TextStyle(fontSize: 16, fontWeight: FontWeight.w700, color: GsColors.ink)),
          const SizedBox(height: 4),
          Text(
            q.approved
                ? 'Create your first property to start selling.'
                : 'Your "Hotels / Stays" service needs admin approval before you can add a property.',
            textAlign: TextAlign.center,
            style: const TextStyle(fontSize: 13.5, color: GsColors.ink3),
          ),
        ]),
      );

  Widget _errorState(BuildContext context, WidgetRef ref, String msg) => Padding(
        padding: const EdgeInsets.only(top: 30),
        child: Column(children: [
          const Icon(Icons.wifi_off, size: 44, color: GsColors.ink3),
          const SizedBox(height: 12),
          Text(msg, textAlign: TextAlign.center, style: const TextStyle(fontSize: 14, color: GsColors.ink2)),
          const SizedBox(height: 14),
          OutlinedButton(
            onPressed: () => ref.invalidate(propertiesProvider),
            child: const Text('Try again'),
          ),
        ]),
      );
}

class _ByChip extends StatelessWidget {
  const _ByChip();
  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 7, vertical: 2),
        decoration: BoxDecoration(
            color: GsColors.brandWash, borderRadius: BorderRadius.circular(999)),
        child: const Text('by GoGlobia',
            style: TextStyle(fontSize: 10.5, fontWeight: FontWeight.w700, color: GsColors.brand700)),
      );
}
