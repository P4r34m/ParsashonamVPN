import 'package:flutter/material.dart';

/// تم تیره‌ی اپ (حس VPN). Material 3.
class AppTheme {
  static const seed = Color(0xFF3B82F6); // آبی

  static ThemeData dark() {
    final scheme = ColorScheme.fromSeed(
      seedColor: seed,
      brightness: Brightness.dark,
    );
    return ThemeData(
      useMaterial3: true,
      colorScheme: scheme,
      scaffoldBackgroundColor: const Color(0xFF0B1220),
      // انتخاب فونت در سطح «هر حرف» انجام می‌شود، نه «هر زبان»: Inter حروف فارسی
      // ندارد، پس فلاتر برای هر حرف فارسی به وزیرمتن برمی‌گردد. نتیجه: لاتین و
      // ارقام لاتین همیشه Inter و متن فارسی همیشه وزیرمتن — هم در حالت انگلیسی و
      // هم در حالت فارسی (مثلاً «Germany VV» و «158 ms» وسط متن فارسی).
      fontFamily: 'Inter',
      fontFamilyFallback: const ['Vazirmatn'],
      appBarTheme: const AppBarTheme(
        centerTitle: true,
        backgroundColor: Colors.transparent,
        elevation: 0,
      ),
      cardTheme: CardThemeData(
        color: const Color(0xFF141C2B),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
      ),
    );
  }
}

/// رنگ وضعیت اتصال.
Color connColor(bool connected, bool connecting) {
  if (connecting) return const Color(0xFFF59E0B);
  return connected ? const Color(0xFF22C55E) : const Color(0xFF64748B);
}
