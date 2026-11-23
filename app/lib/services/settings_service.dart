import 'dart:async';
import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../models/remote_settings.dart';

class SettingsService {
  SettingsService(this.dio);

  final Dio dio;

  static const _cacheKey = 'settings_cache_v1';
  static const _storage = FlutterSecureStorage();

  Future<RemoteSettings> fetch() async {
    final res = await dio.get('/api/v1/settings');
    final map = (res.data as Map).cast<String, dynamic>();
    // برای اجرای بعدی: اپ بدونِ انتظار برای شبکه با آخرین تنظیمات بالا می‌آید
    unawaited(_storage.write(key: _cacheKey, value: jsonEncode(map)).catchError((Object _) {}));
    return RemoteSettings.fromJson(map);
  }

  /// آخرین تنظیماتِ دریافت‌شده؛ null اگر هنوز نیست یا خراب است.
  static Future<RemoteSettings?> cached() async {
    try {
      final raw = await _storage.read(key: _cacheKey);
      if (raw == null || raw.isEmpty) return null;
      return RemoteSettings.fromJson((jsonDecode(raw) as Map).cast<String, dynamic>());
    } catch (_) {
      return null;
    }
  }

  /// آیا نسخه‌ی فعلی [current] کمتر از [min] است؟ (اجبار بروزرسانی)
  static bool needsForceUpdate(String current, String min, bool forceFlag) {
    return forceFlag || _cmp(current, min) < 0;
  }

  /// مقایسه‌ی نسخه‌ی معنایی. خروجی: -1 اگر a<b، 0 اگر برابر، 1 اگر a>b.
  static int _cmp(String a, String b) {
    final pa = a.split('.').map((e) => int.tryParse(e) ?? 0).toList();
    final pb = b.split('.').map((e) => int.tryParse(e) ?? 0).toList();
    for (var i = 0; i < 3; i++) {
      final x = i < pa.length ? pa[i] : 0;
      final y = i < pb.length ? pb[i] : 0;
      if (x != y) return x < y ? -1 : 1;
    }
    return 0;
  }
}
