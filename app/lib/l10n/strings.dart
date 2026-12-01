import 'package:flutter/widgets.dart';

/// متن‌های اپ به تفکیک زبان.
///
/// عمداً به‌جای ARB و codegen، یک کلاس با فیلدهای نهایی است: اگر ترجمه‌ای جا
/// بیفتد پروژه کامپایل نمی‌شود، و تعویض زبان در زمان اجرا هیچ مرحله‌ی تولید
/// کدی لازم ندارد.
///
/// قاعده‌ی خطاها: هیچ فیلدی نباید `Object error` بگیرد و آن را در متن بگذارد.
/// سه فرمت‌کننده‌ی قدیمی (updateError / errConnectFailed / errConfigFetch)
/// دقیقاً همان مسیری بودند که «DioException … 127.0.0.1» را روی صفحه آوردند و
/// حذف شدند تا دوباره قابل استفاده نباشند.
@immutable
class S {
  const S({
    required this.connected,
    required this.connecting,
    required this.disconnected,
    required this.connectionUsage,
    required this.latency,
    required this.noResponse,
    required this.measureAgain,
    required this.fastest,
    required this.manualPick,
    required this.chooseServer,
    required this.autoFastest,
    required this.pingTest,
    required this.directProbeHint,
    required this.noServers,
    required this.settingsTitle,
    required this.version,
    required this.refetchConfigs,
    required this.configsUpdated,
    required this.addTile,
    required this.addTileSubtitle,
    required this.addTileRequested,
    required this.addTileUnsupported,
    required this.language,
    required this.diagnostics,
    required this.copyReport,
    required this.reportCopied,
    required this.externalVpnTitle,
    required this.externalVpnHint,
    required this.checkVpn,
    required this.continueWithVpn,
    required this.vpnStillOn,
    required this.vpnCheckFailed,
    required this.shareApp,
    required this.shareApk,
    required this.shareLink,
    required this.shareNoLink,
    required this.shareFailed,
    required this.shareSplit,
    required this.languageSystem,
    required this.updateAvailable,
    required this.updateRequired,
    required this.updateAction,
    required this.retry,
    required this.maintenanceTitle,
    required this.maintenanceDefault,
    required this.errNoServer,
    required this.errVpnPermission,
    required this.errPremiumNeedsAd,
    required this.errOffline,
    required this.errHostNotFound,
    required this.errServerRefused,
    required this.errServerUnreachable,
    required this.errConnectTimeout,
    required this.errTimeout,
    required this.errConnectionDropped,
    required this.errCaptivePortal,
    required this.errInsecureConnection,
    required this.errIdentityMismatch,
    required this.errClockWrong,
    required this.errUnauthorized,
    required this.errDeviceRejected,
    required this.errAccessDenied,
    required this.errRateLimited,
    required this.errServiceUnavailable,
    required this.errServerError,
    required this.errAppOutOfSync,
    required this.errInvalidResponse,
    required this.errOutdatedApp,
    required this.errDeviceKey,
    required this.errSecureStorage,
    required this.errIntegrityUnavailable,
    required this.errCryptoUnavailable,
    required this.errAppDamaged,
    required this.errAllServersSilent,
    required this.errBadServerConfig,
    required this.errConnectFailedShort,
    required this.errVpnNoTraffic,
    required this.errVpnDropped,
    required this.errDisconnectFailed,
    required this.errCannotOpenLink,
    required this.errUnknown,
    required this.retryAction,
    required this.chooseAnotherServer,
    required this.loadFailedTitle,
    required this.errorCode,
    required this.disconnectAction,
    required this.staleBanner,
    required this.staleBannerBecause,
    required this.staleUnknownAge,
    required this.justNow,
    required this.minutesAgo,
    required this.hoursAgo,
    required this.daysAgo,
    required this.refreshKeptOldList,
    required this.errQuotaExhausted,
    required this.errSubscriptionInactive,
    required this.errDeviceDisabled,
    required this.quotaUsed,
    required this.quotaLeft,
    required this.quotaUnlimited,
    required this.quotaTitle,
    required this.lowQuota,
    required this.lowTime,
    required this.lowQuotaAndTime,
    required this.quotaTotalLabel,
    required this.quotaUsedLabel,
    required this.quotaLeftLabel,
    required this.quotaNotProvided,
    required this.quotaUnavailable,
    required this.quotaNoExpiry,
    required this.quotaExpiresIn,
    required this.quotaOnHold,
    required this.quotaExhaustedTitle,
    required this.quotaInactiveTitle,
    required this.badgePublic,
    required this.badgePersonal,
    required this.pingNoConnect,
    required this.watchAdForData,
    required this.adsLeftToday,
    required this.adsCapReached,
    required this.adRewardAdded,
    required this.adRewardPending,
    required this.adNotFinished,
    required this.adUnavailable,
    required this.bytes,
  });

  // --- وضعیت اتصال ---
  final String connected;
  final String connecting;
  final String disconnected;
  final String Function(String total) connectionUsage;
  final String latency;
  final String noResponse;
  final String measureAgain;

  // --- انتخاب سرور ---
  final String fastest;
  final String manualPick;
  final String chooseServer;
  final String autoFastest;
  final String pingTest;
  final String directProbeHint;
  final String noServers;

  // --- تنظیمات ---
  final String settingsTitle;
  final String version;
  final String refetchConfigs;
  final String configsUpdated;
  final String addTile;
  final String addTileSubtitle;
  final String addTileRequested;
  final String addTileUnsupported;
  final String language;
  final String diagnostics;
  final String copyReport;
  final String reportCopied;
  final String externalVpnTitle;
  final String externalVpnHint;
  final String checkVpn;
  final String continueWithVpn;
  final String vpnStillOn;
  final String vpnCheckFailed;
  final String shareApp;
  final String shareApk;
  final String shareLink;
  final String shareNoLink;
  final String shareFailed;
  final String shareSplit;
  final String languageSystem;

  // --- گیت‌های بروزرسانی و نگهداری ---
  final String updateAvailable;
  final String updateRequired;
  final String updateAction;
  final String retry;
  final String maintenanceTitle;
  final String maintenanceDefault;

  // --- خطاها (همه از FailureKind می‌آیند؛ هیچ‌کدام متن فنی نمی‌گیرد) ---
  final String errNoServer;
  final String errVpnPermission;
  final String errPremiumNeedsAd;

  // شبکه
  final String errOffline;
  final String errHostNotFound;
  final String errServerRefused;
  final String errServerUnreachable;
  final String errConnectTimeout;
  final String errTimeout;
  final String errConnectionDropped;
  final String errCaptivePortal;
  final String errInsecureConnection;
  final String errIdentityMismatch;

  // پاسخ سرور
  final String errClockWrong;
  final String errUnauthorized;
  final String errDeviceRejected;
  final String errAccessDenied;

  /// null = Retry-After نیامد
  final String Function(int? seconds) errRateLimited;
  final String errServiceUnavailable;
  final String errServerError;
  final String errAppOutOfSync;
  final String errInvalidResponse;
  final String errOutdatedApp;

  // دستگاه
  final String errDeviceKey;
  final String errSecureStorage;
  final String errIntegrityUnavailable;
  final String errCryptoUnavailable;
  final String errAppDamaged;

  // VPN
  final String errAllServersSilent;
  final String errBadServerConfig;
  final String errConnectFailedShort;
  final String errVpnNoTraffic;
  final String errVpnDropped;
  final String errDisconnectFailed;

  final String errCannotOpenLink;
  final String errUnknown;

  // دکمه‌ها و قالب‌ها
  final String retryAction;
  final String chooseAnotherServer;
  final String loadFailedTitle;

  /// کد کوتاه برای پشتیبانی؛ کد داخل ایزوله‌ی LTR است تا وسط متن فارسی جابه‌جا نشود.
  final String Function(String code) errorCode;

  /// دکمه‌ی داخل نوتیفیکیشنِ VPN
  final String disconnectAction;

  // --- کش آفلاین ---
  final String Function(String age) staleBanner;
  final String Function(String age, String reason) staleBannerBecause;
  final String staleUnknownAge;
  final String justNow;
  final String Function(int n) minutesAgo;
  final String Function(int n) hoursAgo;
  final String Function(int n) daysAgo;
  final String refreshKeptOldList;

  // ---- سهمیه و «حجم در ازای تبلیغ»
  final String errQuotaExhausted;
  final String errSubscriptionInactive;
  final String errDeviceDisabled;
  final String Function(String used, String total) quotaUsed;
  final String Function(String left) quotaLeft;
  final String quotaUnlimited;
  final String quotaTitle;
  final String lowQuota;
  final String lowTime;
  final String lowQuotaAndTime;
  final String quotaTotalLabel;
  final String quotaUsedLabel;
  final String quotaLeftLabel;
  final String quotaNotProvided;
  final String quotaUnavailable;
  final String quotaNoExpiry;
  final String Function(Duration remaining) quotaExpiresIn;
  final String quotaOnHold;
  final String quotaExhaustedTitle;
  final String quotaInactiveTitle;

  // ---- برچسبِ سرور و پینگ
  final String badgePublic;
  final String badgePersonal;
  final String pingNoConnect;
  final String Function(String amount) watchAdForData;
  final String Function(int n) adsLeftToday;
  final String adsCapReached;
  final String Function(String amount) adRewardAdded;
  final String adRewardPending;
  final String adNotFinished;
  final String adUnavailable;
  final String Function(int bytes) bytes;

  /// «۲ ساعت پیش» از روی زمانِ آخرین دریافت موفق.
  String ago(DateTime? at) {
    if (at == null || at.millisecondsSinceEpoch == 0) return staleUnknownAge;
    final d = DateTime.now().difference(at);
    if (d.inMinutes < 1) return justNow;
    if (d.inMinutes < 60) return minutesAgo(d.inMinutes);
    if (d.inHours < 24) return hoursAgo(d.inHours);
    return daysAgo(d.inDays);
  }

  static S of(BuildContext context) =>
      Localizations.of<S>(context, S) ?? en;

  // ------------------------------------------------------------------ فارسی

  String get updateDownloadInfo => this == S.fa
      ? 'برای دانلود نسخهٔ جدید، دکمهٔ زیر را بزنید.\nپس از دانلود، نصب را تأیید کنید.'
      : 'Tap the button below to download the update.\nAfter downloading, confirm installation.';
  String get supportTitle => this == S.fa ? 'چت با پشتیبانی' : 'Support chat';
  String get reportAndChat => this == S.fa ? 'گزارش مشکل – چت با پشتیبانی' : 'Report a problem – chat with support';
  String get tutorials => this == S.fa ? 'آموزش‌ها' : 'Tutorials';
  String get noTutorials => this == S.fa ? 'هنوز آموزشی منتشر نشده است.' : 'No tutorials have been published yet.';
  String get tutorialListError => this == S.fa ? 'فهرست آموزش‌ها دریافت نشد.' : 'Could not load tutorials.';
  String get tutorialPlayError => this == S.fa ? 'ویدیو در دسترس نیست.' : 'This video is unavailable.';
  String get moreTutorials => this == S.fa ? 'آموزش‌های بیشتر' : 'More tutorials';
  String get routingTitle => this == S.fa ? 'مسیریابی برنامه‌ها' : 'Per-app routing';
  String get routingSave => this == S.fa ? 'ذخیره' : 'Save';
  String get routingOff => this == S.fa ? 'خاموش' : 'Off';
  String get routingOffHint => this == S.fa ? 'VPN طبق روال عادی برای همهٔ برنامه‌ها وصل می‌شود.' : 'Use the normal VPN connection for all apps.';
  String get routingOnlyHint => this == S.fa ? 'فقط برنامه‌هایی که انتخاب می‌کنید از VPN استفاده می‌کنند. حداقل یک برنامه انتخاب کنید.' : 'Only selected apps use the VPN. Select at least one app.';
  String get routingBypassHint => this == S.fa ? 'برنامه‌هایی که انتخاب می‌کنید مستقیم به اینترنت وصل می‌شوند. بقیه از VPN استفاده می‌کنند.' : 'Selected apps connect directly to the internet. Other apps use the VPN.';
  String get routingSearch => this == S.fa ? 'جست‌وجوی نام برنامه یا بسته' : 'Search by app or package name';
  String get routingEmpty => this == S.fa ? 'برنامه‌ای پیدا نشد.' : 'No apps found.';
  String get routingMissing => this == S.fa ? 'اکنون در فهرست گوشی نیست' : 'Currently unavailable on this device';
  String get routingSaved => this == S.fa ? 'ذخیره شد. از اتصال بعدی اعمال می‌شود.' : 'Saved. Applies the next time the VPN connects.';
  String get routingNeedApp => this == S.fa ? 'در تنظیمات مسیریابی برنامه‌ها، حداقل یک برنامهٔ نصب‌شده برای OnlyApp انتخاب کنید.' : 'In per-app routing settings, select at least one installed app for OnlyApp.';
  String get privacyTitle => this == S.fa ? 'حریم خصوصی' : 'Privacy';
  String get privacySummary => this == S.fa
      ? 'برای مدیریت اشتراک، اپ شناسهٔ دستگاهِ مخصوص این برنامه، نسخهٔ نصب‌شده و درخواست‌های سرویس را به سرور Parsashonam VPN می‌فرستد. پیام‌های چت در تاریخچهٔ پشتیبانی ذخیره می‌شوند و تیم پشتیبانی در پنل و تلگرام آن‌ها را می‌بیند. در صورت درخواست لاگ، پیش از ارسال می‌توانید متن گزارش را ببینید و دربارهٔ ارسال تصمیم بگیرید. اگر تبلیغات فعال باشد، ارائه‌دهندهٔ تبلیغات Google AdMob است.'
      : 'To manage your subscription, the app sends an app-specific device identifier, the installed version and service requests to the Parsashonam VPN server. Chat messages are stored in support history and are visible to support staff in the web panel and Telegram. When support asks for diagnostics, you can review the report and choose whether to send it. When ads are enabled, they are provided by Google AdMob.';
  String get adPrivacy => this == S.fa ? 'انتخاب‌های حریم خصوصی تبلیغات' : 'Advertising privacy choices';
  String get usageChoice => this == S.fa ? 'ارسال آمار استفاده' : 'Share usage statistics';
  String get usageDetail => this == S.fa ? 'ارسال تعداد دفعات باز کردن برنامه و مدت حضور در آن به سرور اپ برای تحلیل استفاده.' : 'Send app opens and time spent in the app to the app server for usage analytics.';
  String get preferenceSaveError => this == S.fa ? 'تنظیمات ذخیره نشد. دوباره تلاش کنید.' : 'Could not save your preference. Try again.';
  String get unencryptedTunnel => this == S.fa ? 'این کانفیگ رمزنگاری امن ندارد. کانفیگ دیگری انتخاب کنید.' : 'This configuration does not provide secure encryption. Choose another configuration.';
  String get diagnosticRequest => this == S.fa ? 'درخواست گزارش عیب‌یابی' : 'Diagnostic report request';
  String diagnosticPurpose(String levels) => this == S.fa
      ? 'پشتیبانی برای بررسی مشکل اتصال شما، رویدادهای «$levels» را از ۲۴ ساعت اخیر Parsashonam VPN درخواست کرده است.'
      : 'To investigate your connection problem, support is requesting $levels events from the past 24 hours in Parsashonam VPN.';
  String get diagnosticReview => this == S.fa ? 'مشاهدهٔ گزارش' : 'Review report';
  String get diagnosticConsent => this == S.fa
      ? 'با تأیید شما، همین متن در تاریخچهٔ گفت‌وگو می‌ماند و تیم پشتیبانی می‌تواند آن را در پنل و گروه پشتیبانی تلگرام ببیند.'
      : 'If you confirm, this exact text will be kept in this conversation and visible to the support team in their web panel and Telegram support group.';
  String get diagnosticApprove => this == S.fa ? 'تأیید و ارسال' : 'Confirm and send';
  String get diagnosticDecline => this == S.fa ? 'رد درخواست' : 'Decline request';
  String get diagnosticSent => this == S.fa ? 'گزارش ارسال شد' : 'Report sent';
  String get diagnosticDeclined => this == S.fa ? 'درخواست رد شد' : 'Request declined';
  String get diagnosticResponseFailed => this == S.fa ? 'پاسخ تأیید نشد. گفت‌وگو را تازه کنید و دوباره تلاش کنید.' : 'Delivery unconfirmed. Refresh the conversation and try again.';
  String get supportTeam => this == S.fa ? 'پشتیبانی' : 'Support';
  String get supportYou => this == S.fa ? 'شما' : 'You';
  String get supportEmpty => this == S.fa ? 'مشکلتان را بنویسید. پاسخ پشتیبانی را همین‌جا می‌بینید.' : 'Describe the problem. Replies from support appear here.';
  String get supportHint => this == S.fa ? 'پیام شما…' : 'Your message…';
  String get supportSend => this == S.fa ? 'ارسال پیام' : 'Send message';
  String get supportOlder => this == S.fa ? 'نمایش پیام‌های قبلی' : 'Show earlier messages';
  String get supportInvalid => this == S.fa ? 'پیام باید متن ساده و حداکثر ۳۰۰۰ نویسه باشد.' : 'Use plain text, up to 3,000 characters.';
  String get supportUnsent => this == S.fa ? 'ارسال تأیید نشد' : 'Delivery unconfirmed';
  String get supportLoadError => this == S.fa ? 'تاریخچه به‌روز نشد.' : 'Could not refresh the conversation.';
  String get supportSaveError => this == S.fa ? 'پیام روی گوشی ذخیره نشد. دوباره تلاش کنید.' : 'Could not save your message. Please try again.';
  String get entryBannerTitle => this == S.fa ? 'پیام هنگام ورود' : 'Announcement';
  String get imageLoadFailed => this == S.fa ? 'عکس بارگیری نشد.' : 'Image could not be loaded.';
  String get announcementImage => this == S.fa ? 'تصویر اطلاعیه' : 'Announcement image';
  String get logAll => this == S.fa ? 'همه' : 'All';
  String get logInfo => this == S.fa ? 'اطلاعات' : 'Info';
  String get logWarning => this == S.fa ? 'هشدار' : 'Warning';
  String get logError => this == S.fa ? 'خطا' : 'Error';
  String get noLogEvents => this == S.fa ? 'رویدادی برای نمایش نیست.' : 'No matching events.';
  String get shareReport => this == S.fa ? 'ارسال گزارش' : 'Share report';
  String get checkingUpdateSize => this == S.fa ? 'در حال بررسی حجم دانلود…' : 'Checking download size…';
  String get unknownUpdateSize => this == S.fa ? 'حجم دانلود مشخص نیست.' : 'Download size unavailable.';
  String updateSize(int bytes) {
    final mb = (bytes / 1000000).toStringAsFixed(1);
    if (this != S.fa) return 'Download size: $mb MB';
    final number = mb.replaceAll('.', '٫').replaceAllMapped(RegExp('[0-9]'), (m) => _faDigits(int.parse(m[0]!)));
    return 'حجم دانلود: $number مگابایت';
  }

  String get updateLater => this == S.fa ? 'بعداً' : 'Later';
  String get updateShort => this == S.fa ? 'آپدیت' : 'Update';
  String updateTitle(String? version) {
    if (version == null || version.isEmpty) return updateAvailable;
    if (this != S.fa) return 'Version $version is ready';
    final number = version.replaceAllMapped(RegExp(r'[0-9]'), (m) => _faDigits(int.parse(m[0]!)));
    return 'نسخهٔ $number آماده است';
  }

  static final S fa = S(
    connected: 'متصل',
    connecting: 'در حال اتصال…',
    disconnected: 'قطع',
    connectionUsage: (t) => 'مصرف این اتصال: $t',
    latency: 'تأخیر: ',
    noResponse: 'بدون پاسخ',
    measureAgain: 'اندازه‌گیری دوباره',
    fastest: 'سریع‌ترین',
    manualPick: 'انتخاب دستی',
    chooseServer: 'انتخاب سرور',
    autoFastest: 'انتخاب خودکار سریع‌ترین',
    pingTest: 'تست پینگ',
    directProbeHint: 'پینگ مستقیم برای بعضی سرورها در دسترس نیست.',
    noServers: 'سروری موجود نیست',
    settingsTitle: 'تنظیمات و درباره',
    version: 'نسخه',
    refetchConfigs: 'دریافت مجدد کانفیگ‌ها',
    configsUpdated: 'کانفیگ‌ها به‌روز شد',
    addTile: 'افزودن دکمه به منوی کشویی',
    addTileSubtitle: 'روشن/خاموش کردن VPN بدون باز کردن اپ',
    addTileRequested: 'درخواست افزودن ارسال شد',
    addTileUnsupported: 'در این نسخه‌ی اندروید باید دستی از ویرایش منوی کشویی اضافه کنی',
    language: 'زبان',
    diagnostics: 'گزارش عیب‌یابی',
    copyReport: 'کپی گزارش',
    reportCopied: 'گزارش کپی شد',
    externalVpnTitle: 'یک VPN دیگر روشن است',
    externalVpnHint: 'برای اندازه‌گیری دقیق پینگ، VPN دیگر را خاموش کن. بعد به همین صفحه برگرد یا «بررسی دوباره» را بزن.',
    checkVpn: 'بررسی دوباره',
    continueWithVpn: 'ادامه با VPN روشن',
    vpnStillOn: 'VPN دیگر هنوز روشن است.',
    vpnCheckFailed: 'وضعیت VPN مشخص نشد. می‌توانی ادامه بدهی.',
    shareApp: 'اشتراک‌گذاری برنامه',
    shareApk: 'ارسال فایل نصب (APK)',
    shareLink: 'ارسال لینک دانلود',
    shareNoLink: 'لینک دانلود هنوز منتشر نشده است.',
    shareFailed: 'اشتراک‌گذاری انجام نشد. دوباره تلاش کن.',
    shareSplit: 'این نصب چندبخشی است. از گزینهٔ ارسال لینک دانلود استفاده کن.',
    languageSystem: 'زبان سیستم',
    updateAvailable: 'نسخهٔ جدید آماده است',
    updateRequired: 'برای ادامه، نسخهٔ جدید را دانلود کنید.\nپس از دانلود، نصب را تأیید کنید.',
    updateAction: 'بروزرسانی',
    retry: 'تلاش مجدد',
    maintenanceTitle: 'در حال به‌روزرسانی سرویس',
    maintenanceDefault: 'لطفاً کمی بعد دوباره تلاش کنید.',
    errNoServer: 'فعلاً سروری برای اتصال در دسترس نیست. کمی بعد دوباره سر بزن.',
    errVpnPermission: 'برای اتصال، اجازه‌ی ساخت VPN لازم است. دوباره «اتصال» را بزن و '
        '«تأیید» را انتخاب کن. اگر اپ VPN دیگری روی «همیشه روشن» است، اول آن را خاموش کن.',
    errPremiumNeedsAd: 'برای اتصال به سرور ویژه باید تبلیغ را تا آخر ببینی.',
    errOffline: 'اینترنت وصل نیست. داده‌ی همراه یا وای‌فای را روشن کن و حالت هواپیما را خاموش کن.',
    errHostNotFound: 'این شبکه نشانی سرور ما را پیدا نمی‌کند. بین وای‌فای و داده‌ی همراه '
        'جابه‌جا شو و دوباره امتحان کن.',
    errServerRefused: 'سرور ما الان درخواستی نمی‌پذیرد. چند دقیقه‌ی دیگر دوباره امتحان کن.',
    errServerUnreachable: 'به سرور ما دسترسی نیست. چند دقیقه‌ی دیگر دوباره امتحان کن یا شبکه را عوض کن.',
    errConnectTimeout: 'اتصال به سرور ما برقرار نشد و زمانش تمام شد. شاید اینترنت کند است '
        'یا این شبکه دسترسی را بسته؛ شبکه را عوض کن و دوباره امتحان کن.',
    errTimeout: 'سرور ما دیر جواب داد. دوباره امتحان کن.',
    errConnectionDropped: 'ارتباط با سرور ما وسط کار قطع شد. ممکن است این شبکه جلوی آن را '
        'بگیرد؛ شبکه را عوض کن و دوباره امتحان کن.',
    errCaptivePortal: 'این شبکه اول ورود می‌خواهد (مثل وای‌فای هتل یا کافه). مرورگر را باز کن، '
        'وارد شو و دوباره امتحان کن.',
    errInsecureConnection: 'ارتباط امن با سرور ما برقرار نشد. اگر تاریخ و ساعت گوشی درست است، '
        'شبکه را عوض کن.',
    errIdentityMismatch: 'نتوانستیم مطمئن شویم که به سرور واقعی ما وصل شده‌ای، پس برای امنیتت '
        'اتصال را قطع کردیم. شبکه را عوض کن؛ اگر روی همه‌ی شبکه‌ها تکرار شد، اپ را بروزرسانی کن.',
    errClockWrong: 'تاریخ یا ساعت گوشی درست نیست. در تنظیمات گوشی «تاریخ و ساعت خودکار» را '
        'روشن کن و دوباره امتحان کن.',
    errUnauthorized: 'تأیید این گوشی انجام نشد. اپ را ببند و دوباره باز کن؛ اگر درست نشد، '
        'اپ را بروزرسانی کن.',
    errDeviceRejected: 'این گوشی از بررسی امنیتی رد شد، پس نمی‌توانیم برایش سرور بفرستیم. '
        'این معمولاً روی گوشی روت‌شده یا دست‌کاری‌شده، یا وقتی سرویس‌های گوگل‌پلی نصب یا '
        'به‌روز نیست پیش می‌آید.',
    errAccessDenied: 'سرور ما درخواست را از این شبکه نپذیرفت. شبکه را عوض کن و دوباره امتحان کن.',
    errRateLimited: (n) => n == null
        ? 'تلاش‌ها زیاد شد. یک دقیقه صبر کن و دوباره امتحان کن.'
        : 'تلاش‌ها زیاد شد. ${_faDigits(n)} ثانیه صبر کن و دوباره امتحان کن.',
    errServiceUnavailable: 'سرویس ما موقتاً در دسترس نیست. چند دقیقه‌ی دیگر دوباره امتحان کن.',
    errServerError: 'سرور ما به مشکل خورد. چند دقیقه‌ی دیگر دوباره امتحان کن.',
    errAppOutOfSync: 'این نسخه‌ی اپ با سرور ما هماهنگ نیست. اپ را بروزرسانی کن.',
    errInvalidResponse: 'پاسخ سرور ما قابل تأیید نبود و برای امنیتت کنار گذاشته شد. دوباره '
        'امتحان کن؛ اگر تکرار شد، اپ را بروزرسانی کن.',
    errOutdatedApp: 'این نسخه‌ی اپ قدیمی شده است. برای ادامه اپ را بروزرسانی کن.',
    errDeviceKey: 'حافظه‌ی امن گوشی برای کلید اپ جواب نداد. گوشی را یک‌بار خاموش و روشن کن '
        'و دوباره امتحان کن.',
    errSecureStorage: 'اطلاعات ذخیره‌شده‌ی اپ روی این گوشی خوانده نشد. اگر تکرار شد، از '
        'تنظیمات گوشی حافظه‌ی این اپ را پاک کن.',
    errIntegrityUnavailable: 'بررسی امنیتی گوگل روی این گوشی انجام نشد. مطمئن شو سرویس‌های '
        'گوگل‌پلی به‌روز است و دوباره امتحان کن.',
    errCryptoUnavailable: 'بخش امنیتی اپ روی این گوشی اجرا نشد. اپ را از لینک رسمی دوباره '
        'نصب کن؛ اگر باز هم تکرار شد، این گوشی پشتیبانی نمی‌شود.',
    errAppDamaged: 'فایل‌های این نسخه از اپ ناقص است. اپ را از لینک رسمی دوباره نصب کن.',
    errAllServersSilent: 'هیچ سروری جواب نداد. ممکن است اینترنت قطع باشد یا این شبکه '
        'سرورها را بسته باشد.',
    errBadServerConfig: 'تنظیمات این سرور خراب است و نمی‌شود با آن وصل شد. سرور دیگری انتخاب کن.',
    errConnectFailedShort: 'اتصال روی این سرور برقرار نشد. سرور دیگری را امتحان کن.',
    errVpnNoTraffic: 'وصل شدی، ولی از این سرور داده‌ای رد نمی‌شود. سرور دیگری را امتحان کن.',
    errVpnDropped: 'اتصال قطع شد. ممکن است اپ VPN دیگری جای آن را گرفته باشد یا گوشی برای '
        'صرفه‌جویی باتری آن را بسته باشد.',
    errDisconnectFailed: 'قطع اتصال انجام نشد. دوباره امتحان کن یا از دکمه‌ی «قطع اتصال» '
        'در اعلان استفاده کن.',
    errCannotOpenLink: 'لینک باز نشد. مطمئن شو مرورگری روی گوشی هست و دوباره امتحان کن.',
    errUnknown: 'مشکلی پیش‌بینی‌نشده پیش آمد. دوباره امتحان کن.',
    retryAction: 'تلاش دوباره',
    chooseAnotherServer: 'سرور دیگر',
    loadFailedTitle: 'فهرست سرورها دریافت نشد',
    errorCode: (c) => 'کد خطا: ${_ltr(c)}',
    disconnectAction: 'قطع اتصال',
    staleBanner: (age) =>
        'ارتباط با سرور برقرار نشد. این فهرست مربوط به $age است و ممکن است قدیمی باشد.',
    staleBannerBecause: (age, reason) => 'این فهرست مربوط به $age است و تازه نشد. $reason',
    staleUnknownAge: 'زمانی نامشخص',
    justNow: 'همین چند لحظه پیش',
    minutesAgo: (n) => '${_faDigits(n)} دقیقه پیش',
    hoursAgo: (n) => '${_faDigits(n)} ساعت پیش',
    daysAgo: (n) => '${_faDigits(n)} روز پیش',
    refreshKeptOldList: 'فهرست تازه نشد؛ همان فهرست قبلی نمایش داده می‌شود.',
    errQuotaExhausted: 'حجم اشتراکت تمام شده. با دیدن یک تبلیغ حجم رایگان بگیر.',
    errSubscriptionInactive: 'اشتراک این دستگاه الان فعال نیست.',
    errDeviceDisabled: 'دسترسی این دستگاه غیرفعال شده است.',
    quotaUsed: (used, total) => '$used از $total مصرف شده',
    quotaLeft: (left) => '$left باقی مانده',
    quotaUnlimited: 'حجم نامحدود',
    quotaTitle: 'وضعیت اشتراک',
    lowQuota: 'حجم کمی باقی مانده است.',
    lowTime: 'مهلت بسته رو به پایان است.',
    lowQuotaAndTime: 'حجم و مهلت بسته رو به پایان است.',
    quotaTotalLabel: 'حجم کل',
    quotaUsedLabel: 'مصرف‌شده',
    quotaLeftLabel: 'باقی‌مانده',
    quotaNotProvided: 'این سرویس اطلاعات سهمیه را ارائه نمی‌کند.',
    quotaUnavailable: 'اطلاعات سهمیه فعلاً در دسترس نیست.',
    quotaNoExpiry: 'بدون تاریخ انقضا',
    quotaExpiresIn: (remaining) => _formatExpiry(remaining, fa: true),
    quotaOnHold: 'دوره‌ات با اولین اتصال شروع می‌شود',
    quotaExhaustedTitle: 'حجمت تمام شد',
    quotaInactiveTitle: 'اشتراک فعال نیست',
    badgePublic: 'عمومی',
    badgePersonal: 'شخصی',
    pingNoConnect: 'اتصالِ واقعی برقرار نشد',
    watchAdForData: (amount) => 'دیدن تبلیغ و گرفتن $amount',
    adsLeftToday: (n) => '${_faDigits(n)} بار دیگر امروز',
    adsCapReached: 'سقف تبلیغ امروز پر شد؛ فردا دوباره سر بزن.',
    adRewardAdded: (amount) => '$amount به حجمت اضافه شد.',
    adRewardPending: 'پاداش در حال ثبت است و تا چند لحظه‌ی دیگر اضافه می‌شود.',
    adNotFinished: 'برای گرفتن پاداش، تبلیغ را تا آخر ببین.',
    adUnavailable: 'الان تبلیغی برای نمایش نیست. یک دقیقه دیگر امتحان کن.',
    bytes: (b) => _fmtBytes(b, fa: true),
  );

  // ----------------------------------------------------------------- انگلیسی

  static final S en = S(
    connected: 'Connected',
    connecting: 'Connecting…',
    disconnected: 'Disconnected',
    connectionUsage: (t) => 'This session: $t',
    latency: 'Latency: ',
    noResponse: 'No response',
    measureAgain: 'Measure again',
    fastest: 'Fastest',
    manualPick: 'Pick manually',
    chooseServer: 'Choose a server',
    autoFastest: 'Automatically picks the fastest',
    pingTest: 'Test ping',
    directProbeHint: 'Direct latency is unavailable for some servers.',
    noServers: 'No servers available',
    settingsTitle: 'Settings & about',
    version: 'Version',
    refetchConfigs: 'Fetch configs again',
    configsUpdated: 'Configs updated',
    addTile: 'Add quick settings tile',
    addTileSubtitle: 'Toggle the VPN without opening the app',
    addTileRequested: 'Request sent',
    addTileUnsupported: 'On this Android version, add it manually by editing quick settings',
    language: 'Language',
    diagnostics: 'Diagnostic log',
    copyReport: 'Copy report',
    reportCopied: 'Report copied',
    externalVpnTitle: 'Another VPN is on',
    externalVpnHint: 'For accurate ping results, turn off the other VPN. Then return here or tap “Check again”.',
    checkVpn: 'Check again',
    continueWithVpn: 'Continue with VPN on',
    vpnStillOn: 'The other VPN is still on.',
    vpnCheckFailed: 'Couldn’t check the VPN status. You can still continue.',
    shareApp: 'Share app',
    shareApk: 'Send APK file',
    shareLink: 'Send download link',
    shareNoLink: 'No download link has been published yet.',
    shareFailed: 'Couldn’t share the app. Please try again.',
    shareSplit: 'This installation has multiple parts. Use the download link instead.',
    languageSystem: 'System language',
    updateAvailable: 'An update is ready',
    updateRequired: 'Download the latest version to continue.\nAfter downloading, confirm installation.',
    updateAction: 'Update',
    retry: 'Try again',
    maintenanceTitle: 'Service under maintenance',
    maintenanceDefault: 'Please try again shortly.',
    errNoServer: 'No servers are available right now. Please check back a little later.',
    errVpnPermission: 'Connecting needs permission to set up a VPN. Tap Connect again and '
        'choose OK. If another VPN app is set to "Always-on", turn that off first.',
    errPremiumNeedsAd: 'Watch the ad to the end to use a premium server.',
    errOffline: "You're offline. Turn on mobile data or Wi-Fi, and make sure airplane mode is off.",
    errHostNotFound: "This network can't find our server. Try switching between Wi-Fi and "
        'mobile data, then try again.',
    errServerRefused: "Our server isn't accepting connections right now. Please try again in a few minutes.",
    errServerUnreachable: "Can't reach our server. Try again in a few minutes, or switch networks.",
    errConnectTimeout: 'Connecting to our server timed out. Your internet may be slow, or this '
        'network may be blocking it. Switch networks and try again.',
    errTimeout: 'Our server took too long to reply. Please try again.',
    errConnectionDropped: 'The connection to our server was cut off. This network may be '
        'interfering. Switch networks and try again.',
    errCaptivePortal: 'This network wants you to sign in first (like hotel or café Wi-Fi). '
        'Open your browser, sign in, then try again.',
    errInsecureConnection: "Couldn't set up a secure connection to our server. If your phone's "
        'date and time are correct, try another network.',
    errIdentityMismatch: "We couldn't confirm this was really our server, so we stopped the "
        'connection to keep you safe. Try another network; if it happens on every network, '
        'update the app.',
    errClockWrong: "Your phone's date or time is wrong. Turn on \"Automatic date & time\" in "
        'your phone settings, then try again.',
    errUnauthorized: "We couldn't verify this phone. Close and reopen the app; if that doesn't "
        'help, update it.',
    errDeviceRejected: "This phone didn't pass our security check, so we can't send it servers. "
        'This usually happens on rooted or modified phones, or when Google Play services is '
        'missing or out of date.',
    errAccessDenied: 'Our server refused the request from this network. Switch networks and try again.',
    errRateLimited: (n) => n == null
        ? 'Too many attempts. Please wait a minute and try again.'
        : 'Too many attempts. Please wait $n seconds and try again.',
    errServiceUnavailable: 'Our service is temporarily unavailable. Please try again in a few minutes.',
    errServerError: 'Our server ran into a problem. Please try again in a few minutes.',
    errAppOutOfSync: 'This version of the app is out of step with our server. Please update the app.',
    errInvalidResponse: "Our server's reply couldn't be verified, so it was discarded for your "
        'safety. Try again; if it keeps happening, update the app.',
    errOutdatedApp: 'This version of the app is out of date. Please update to continue.',
    errDeviceKey: "Your phone's secure key storage didn't respond. Restart your phone and try again.",
    errSecureStorage: "The app's saved data on this phone couldn't be read. If this keeps "
        "happening, clear this app's storage in your phone settings.",
    errIntegrityUnavailable: "Google's security check couldn't run on this phone. Make sure "
        'Google Play services is up to date, then try again.',
    errCryptoUnavailable: "The app's security component couldn't start on this phone. Reinstall "
        "the app from the official link; if it still happens, this phone isn't supported.",
    errAppDamaged: 'This copy of the app is incomplete. Please reinstall it from the official link.',
    errAllServersSilent: 'None of the servers answered. Your internet may be down, or this '
        'network may be blocking them.',
    errBadServerConfig: "This server's settings are broken, so it can't be used. Please choose another server.",
    errConnectFailedShort: "Couldn't connect to this server. Please try another server.",
    errVpnNoTraffic: 'Connected, but no data is getting through this server. Try another server.',
    errVpnDropped: 'The VPN disconnected. Another VPN app may have taken over, or your phone '
        'may have closed it to save battery.',
    errDisconnectFailed: "Couldn't turn off the VPN. Try again, or use the Disconnect button "
        'in the notification.',
    errCannotOpenLink: "Couldn't open the link. Make sure a web browser is installed, then try again.",
    errUnknown: 'Something unexpected went wrong. Please try again.',
    retryAction: 'Try again',
    chooseAnotherServer: 'Other server',
    loadFailedTitle: "Couldn't load servers",
    errorCode: (c) => 'Error code: $c',
    disconnectAction: 'Disconnect',
    staleBanner: (age) =>
        "Couldn't reach the server. This list is from $age and may be outdated.",
    staleBannerBecause: (age, reason) => "This list is from $age and couldn't be refreshed. $reason",
    staleUnknownAge: 'an unknown time',
    justNow: 'just now',
    minutesAgo: (n) => n == 1 ? '1 minute ago' : '$n minutes ago',
    hoursAgo: (n) => n == 1 ? '1 hour ago' : '$n hours ago',
    daysAgo: (n) => n == 1 ? '1 day ago' : '$n days ago',
    refreshKeptOldList: "Couldn't refresh — still showing the previous list.",
    errQuotaExhausted: 'Your data is used up. Watch an ad to get more for free.',
    errSubscriptionInactive: "This device's subscription isn't active right now.",
    errDeviceDisabled: 'Access for this device has been disabled.',
    quotaUsed: (used, total) => '$used of $total used',
    quotaLeft: (left) => '$left left',
    quotaUnlimited: 'Unlimited data',
    quotaTitle: 'Subscription',
    lowQuota: 'Your data is running low.',
    lowTime: 'Your plan expires soon.',
    lowQuotaAndTime: 'Your data and time are running low.',
    quotaTotalLabel: 'Total data',
    quotaUsedLabel: 'Used',
    quotaLeftLabel: 'Remaining',
    quotaNotProvided: 'This service does not report a data quota.',
    quotaUnavailable: 'Quota details are currently unavailable.',
    quotaNoExpiry: 'No expiry date',
    quotaExpiresIn: (remaining) => _formatExpiry(remaining, fa: false),
    quotaOnHold: 'Your period starts on your first connection',
    quotaExhaustedTitle: 'Your data is used up',
    quotaInactiveTitle: 'Subscription inactive',
    badgePublic: 'Public',
    badgePersonal: 'Personal',
    pingNoConnect: "A real connection couldn't be made",
    watchAdForData: (amount) => 'Watch an ad for $amount',
    adsLeftToday: (n) => n == 1 ? '1 left today' : '$n left today',
    adsCapReached: "You've reached today's ad limit — come back tomorrow.",
    adRewardAdded: (amount) => '$amount added to your data.',
    adRewardPending: 'Your reward is being processed and will appear in a moment.',
    adNotFinished: 'Watch the whole ad to get the reward.',
    adUnavailable: 'No ad is available right now. Try again in a minute.',
    bytes: (b) => _fmtBytes(b, fa: false),
  );
}

String _formatExpiry(Duration remaining, {required bool fa}) {
  if (remaining <= Duration.zero) return fa ? 'زمان اشتراک تمام شد' : 'Expired';

  String unit(int n, String persian, String english) =>
      fa ? '${_faDigits(n)} $persian' : '$n $english${n == 1 ? '' : 's'}';

  final parts = <String>[];
  if (remaining.inDays > 0) {
    parts.add(unit(remaining.inDays, 'روز', 'day'));
    final hours = remaining.inHours % 24;
    if (hours > 0) parts.add(unit(hours, 'ساعت', 'hour'));
  } else if (remaining.inHours > 0) {
    parts.add(unit(remaining.inHours, 'ساعت', 'hour'));
    final minutes = remaining.inMinutes % 60;
    if (minutes > 0) parts.add(unit(minutes, 'دقیقه', 'minute'));
  } else if (remaining.inMinutes > 0) {
    parts.add(unit(remaining.inMinutes, 'دقیقه', 'minute'));
  } else {
    final seconds = (remaining.inMicroseconds / Duration.microsecondsPerSecond).ceil();
    parts.add(unit(seconds, 'ثانیه', 'second'));
  }
  final time = parts.join(fa ? ' و ' : ' and ');
  return fa ? '$time تا پایان' : 'Expires in $time';
}

/// حجم برای نمایش به کاربر: «۵٫۲ گیگ» / «5.2 GB». یک رقم اعشار بس است؛ بیشتر
/// فقط شلوغ می‌کند.
String _fmtBytes(int b, {required bool fa}) {
  const mb = 1024 * 1024;
  const gb = mb * 1024;
  final (value, unit) = b >= gb ? (b / gb, fa ? 'گیگ' : 'GB') : (b / mb, fa ? 'مگ' : 'MB');
  var num = value >= 100 || value == value.roundToDouble() ? value.round().toString() : value.toStringAsFixed(1);
  if (fa) {
    num = num.replaceAll('.', '٫').replaceAllMapped(RegExp('[0-9]'), (m) => '۰۱۲۳۴۵۶۷۸۹'[int.parse(m[0]!)]);
  }
  return '$num $unit';
}

/// ارقام لاتین را فارسی می‌کند تا «2 ساعت» در متن فارسی وصله‌ی ناجور نباشد.
String _faDigits(int n) =>
    n.toString().replaceAllMapped(RegExp('[0-9]'), (m) => '۰۱۲۳۴۵۶۷۸۹'[int.parse(m[0]!)]);

/// متن لاتین (مثل کد خطا) را در ایزوله‌ی جهت‌دار FSI…PDI می‌گذارد تا وسط جمله‌ی
/// فارسی جابه‌جا نشود. با fromCharCode، چون کاراکتر خام جهت‌دار در سورس هشدار
/// text_direction_code_point_in_literal می‌دهد.
String _ltr(String s) => '${String.fromCharCode(0x2068)}$s${String.fromCharCode(0x2069)}';

/// در دسترس قرار دادن [S] از طریق Localizations، تا تغییر زبان کل درخت را بسازد.
class AppStringsDelegate extends LocalizationsDelegate<S> {
  const AppStringsDelegate();

  /// ترتیب مهم است: اگر زبان دستگاه هیچ‌کدام نباشد، فلاتر *اولی* را انتخاب
  /// می‌کند. انگلیسی اول است چون برای زبان‌های دیگر فهم‌پذیرتر از فارسی است.
  static const supportedLocales = [Locale('en'), Locale('fa')];

  @override
  bool isSupported(Locale locale) =>
      locale.languageCode == 'fa' || locale.languageCode == 'en';

  @override
  Future<S> load(Locale locale) async =>
      locale.languageCode == 'fa' ? S.fa : S.en;

  @override
  bool shouldReload(AppStringsDelegate old) => false;
}
