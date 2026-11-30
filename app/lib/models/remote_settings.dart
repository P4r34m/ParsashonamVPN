/// تنظیمات ریموت که از GET /api/v1/settings می‌آید.
class RemoteSettings {
  RemoteSettings({
    required this.minVersion,
    required this.latestVersion,
    required this.forceUpdate,
    required this.updateUrl,
    required this.adsEnabled,
    required this.bannerId,
    required this.interstitialId,
    required this.rewardedId,
    required this.announcementEnabled,
    required this.announcementText,
    this.announcementImageUrl,
    this.entryBannerEnabled = false,
    this.entryBannerText,
    this.entryBannerImageUrl,
    required this.maintenanceEnabled,
    required this.maintenanceMessage,
    required this.configRotationId,
  });

  final String minVersion;
  final String latestVersion;
  final bool forceUpdate;
  final String? updateUrl;

  final bool adsEnabled;
  final String? bannerId;
  final String? interstitialId;
  final String? rewardedId;

  final bool announcementEnabled;
  final String? announcementText;
  final String? announcementImageUrl;

  final bool entryBannerEnabled;
  final String? entryBannerText;
  final String? entryBannerImageUrl;
  bool get hasEntryBanner => entryBannerEnabled && ((entryBannerText?.isNotEmpty ?? false) || entryBannerImageUrl != null);

  static String? _imageUrl(Object? value) {
    if (value is! String) return null;
    final uri = Uri.tryParse(value.trim());
    if (uri == null || !uri.isScheme('https') || uri.host.isEmpty || uri.userInfo.isNotEmpty) return null;
    return uri.toString();
  }

  final bool maintenanceEnabled;
  final String? maintenanceMessage;

  final int configRotationId;

  factory RemoteSettings.fromJson(Map<String, dynamic> j) {
    final ads = (j['ads'] as Map?) ?? const {};
    final ann = (j['announcement'] as Map?) ?? const {};
    final entry = (j['entry_banner'] as Map?) ?? const {};
    final mnt = (j['maintenance'] as Map?) ?? const {};
    return RemoteSettings(
      minVersion: j['min_version'] as String? ?? '1.0.0',
      latestVersion: j['latest_version'] as String? ?? '1.0.0',
      forceUpdate: j['force_update'] as bool? ?? false,
      updateUrl: j['update_url'] as String?,
      adsEnabled: ads['enabled'] as bool? ?? false,
      bannerId: ads['banner_id'] as String?,
      interstitialId: ads['interstitial_id'] as String?,
      rewardedId: ads['rewarded_id'] as String?,
      announcementEnabled: ann['enabled'] as bool? ?? false,
      announcementText: (ann['text'] as String?)?.trim(),
      announcementImageUrl: _imageUrl(ann['image_url']),
      entryBannerEnabled: entry['enabled'] == true,
      entryBannerText: (entry['text'] as String?)?.trim(),
      entryBannerImageUrl: _imageUrl(entry['image_url']),
      maintenanceEnabled: mnt['enabled'] as bool? ?? false,
      maintenanceMessage: mnt['message'] as String?,
      configRotationId: j['config_rotation_id'] as int? ?? 1,
    );
  }

  static RemoteSettings defaults() => RemoteSettings(
        minVersion: '1.0.0',
        latestVersion: '1.0.0',
        forceUpdate: false,
        updateUrl: null,
        adsEnabled: false,
        bannerId: null,
        interstitialId: null,
        rewardedId: null,
        announcementEnabled: false,
        announcementText: null,
        maintenanceEnabled: false,
        maintenanceMessage: null,
        configRotationId: 1,
      );
}
