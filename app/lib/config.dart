import 'package:flutter/foundation.dart' show kReleaseMode;

/// پیکربندی اپ. با --dart-define قابل تغییر بدون تغییر کد.
class AppConfig {
  static const appName = 'Parsashonam VPN';

  /// آدرس API. برای امولاتور اندروید، هاست = 10.0.2.2
  ///   flutter run --dart-define=API_BASE_URL=https://api.example.com
  static const apiBaseUrl =
      String.fromEnvironment('API_BASE_URL', defaultValue: kReleaseMode ? 'https://app.starter-m.cloud' : 'http://10.0.2.2:8000');

  /// پین‌های SPKI/گواهی (base64 SHA-256). در production پر شود؛ خالی = بدون pinning (فقط dev).
  static const List<String> certPins = [];

  static const appVersion = '1.0.19';
}
