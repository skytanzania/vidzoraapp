import 'package:flutter/material.dart';

class VZ {
  static const bg = Color(0xFF07060D);
  static const surface = Color(0xFF12101F);
  static const surface2 = Color(0xFF1B1830);
  static const line = Color(0xFF2A2540);
  static const violet = Color(0xFF8B5CF6);
  static const cyan = Color(0xFF22D3EE);
  static const pink = Color(0xFFEC4899);
  static const text = Color(0xFFEEEAF8);
  static const mute = Color(0xFF9A93B5);
  static const ok = Color(0xFF22C55E);
  static const bad = Color(0xFFEF4444);
  static const gold = Color(0xFFFBBF24);

  static const gradient = LinearGradient(colors: [violet, Color(0xFF6D28D9), cyan], begin: Alignment.topLeft, end: Alignment.bottomRight);
  static const softGradient = LinearGradient(colors: [Color(0xFF2E1065), Color(0xFF0E3A47)], begin: Alignment.topLeft, end: Alignment.bottomRight);

  static ThemeData theme() {
    final scheme = ColorScheme.fromSeed(seedColor: violet, brightness: Brightness.dark).copyWith(
      primary: violet,
      secondary: cyan,
      surface: surface,
      onSurface: text,
      error: bad,
    );
    final base = ThemeData(useMaterial3: true, colorScheme: scheme, brightness: Brightness.dark);
    return base.copyWith(
      scaffoldBackgroundColor: bg,
      appBarTheme: const AppBarTheme(backgroundColor: bg, elevation: 0, centerTitle: false, surfaceTintColor: Colors.transparent),
      cardTheme: CardThemeData(color: surface, elevation: 0, margin: EdgeInsets.zero, shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18), side: const BorderSide(color: line))),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: surface,
        contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
        hintStyle: const TextStyle(color: mute),
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: line)),
        enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: line)),
        focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: violet, width: 1.6)),
      ),
      chipTheme: base.chipTheme.copyWith(
        backgroundColor: surface,
        selectedColor: violet.withValues(alpha: 0.35),
        side: const BorderSide(color: line),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
        labelStyle: const TextStyle(color: text, fontWeight: FontWeight.w600),
      ),
      navigationBarTheme: NavigationBarThemeData(
        backgroundColor: surface,
        indicatorColor: violet.withValues(alpha: 0.30),
        surfaceTintColor: Colors.transparent,
        labelTextStyle: WidgetStateProperty.all(const TextStyle(fontSize: 12, fontWeight: FontWeight.w600)),
      ),
      snackBarTheme: const SnackBarThemeData(behavior: SnackBarBehavior.floating, backgroundColor: surface2, contentTextStyle: TextStyle(color: text)),
      dividerTheme: const DividerThemeData(color: line),
      textTheme: base.textTheme.apply(bodyColor: text, displayColor: text),
    );
  }
}
