import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';

import '../app_state.dart';
import '../config.dart';
import '../l10n.dart';
import '../services/ads.dart';
import '../services/billing.dart';
import '../widgets/common.dart';
import 'create.dart';
import 'library.dart';
import 'profile.dart';
import 'store.dart';

class HomeShell extends StatefulWidget {
  const HomeShell({super.key});

  @override
  State<HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<HomeShell> {
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    final st = context.read<AppState>();
    final billing = context.read<BillingService>();
    billing.onMessage = (m, isKey) {
      if (mounted) toast(isKey ? tr(context, m) : m);
    };
    billing.init();
    context.read<AdsService>().init();
    _lifecycle = AppLifecycleListener(onResume: () {
      st.refreshMe().catchError((Object _) {});
      billing.retryPending();
    });
    WidgetsBinding.instance.addPostFrameCallback((_) => _checkVersion());
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }

  void _checkVersion() {
    final st = context.read<AppState>();
    if (!st.needsUpdate(AppConfig.appVersion)) return;
    showDialog<void>(
      context: context,
      barrierDismissible: false,
      builder: (ctx) => PopScope(
        canPop: false,
        child: AlertDialog(
          title: Text(tr(ctx, 'updateRequired')),
          content: Text(tr(ctx, 'updateDesc')),
          actions: [
            FilledButton(
              onPressed: () => launchUrl(Uri.parse('https://play.google.com/store/apps/details?id=${AppConfig.packageName}'), mode: LaunchMode.externalApplication),
              child: Text(tr(ctx, 'updateNow')),
            ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final st = context.read<AppState>();
    return ValueListenableBuilder<int>(
      valueListenable: st.tab,
      builder: (context, index, _) => Scaffold(
        body: IndexedStack(index: index, children: const [CreateScreen(), LibraryScreen(), StoreScreen(), ProfileScreen()]),
        bottomNavigationBar: NavigationBar(
          selectedIndex: index,
          onDestinationSelected: (i) => st.tab.value = i,
          destinations: [
            NavigationDestination(icon: const Icon(Icons.auto_awesome_outlined), selectedIcon: const Icon(Icons.auto_awesome), label: tr(context, 'create')),
            NavigationDestination(icon: const Icon(Icons.video_library_outlined), selectedIcon: const Icon(Icons.video_library), label: tr(context, 'library')),
            NavigationDestination(icon: const Icon(Icons.bolt_outlined), selectedIcon: const Icon(Icons.bolt), label: tr(context, 'store')),
            NavigationDestination(icon: const Icon(Icons.person_outline_rounded), selectedIcon: const Icon(Icons.person_rounded), label: tr(context, 'profile')),
          ],
        ),
      ),
    );
  }
}
