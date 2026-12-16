import 'package:flutter/material.dart';

/// GlobiaStay OS — brand theme, derived from the GoGlobia platform tokens
/// (tailwind.config.js: primary #3b82f6, brand.dark #1e40af, ink #0f1729).
class GsColors {
  static const brand = Color(0xFF3b82f6);
  static const brand600 = Color(0xFF2563eb);
  static const brand700 = Color(0xFF1d4ed8);
  static const brandDark = Color(0xFF1e40af);
  static const brandWash = Color(0xFFebf5ff);
  static const ink = Color(0xFF0f1729);
  static const ink2 = Color(0xFF334155);
  static const ink3 = Color(0xFF64748b);
  static const line = Color(0xFFe2e8f0);
  static const paper = Color(0xFFffffff);
  static const paper2 = Color(0xFFf7f9fc);
  static const ok = Color(0xFF16a34a);
  static const warn = Color(0xFFd97706);
  static const crit = Color(0xFFdc2626);
}

ThemeData globiaStayTheme() {
  final base = ThemeData(useMaterial3: true, brightness: Brightness.light);
  return base.copyWith(
    scaffoldBackgroundColor: GsColors.paper2,
    colorScheme: base.colorScheme.copyWith(
      primary: GsColors.brand,
      secondary: GsColors.brand700,
      surface: GsColors.paper,
      error: GsColors.crit,
    ),
    appBarTheme: const AppBarTheme(
      backgroundColor: GsColors.paper,
      foregroundColor: GsColors.ink,
      elevation: 0,
      centerTitle: false,
      titleTextStyle: TextStyle(
        color: GsColors.ink,
        fontSize: 18,
        fontWeight: FontWeight.w700,
        letterSpacing: -0.3,
      ),
    ),
    elevatedButtonTheme: ElevatedButtonThemeData(
      style: ElevatedButton.styleFrom(
        backgroundColor: GsColors.brand,
        foregroundColor: Colors.white,
        minimumSize: const Size.fromHeight(52), // 48dp+ touch target
        elevation: 0,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
        textStyle: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700),
      ),
    ),
    inputDecorationTheme: InputDecorationTheme(
      filled: true,
      fillColor: GsColors.paper,
      contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 16),
      border: OutlineInputBorder(
        borderRadius: BorderRadius.circular(12),
        borderSide: const BorderSide(color: GsColors.line),
      ),
      enabledBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(12),
        borderSide: const BorderSide(color: GsColors.line),
      ),
      focusedBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(12),
        borderSide: const BorderSide(color: GsColors.brand, width: 2),
      ),
    ),
    cardTheme: CardThemeData(
      color: GsColors.paper,
      elevation: 0,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(14),
        side: const BorderSide(color: GsColors.line),
      ),
    ),
  );
}
