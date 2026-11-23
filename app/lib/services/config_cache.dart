import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../security/secure_config_client.dart';

/// آخرین فهرست سرورهایی که با موفقیت از سرور گرفته شد، به‌علاوه‌ی زمانش.
@immutable
class CachedConfigs {
  const CachedConfigs(this.servers, this.savedAt);

  final List<VpnServerConfig> servers;
  final DateTime savedAt;
}

/// کشِ آفلاینِ کانفیگ‌ها، تا قطع شدن ارتباط با بک‌اند کاربر را از اتصال محروم نکند.
///
/// چرا کشِ رمزگشایی‌شده و نه پاکتِ رمزنگاری‌شده: پاکت با یک کلید موقتِ سمت
/// کلاینت (در هر درخواست تازه) باز می‌شود و آن کلید پس از همان درخواست دور ریخته
/// می‌شود، پس پاکتِ ذخیره‌شده بعداً دیگر باز نمی‌شود.
///
/// ذخیره در FlutterSecureStorage است که روی اندروید با کلیدی در Keystore
/// رمزنگاری می‌شود، پس روی دیسک به‌صورت متن خام نیست. خطر افزوده‌ی واقعی کم است:
/// همین کانفیگ‌ها هنگام اتصال به هر حال روی دستگاه‌اند، و آنچه واقعاً سهمیه را
/// اجرا می‌کند پنل است نه مخفی ماندنِ کانفیگ.
class ConfigCache {
  const ConfigCache._();

  static const _key = 'config_cache_v1';
  static const _storage = FlutterSecureStorage();

  static Future<void> save(List<VpnServerConfig> servers) async {
    if (servers.isEmpty) return; // فهرست خالی را جایگزینِ یک کشِ سالم نکن
    try {
      await _storage.write(
        key: _key,
        value: jsonEncode({
          'saved_at': DateTime.now().toUtc().toIso8601String(),
          'servers': servers.map((s) => s.toJson()).toList(),
        }),
      );
    } catch (e) {
      debugPrint('[cache] ذخیره ناموفق: $e');
    }
  }

  static Future<CachedConfigs?> load() async {
    try {
      final raw = await _storage.read(key: _key);
      if (raw == null || raw.isEmpty) return null;

      final data = jsonDecode(raw) as Map<String, dynamic>;
      final list = (data['servers'] as List? ?? const [])
          .whereType<Map>()
          .map((m) => VpnServerConfig.fromJson(Map<String, dynamic>.from(m)))
          .toList();
      if (list.isEmpty) return null;

      final savedAt = DateTime.tryParse(data['saved_at'] as String? ?? '')?.toLocal() ??
          DateTime.fromMillisecondsSinceEpoch(0);
      return CachedConfigs(list, savedAt);
    } catch (e) {
      // کشِ خراب نباید اپ را از کار بیندازد؛ مثل «کشی نداریم» رفتار کن
      debugPrint('[cache] خواندن ناموفق: $e');
      return null;
    }
  }

  static Future<void> clear() async {
    try {
      await _storage.delete(key: _key);
    } catch (_) {}
  }
}
