import 'package:flutter/foundation.dart' show debugPrint, defaultTargetPlatform, TargetPlatform;
import 'package:flutter/services.dart';

/// شناسه‌ی پایدارِ نصب برای ثبت‌نام — هشِ ANDROID_ID که سمت نیتیو ساخته می‌شود.
///
/// سرور با آن کاربرِ پنلِ قبلیِ همین گوشی را بعد از پاک کردن داده یا نصبِ دوباره
/// پیدا می‌کند؛ وگرنه هر نصبِ دوباره سهمیه‌ی کاملِ تازه می‌گرفت. شکستش بی‌صداست:
/// ثبت‌نام بدون آن هم کار می‌کند.
class InstallId {
  static const _channel = MethodChannel('freevpn/strongbox');

  static Future<String?> get() async {
    if (defaultTargetPlatform != TargetPlatform.android) return null;
    try {
      final id = await _channel.invokeMethod<String>('installId');
      return (id == null || id.isEmpty) ? null : id;
    } catch (e) {
      debugPrint('[enroll] installId ناموفق: $e');
      return null;
    }
  }
}
