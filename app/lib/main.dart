import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:provider/provider.dart';

import 'app_state.dart';
import 'l10n.dart';
import 'screens/home.dart';
import 'screens/onboarding.dart';
import 'services/ads.dart';
import 'services/billing.dart';
import 'theme.dart';
import 'widgets/common.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  SystemChrome.setSystemUIOverlayStyle(const SystemUiOverlayStyle(
    statusBarColor: Colors.transparent,
    statusBarIconBrightness: Brightness.light,
    systemNavigationBarColor: VZ.surface,
  ));
  final state = AppState();
  runApp(MultiProvider(
    providers: [
      ChangeNotifierProvider<AppState>.value(value: state),
      ChangeNotifierProvider<BillingService>(create: (_) => BillingService(state)),
      ChangeNotifierProvider<AdsService>(create: (_) => AdsService(state)),
    ],
    child: const VidzoraApp(),
  ));
  await state.init();
}

class VidzoraApp extends StatelessWidget {
  const VidzoraApp({super.key});

  @override
  Widget build(BuildContext context) {
    final locale = context.select<AppState, Locale>((s) => s.locale);
    return MaterialApp(
      title: 'VIDZORA AI STUDIO',
      debugShowCheckedModeBanner: false,
      theme: VZ.theme(),
      darkTheme: VZ.theme(),
      themeMode: ThemeMode.dark,
      scaffoldMessengerKey: messengerKey,
      locale: locale,
      supportedLocales: supportedLanguages.keys.map((c) => Locale(c)).toList(),
      localizationsDelegates: const [
        GlobalMaterialLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
      ],
      home: const RootGate(),
    );
  }
}

/// Decides which screen to show: splash → language → login → app.
class RootGate extends StatelessWidget {
  const RootGate({super.key});

  @override
  Widget build(BuildContext context) {
    final st = context.watch<AppState>();
    if (!st.ready) return const SplashScreen();
    if (st.models.isEmpty && st.configError != null) return ConfigErrorScreen(message: st.configError!);
    if (!st.onboarded) return const LanguageScreen(firstRun: true);
    if (!st.loggedIn) return const AuthScreen();
    return const HomeShell();
  }
}
