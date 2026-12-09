import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';

import '../api.dart';
import '../app_state.dart';
import '../config.dart';
import '../l10n.dart';
import '../theme.dart';
import '../widgets/common.dart';
import 'onboarding.dart';

class ProfileScreen extends StatelessWidget {
  const ProfileScreen({super.key});

  void _open(String url) {
    if (url.isNotEmpty) launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication);
  }

  Future<void> _deleteAccount(BuildContext context) async {
    final st = context.read<AppState>();
    final pass = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(tr(ctx, 'deleteAccount')),
        content: Column(mainAxisSize: MainAxisSize.min, children: [
          Text(tr(ctx, 'deleteAccountDesc')),
          const SizedBox(height: 14),
          TextField(controller: pass, obscureText: true, decoration: InputDecoration(hintText: tr(ctx, 'password'))),
        ]),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr(ctx, 'cancel'))),
          FilledButton(style: FilledButton.styleFrom(backgroundColor: VZ.bad), onPressed: () => Navigator.pop(ctx, true), child: Text(tr(ctx, 'delete'))),
        ],
      ),
    );
    final password = pass.text;
    if (ok != true) return;
    try {
      await st.deleteAccount(password);
    } catch (e) {
      if (context.mounted) toast(errorText(context, e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final st = context.watch<AppState>();
    final u = st.user;
    final initial = (u?.name.isNotEmpty == true ? u!.name : (u?.email ?? '?')).characters.first.toUpperCase();
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'profile'), style: const TextStyle(fontWeight: FontWeight.w800))),
      body: ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 30), children: [
        Card(
          child: Padding(
            padding: const EdgeInsets.all(18),
            child: Row(children: [
              Container(
                width: 58,
                height: 58,
                alignment: Alignment.center,
                decoration: const BoxDecoration(gradient: VZ.gradient, shape: BoxShape.circle),
                child: Text(initial, style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w900, color: Colors.white)),
              ),
              const SizedBox(width: 14),
              Expanded(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(u?.name ?? '', style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
                  Text(u?.email ?? '', style: const TextStyle(color: VZ.mute)),
                ]),
              ),
              const CreditChip(),
            ]),
          ),
        ),
        const SizedBox(height: 14),
        _group([
          _tile(Icons.translate_rounded, tr(context, 'language'), () => Navigator.push(context, MaterialPageRoute(builder: (_) => const LanguageScreen())),
              trailing: Text(supportedLanguages[st.locale.languageCode] ?? '', style: const TextStyle(color: VZ.mute))),
          _tile(Icons.receipt_long_rounded, tr(context, 'creditHistory'), () => Navigator.push(context, MaterialPageRoute(builder: (_) => const HistoryScreen()))),
          if (st.supportWhatsapp.isNotEmpty) _tile(Icons.support_agent_rounded, tr(context, 'support'), () => _open('https://wa.me/${st.supportWhatsapp}')),
        ]),
        const SizedBox(height: 14),
        _group([
          _tile(Icons.privacy_tip_outlined, tr(context, 'privacy'), () => _open(st.privacyUrl)),
          _tile(Icons.description_outlined, tr(context, 'terms'), () => _open(st.termsUrl)),
        ]),
        const SizedBox(height: 14),
        _group([
          _tile(Icons.logout_rounded, tr(context, 'logout'), () => st.logout()),
          _tile(Icons.delete_forever_rounded, tr(context, 'deleteAccount'), () => _deleteAccount(context), color: VZ.bad),
        ]),
        const SizedBox(height: 20),
        Center(child: Text('${AppConfig.appName} · ${tr(context, 'version')} ${AppConfig.appVersion}', style: const TextStyle(color: VZ.mute, fontSize: 12))),
        const SizedBox(height: 4),
        const Center(child: Text('SKY TANZANIA TECHNOLOGY', style: TextStyle(color: VZ.mute, fontSize: 11, letterSpacing: 1.5))),
      ]),
    );
  }

  Widget _group(List<Widget> children) => Card(child: Column(children: children));

  Widget _tile(IconData icon, String label, VoidCallback onTap, {Widget? trailing, Color? color}) => ListTile(
        leading: Icon(icon, color: color ?? VZ.text),
        title: Text(label, style: TextStyle(fontWeight: FontWeight.w600, color: color)),
        trailing: trailing ?? const Icon(Icons.chevron_right_rounded, color: VZ.mute),
        onTap: onTap,
      );
}

class HistoryScreen extends StatefulWidget {
  const HistoryScreen({super.key});

  @override
  State<HistoryScreen> createState() => _HistoryScreenState();
}

class _HistoryScreenState extends State<HistoryScreen> {
  List<Map<String, dynamic>>? _items;
  Object? _error;

  static const _reasonKeys = {
    'generate': 'lgGenerate',
    'refund': 'lgRefund',
    'play_purchase': 'lgPlay',
    'subscription': 'lgSubscription',
    'ad_reward': 'lgAd',
    'signup_bonus': 'lgSignup',
    'admin': 'lgAdmin',
    'mobile_money': 'lgMobile',
  };

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final j = await Api.instance.post('ledger');
      if (mounted) setState(() => _items = (j['items'] as List).cast<Map<String, dynamic>>());
    } catch (e) {
      if (mounted) setState(() => _error = e);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'creditHistory'))),
      body: _items == null
          ? Center(child: _error != null ? Text(errorText(context, _error!)) : const CircularProgressIndicator())
          : _items!.isEmpty
              ? Center(child: Text(tr(context, 'emptyHistory'), style: const TextStyle(color: VZ.mute)))
              : ListView.separated(
                  padding: const EdgeInsets.all(12),
                  itemCount: _items!.length,
                  separatorBuilder: (context, i) => const Divider(height: 1),
                  itemBuilder: (context, i) {
                    final it = _items![i];
                    final delta = (it['delta'] as num).toInt();
                    final key = _reasonKeys['${it['reason']}'];
                    return ListTile(
                      leading: Icon(delta >= 0 ? Icons.add_circle_rounded : Icons.remove_circle_rounded, color: delta >= 0 ? VZ.ok : VZ.mute),
                      title: Text(key != null ? tr(context, key) : '${it['reason']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                      subtitle: Text('${it['created_at']} UTC', style: const TextStyle(color: VZ.mute, fontSize: 12)),
                      trailing: Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.end, children: [
                        Text('${delta >= 0 ? '+' : ''}$delta', style: TextStyle(fontWeight: FontWeight.w900, color: delta >= 0 ? VZ.ok : VZ.text)),
                        Text('${it['balance_after']}', style: const TextStyle(color: VZ.mute, fontSize: 12)),
                      ]),
                    );
                  },
                ),
    );
  }
}
