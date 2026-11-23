/// وضعیت سهمیه‌ی دستگاه، آینه‌ی POST /api/v1/quota.
///
/// حقیقتِ سهمیه روی پنل است؛ این فقط برای نمایش است. هیچ کانفیگ یا لینک سابی
/// در این پاسخ نیست.
class QuotaStatus {
  const QuotaStatus({
    required this.enabled,
    required this.available,
    required this.subVersion,
    this.status,
    this.usedBytes = 0,
    this.limitBytes,
    this.remainingBytes,
    this.usagePercent = 0,
    this.expiresAt,
    this.rewardBytes = 0,
    this.adsLeftToday,
  });

  /// پنل در سرور روشن است؟ خاموش = سرورهای دستی، بدون سهمیه.
  final bool enabled;

  /// پنل الان جواب داد؟ false = «نامعلوم»، نه «تمام شده».
  final bool available;

  /// با هر چرخش لینک بالا می‌رود؛ یعنی کانفیگ‌های فعلی مرده‌اند.
  final int subVersion;

  /// active | on_hold | limited | expired | disabled
  final String? status;
  final int usedBytes;

  /// null = نامحدود
  final int? limitBytes;
  final int? remainingBytes;
  final int usagePercent;
  final DateTime? expiresAt;

  /// حجمِ هر تبلیغ؛ صفر = این قابلیت خاموش است.
  final int rewardBytes;

  /// null = بی‌سقف
  final int? adsLeftToday;

  bool get isUnlimited => limitBytes == null;
  bool get isExhausted => status == 'limited';
  bool get isOnHold => status == 'on_hold';
  bool get isActive => status == 'active' || status == 'on_hold';

  /// منقضی (بدون تمدید) یا غیرفعال‌شده توسط ادمین — تبلیغ هم کمکی نمی‌کند.
  bool get isInactive => status != null && !isActive && !isExhausted;
  bool get canWatchAd =>
      enabled && available && !isInactive && rewardBytes > 0 && (adsLeftToday == null || adsLeftToday! > 0);

  factory QuotaStatus.fromJson(Map<String, dynamic> j) {
    final q = j['quota'] is Map ? (j['quota'] as Map).cast<String, dynamic>() : const <String, dynamic>{};
    final ads = j['ads'] is Map ? (j['ads'] as Map).cast<String, dynamic>() : const <String, dynamic>{};
    int? asInt(Object? v) => v is num ? v.toInt() : null;

    return QuotaStatus(
      enabled: j['enabled'] == true,
      available: j['available'] == true,
      subVersion: asInt(j['sub_version']) ?? 0,
      status: q['status'] as String?,
      usedBytes: asInt(q['used_bytes']) ?? 0,
      limitBytes: asInt(q['limit_bytes']),
      remainingBytes: asInt(q['remaining_bytes']),
      usagePercent: asInt(q['usage_percent']) ?? 0,
      expiresAt: q['expires_at'] is String ? DateTime.tryParse(q['expires_at'] as String) : null,
      rewardBytes: asInt(ads['reward_bytes']) ?? 0,
      adsLeftToday: asInt(ads['left_today']),
    );
  }
}
