/// استثناهای نوع‌دار مرزهای اپ (شبکه/رمزنگاری/دستگاه/VPN).
///
/// چرا نوع‌دار و نه StateError با متن؟ نگاشت به پیام کاربر نباید به تطبیق رشته
/// وابسته باشد: متن استثنا عوض می‌شود و نگاشت بی‌صدا به «خطای ناشناخته» می‌افتد
/// (همان اتفاقی که برای «unknown key_id» پیش آمد). هیچ‌کدام از این‌ها متنی برای
/// کاربر ندارند؛ فقط [AppFailure.from] آن‌ها را به پیام ترجمه می‌کند.
library;

/// پاسخ /configs یا /enroll از نظر ساختار چه مشکلی داشت.
enum ProtocolFault {
  /// پاسخ اصلاً پاکت/JSON ما نبود (خالی، کوتاه، یا صفحه‌ی HTML).
  notOurs,

  /// نسخه‌ی پاکت را این اپ نمی‌شناسد → سرور جلوتر است.
  unsupportedVersion,

  /// key_id در manifest این نسخه نیست → سرور کلید را چرخانده.
  unknownKey,

  /// tag رمزنگاری رد شد (کلید اشتباه یا دست‌کاری در مسیر).
  decryptFailed,

  /// رمزگشایی شد ولی محتوای داخلش قابل استفاده نبود.
  badPayload,
}

class ConfigProtocolException implements Exception {
  const ConfigProtocolException(this.fault, {this.networkPage = false, this.detail});

  final ProtocolFault fault;

  /// پاسخ یک صفحه‌ی وب بود (پورتال ورود وای‌فای، صفحه‌ی فیلترینگ، پروکسی)،
  /// نه پاسخ سرور ما.
  final bool networkPage;

  final String? detail;

  @override
  String toString() => 'ConfigProtocolException(${fault.name}'
      '${networkPage ? ', page' : ''}): ${detail ?? '-'}';
}

/// کلید امضای دستگاه (StrongBox/TEE) ساخته یا استفاده نشد.
class DeviceKeyException implements Exception {
  const DeviceKeyException(this.cause);
  final Object? cause;
  @override
  String toString() => 'DeviceKeyException: $cause';
}

/// FlutterSecureStorage خوانده/نوشته نشد (مثلاً بعد از بازیابی بکاپ روی گوشی دیگر).
class SecureStorageException implements Exception {
  const SecureStorageException(this.cause);
  final Object? cause;
  @override
  String toString() => 'SecureStorageException: $cause';
}

/// توکن Play Integrity گرفته نشد (سرویس گوگل در دسترس/نصب نیست).
class IntegrityException implements Exception {
  const IntegrityException(this.cause);
  final Object? cause;
  @override
  String toString() => 'IntegrityException: $cause';
}

enum VpnFault {
  /// کاربر دیالوگ مجوز VPN را رد کرد (یا اپ VPN دیگری «همیشه روشن» است).
  permissionDenied,

  /// لینک کانفیگ سرور قابل parse نبود.
  badConfig,
  unencrypted,
  noSelectedApps,

  /// هسته یا سرویس VPN بالا نیامد.
  startFailed,

  /// در مهلت معین به «متصل» نرسید (هسته بی‌صدا مرد).
  startTimeout,

  /// قطع اتصال انجام نشد.
  stopFailed,

  /// کاربر خودش حین اتصال لغو کرد — پیامی لازم نیست.
  cancelled,
}

class VpnException implements Exception {
  const VpnException(this.fault, [this.cause]);
  final VpnFault fault;
  final Object? cause;
  @override
  String toString() => 'VpnException(${fault.name}): ${cause ?? '-'}';
}
