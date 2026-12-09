import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../app_state.dart';
import '../l10n.dart';
import '../models.dart';
import '../services/ads.dart';
import '../services/billing.dart';
import '../theme.dart';
import '../widgets/common.dart';

class StoreScreen extends StatefulWidget {
  const StoreScreen({super.key});

  @override
  State<StoreScreen> createState() => _StoreScreenState();
}

class _StoreScreenState extends State<StoreScreen> {
  bool _adBusy = false;

  Future<void> _watchAd() async {
    final st = context.read<AppState>();
    final ads = context.read<AdsService>();
    final left = st.adDailyLimit - (st.user?.adsToday ?? 0);
    if (left <= 0) {
      toast(tr(context, 'noAdsLeft'));
      return;
    }
    if (!ads.ready) {
      ads.load();
      toast(tr(context, 'adNotReady'));
      return;
    }
    setState(() => _adBusy = true);
    final earned = await ads.show();
    if (!mounted) return;
    setState(() => _adBusy = false);
    if (earned) toast(tr(context, 'rewardPending'));
  }

  @override
  Widget build(BuildContext context) {
    final st = context.watch<AppState>();
    final billing = context.watch<BillingService>();
    final ads = context.watch<AdsService>();
    final user = st.user;
    final packs = st.products.where((p) => !p.isSubscription).toList();
    final subs = st.products.where((p) => p.isSubscription).toList();
    final adsLeft = (st.adDailyLimit - (user?.adsToday ?? 0)).clamp(0, 999);

    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'store'), style: const TextStyle(fontWeight: FontWeight.w800))),
      body: RefreshIndicator(
        onRefresh: () async {
          await st.refreshMe().catchError((Object _) {});
          await billing.loadProducts();
        },
        child: ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 30), children: [
          // Balance
          Container(
            padding: const EdgeInsets.all(20),
            decoration: BoxDecoration(gradient: VZ.gradient, borderRadius: BorderRadius.circular(22)),
            child: Row(children: [
              Expanded(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(tr(context, 'balance'), style: const TextStyle(color: Colors.white70, fontWeight: FontWeight.w600)),
                  const SizedBox(height: 4),
                  Row(children: [
                    const Icon(Icons.bolt_rounded, color: VZ.gold, size: 34),
                    Text('${st.credits}', style: const TextStyle(fontSize: 38, fontWeight: FontWeight.w900, color: Colors.white)),
                  ]),
                ]),
              ),
              if (user?.isPro == true)
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
                  decoration: BoxDecoration(color: Colors.black26, borderRadius: BorderRadius.circular(20)),
                  child: const Text('PRO', style: TextStyle(fontWeight: FontWeight.w900, color: Colors.white)),
                ),
            ]),
          ),

          if (!billing.available)
            Padding(
              padding: const EdgeInsets.only(top: 14),
              child: Text(tr(context, 'storeUnavailable'), style: const TextStyle(color: VZ.mute)),
            ),

          // PRO subscription
          for (final s in subs) ...[
            const SizedBox(height: 18),
            _proCard(s, billing, user),
          ],

          // Free credits with a rewarded ad
          SectionTitle(tr(context, 'watchAd')),
          Card(
            child: ListTile(
              contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 6),
              leading: Container(
                width: 46,
                height: 46,
                decoration: BoxDecoration(color: VZ.ok.withValues(alpha: 0.15), borderRadius: BorderRadius.circular(14)),
                child: const Icon(Icons.ondemand_video_rounded, color: VZ.ok),
              ),
              title: Text(tr(context, 'watchAdDesc', {'n': st.adRewardCredits}), style: const TextStyle(fontWeight: FontWeight.w800)),
              subtitle: Text(tr(context, 'adsLeft', {'n': adsLeft}), style: const TextStyle(color: VZ.mute)),
              trailing: _adBusy
                  ? const SizedBox(width: 24, height: 24, child: CircularProgressIndicator(strokeWidth: 2.4))
                  : FilledButton(
                      onPressed: adsLeft > 0 ? _watchAd : null,
                      style: FilledButton.styleFrom(backgroundColor: ads.ready ? VZ.ok : VZ.surface2),
                      child: const Icon(Icons.play_arrow_rounded),
                    ),
            ),
          ),

          // Credit packs
          SectionTitle(tr(context, 'buyCredits')),
          if (billing.loading) const Padding(padding: EdgeInsets.all(20), child: Center(child: CircularProgressIndicator())),
          for (final p in packs) _packTile(p, billing),

          const SizedBox(height: 14),
          Center(
            child: TextButton.icon(
              onPressed: billing.available ? billing.restore : null,
              icon: const Icon(Icons.restore_rounded),
              label: Text(tr(context, 'restore')),
            ),
          ),
        ]),
      ),
    );
  }

  Widget _proCard(ServerProduct s, BillingService billing, User? user) {
    final d = billing.details[s.productId];
    final isPro = user?.isPro == true;
    final until = user?.proUntil?.split(' ').first ?? '';
    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(22),
        gradient: const LinearGradient(colors: [Color(0xFF3B0764), Color(0xFF111827)], begin: Alignment.topLeft, end: Alignment.bottomRight),
        border: Border.all(color: VZ.gold.withValues(alpha: 0.5)),
      ),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          const Icon(Icons.workspace_premium_rounded, color: VZ.gold, size: 30),
          const SizedBox(width: 8),
          Expanded(child: Text(tr(context, 'proPlan'), style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w900))),
          if (d != null && !isPro) Text(d.price, style: const TextStyle(fontWeight: FontWeight.w800, color: VZ.gold)),
        ]),
        const SizedBox(height: 8),
        Text(tr(context, 'proDesc', {'n': s.credits}), style: const TextStyle(color: VZ.text)),
        const SizedBox(height: 14),
        if (isPro)
          Row(children: [
            const Icon(Icons.verified_rounded, color: VZ.ok),
            const SizedBox(width: 6),
            Expanded(child: Text('${tr(context, 'youArePro')} · ${tr(context, 'proUntil', {'d': until})}', style: const TextStyle(fontWeight: FontWeight.w700))),
          ])
        else
          GradientButton(
            label: tr(context, 'subscribe'),
            icon: Icons.star_rounded,
            loading: billing.busy,
            onPressed: d == null ? null : () => billing.buy(s),
          ),
      ]),
    );
  }

  Widget _packTile(ServerProduct p, BillingService billing) {
    final d = billing.details[p.productId];
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: InkWell(
        borderRadius: BorderRadius.circular(18),
        onTap: d == null || billing.busy ? null : () => billing.buy(p),
        child: Container(
          padding: const EdgeInsets.all(16),
          decoration: BoxDecoration(
            color: VZ.surface,
            borderRadius: BorderRadius.circular(18),
            border: Border.all(color: p.badge.isNotEmpty ? VZ.violet : VZ.line, width: p.badge.isNotEmpty ? 1.6 : 1),
          ),
          child: Row(children: [
            const Icon(Icons.bolt_rounded, color: VZ.gold, size: 30),
            const SizedBox(width: 10),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Row(children: [
                  Text('${p.credits}', style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w900)),
                  const SizedBox(width: 6),
                  Text(tr(context, 'store'), style: const TextStyle(color: VZ.mute)),
                  if (p.badge.isNotEmpty) ...[
                    const SizedBox(width: 8),
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 7, vertical: 2),
                      decoration: BoxDecoration(gradient: VZ.gradient, borderRadius: BorderRadius.circular(6)),
                      child: Text(p.badge, style: const TextStyle(fontSize: 10, fontWeight: FontWeight.w900, color: Colors.white)),
                    ),
                  ],
                ]),
                if (p.title.isNotEmpty) Text(p.title, style: const TextStyle(color: VZ.mute, fontSize: 12.5)),
              ]),
            ),
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 9),
              decoration: BoxDecoration(color: VZ.violet.withValues(alpha: 0.2), borderRadius: BorderRadius.circular(12)),
              child: Text(d?.price ?? '—', style: const TextStyle(fontWeight: FontWeight.w800)),
            ),
          ]),
        ),
      ),
    );
  }
}
