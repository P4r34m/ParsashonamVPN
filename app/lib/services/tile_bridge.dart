import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

/// پل به تایل Quick Settings (فقط اندروید).
///
/// تایل در پروسه‌ی اپ اجرا می‌شود ولی ممکن است engine فلاتر اصلاً بالا نباشد؛
/// برای همین آخرین سرور و آینه‌ی وضعیت در SharedPreferences سمت Kotlin نگه
/// داشته می‌شوند و اینجا فقط آن‌ها را به‌روز می‌کنیم.
///
/// همه‌ی متدها fail-soft هستند: نبودِ کانال یا پلتفرم غیراندروید نباید
/// جریان اتصال را بشکند.
class TileBridge {
  const TileBridge._();

  static const MethodChannel _channel = MethodChannel('freevpn/tile');

  static bool get _supported => !kIsWeb && Platform.isAndroid;

  static Future<bool> otherVpnActive() async {
    if (!_supported) return false;
    try {
      return await _channel.invokeMethod<bool>('otherVpnActive') ?? false;
    } on MissingPluginException {
      return false;
    } on PlatformException {
      return false;
    }
  }

  /// کانفیگ کامل آخرین سرور را ذخیره می‌کند تا تایل بتواند بدون باز شدن اپ
  /// دوباره وصل شود. [config] باید همان JSON نهایی باشد که به هسته داده می‌شود.
  static Future<void> saveLastServer({
    required String remark,
    required String config,
    required bool premium,
    List<String> blockedApps = const [],
    List<String> bypassSubnets = const [],
  }) async {
    if (!_supported) return;
    try {
      await _channel.invokeMethod<void>('saveLastServer', {
        'remark': remark,
        'config': config,
        'premium': premium,
        'blockedApps': blockedApps,
        'bypassSubnets': bypassSubnets,
      });
    } catch (e) {
      debugPrint('[tile] saveLastServer ناموفق: $e');
    }
  }

  /// آخرین سرور را فراموش می‌کند (وقتی دیگر در فهرست تازه نیست، مثلاً بعد از
  /// چرخش UUIDها). وگرنه تایل با کانفیگ مرده وصل می‌شد: «متصل» ولی بدون داده.
  static Future<void> clearLastServer() async {
    if (!_supported) return;
    try {
      await _channel.invokeMethod<void>('clearLastServer');
    } catch (e) {
      debugPrint('[tile] clearLastServer ناموفق: $e');
    }
  }

  /// آینه‌ی وضعیت برای وقتی که شید باز است ولی اپ در پیش‌زمینه نیست.
  /// مقادیر مجاز: DISCONNECTED / CONNECTING / CONNECTED.
  static Future<void> setState(String state) async {
    if (!_supported) return;
    try {
      await _channel.invokeMethod<void>('setState', {'state': state});
    } catch (_) {
      // وضعیت آینه صرفاً کمکی است؛ شکستش بی‌اهمیت است
    }
  }

  /// اکشنی که تایل موقع باز کردن اپ صف کرده (یک‌بارمصرف).
  static Future<String?> consumePendingAction() async {
    if (!_supported) return null;
    try {
      return await _channel.invokeMethod<String>('consumePendingAction');
    } catch (_) {
      return null;
    }
  }

  /// زبان بومی اپ در اندروید را هم‌راستا با انتخاب داخل اپ می‌کند تا تایل و
  /// نوتیفیکیشن (که بیرون از فلاتر رندر می‌شوند) هم به همان زبان باشند.
  /// [languageCode] برابر null یعنی «زبان سیستم».
  static Future<void> setAppLocale(String? languageCode) async {
    if (!_supported) return;
    try {
      await _channel.invokeMethod<void>('setAppLocale', {'tag': languageCode});
    } catch (e) {
      debugPrint('[locale] setAppLocale ناموفق: $e');
    }
  }

  /// دیالوگ سیستمی افزودن تایل به شید (اندروید ۱۳+). false یعنی پشتیبانی نمی‌شود.
  static Future<bool> requestAddTile() async {
    if (!_supported) return false;
    try {
      return await _channel.invokeMethod<bool>('requestAddTile') ?? false;
    } catch (e) {
      debugPrint('[tile] requestAddTile ناموفق: $e');
      return false;
    }
  }
}
