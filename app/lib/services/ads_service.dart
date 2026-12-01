import 'dart:async';

import 'package:google_mobile_ads/google_mobile_ads.dart';

import '../models/remote_settings.dart';

/// نتیجه‌ی نمایش تبلیغ «حجم در ازای تبلیغ».
enum RewardOutcome { earned, notEarned, unavailable }

/// مدیریت AdMob: بنر، اینترستیشیال (موقع اتصال)، ریواردد (باز کردن سرور پرمیوم).
/// شناسه‌ها از تنظیمات ریموت می‌آیند تا بدون آپدیت اپ قابل تعویض باشند.
class AdsService {
  bool _enabled = false;
  String? _bannerId;
  String? _interstitialId;
  String? _rewardedId;

  InterstitialAd? _interstitial;
  RewardedAd? _rewarded;

  bool privacyOptionsRequired = false;
  int _generation = 0;
  int get generation => _generation;

  Future<void> init(RemoteSettings settings) async {
    _bannerId = settings.bannerId;
    _interstitialId = settings.interstitialId;
    _rewardedId = settings.rewardedId;
    if (!settings.adsEnabled || [_bannerId, _interstitialId, _rewardedId].every((id) => id == null)) return;

    final info = ConsentInformation.instance;
    final updated = Completer<bool>();
    info.requestConsentInfoUpdate(ConsentRequestParameters(),
        () => updated.complete(true), (_) => updated.complete(false));
    if (!await updated.future) return;
    privacyOptionsRequired = await info.getPrivacyOptionsRequirementStatus() == PrivacyOptionsRequirementStatus.required;
    FormError? error;
    await ConsentForm.loadAndShowConsentFormIfRequired((e) => error = e);
    if (error == null) await _enableEligibleAds();
  }

  Future<void> _enableEligibleAds() async {
    if (!await ConsentInformation.instance.canRequestAds()) return;
    await MobileAds.instance.initialize();
    _enabled = true;
    _loadInterstitial();
    _loadRewarded();
  }

  Future<void> reviewPrivacy() async {
    _enabled = false;
    _generation++;
    dispose();
    _interstitial = null;
    _rewarded = null;
    FormError? error;
    await ConsentForm.showPrivacyOptionsForm((e) => error = e);
    if (error != null) throw StateError('Advertising privacy options unavailable');
    await _enableEligibleAds();
  }

  bool get enabled => _enabled;

  // ---- بنر ----
  BannerAd? createBanner() {
    if (!_enabled || _bannerId == null) return null;
    return BannerAd(
      adUnitId: _bannerId!,
      size: AdSize.banner,
      request: const AdRequest(),
      listener: const BannerAdListener(),
    )..load();
  }

  // ---- اینترستیشیال ----
  void _loadInterstitial() {
    if (!_enabled || _interstitialId == null) return;
    final token = _generation;
    InterstitialAd.load(
      adUnitId: _interstitialId!,
      request: const AdRequest(),
      adLoadCallback: InterstitialAdLoadCallback(
        onAdLoaded: (ad) => _enabled && token == _generation ? _interstitial = ad : ad.dispose(),
        onAdFailedToLoad: (_) {},
      ),
    );
  }

  /// اینترستیشیال را نشان می‌دهد و پس از بسته شدن باز می‌گردد. اگر آماده نبود، بی‌درنگ باز می‌گردد.
  Future<void> showInterstitial() async {
    if (!_enabled) return;
    final ad = _interstitial;
    if (ad == null) {
      _loadInterstitial();
      return;
    }
    final done = Completer<void>();
    ad.fullScreenContentCallback = FullScreenContentCallback(
      onAdDismissedFullScreenContent: (ad) {
        ad.dispose();
        _interstitial = null;
        _loadInterstitial();
        if (!done.isCompleted) done.complete();
      },
      onAdFailedToShowFullScreenContent: (ad, _) {
        ad.dispose();
        _interstitial = null;
        _loadInterstitial();
        if (!done.isCompleted) done.complete();
      },
    );
    ad.show();
    // اگر SDK هرگز callback را صدا نزد، بعد از مهلت ادامه بده
    return done.future.timeout(const Duration(seconds: 45), onTimeout: () {});
  }

  // ---- ریواردد ----
  void _loadRewarded() {
    if (!_enabled || _rewardedId == null) return;
    final token = _generation;
    RewardedAd.load(
      adUnitId: _rewardedId!,
      request: const AdRequest(),
      rewardedAdLoadCallback: RewardedAdLoadCallback(
        // دو بارگذاریِ هم‌پوشان: دومی بی dispose جای اولی را نگیرد (نشتِ native)
        onAdLoaded: (ad) => _enabled && token == _generation && _rewarded == null ? _rewarded = ad : ad.dispose(),
        onAdFailedToLoad: (_) {},
      ),
    );
  }

  /// ریواردد را نشان می‌دهد؛ true اگر کاربر پاداش را گرفت.
  /// اگر تبلیغ غیرفعال یا آماده نبود، fail-open (true) تا کاربر بلاک نشود.
  Future<bool> showRewarded() async {
    if (!_enabled) return true;
    final ad = _rewarded;
    if (ad == null) {
      _loadRewarded();
      return true;
    }
    // مالکیت همین حالا: وگرنه جریانِ «حجم در ازای تبلیغ» همین تبلیغِ روی صفحه را
    // برمی‌داشت، callbackها را بازنویسی می‌کرد و این جریان تا ۶۰ ثانیه معطل می‌ماند
    _rewarded = null;
    var earned = false;
    final done = Completer<bool>();
    ad.fullScreenContentCallback = FullScreenContentCallback(
      onAdDismissedFullScreenContent: (ad) {
        ad.dispose();
        _loadRewarded();
        if (!done.isCompleted) done.complete(earned);
      },
      onAdFailedToShowFullScreenContent: (ad, _) {
        ad.dispose();
        _loadRewarded();
        if (!done.isCompleted) done.complete(true); // fail-open
      },
    );
    ad.show(onUserEarnedReward: (_, __) => earned = true);
    // اگر callback نیامد، fail-open تا کاربر بلاک نشود
    return done.future.timeout(const Duration(seconds: 60), onTimeout: () => true);
  }

  /// تبلیغ جایزه‌دار برای «حجم در ازای تبلیغ».
  ///
  /// برخلاف [showRewarded]، fail-closed است و اینجا هیچ پاداشی داده نمی‌شود: حجم را
  /// خودِ سرور بعد از کال‌بکِ امضاشده‌ی گوگل (SSV) اضافه می‌کند. [ticket] به‌عنوان
  /// user_id به گوگل می‌رود و در کال‌بک برمی‌گردد؛ ادعای خودِ اپ ارزشی ندارد، پس یک
  /// APK پچ‌شده هم نمی‌تواند حجم بسازد.
  Future<RewardOutcome> showRewardedForData(String ticket) async {
    if (!_enabled || _rewardedId == null) return RewardOutcome.unavailable;
    final ad = _rewarded ?? await _loadRewardedNow();
    if (ad == null) return RewardOutcome.unavailable;
    // هر تبلیغ فقط یک بار؛ تبلیغی که بارگذاریِ هم‌زمانِ دیگری گذاشته دست نخورد
    if (identical(_rewarded, ad)) _rewarded = null;

    await ad.setServerSideOptions(ServerSideVerificationOptions(userId: ticket));
    var earned = false;
    final done = Completer<RewardOutcome>();
    ad.fullScreenContentCallback = FullScreenContentCallback(
      onAdDismissedFullScreenContent: (ad) {
        ad.dispose();
        _loadRewarded();
        if (!done.isCompleted) done.complete(earned ? RewardOutcome.earned : RewardOutcome.notEarned);
      },
      onAdFailedToShowFullScreenContent: (ad, _) {
        ad.dispose();
        _loadRewarded();
        if (!done.isCompleted) done.complete(RewardOutcome.unavailable);
      },
    );
    ad.show(onUserEarnedReward: (_, __) => earned = true);
    return done.future.timeout(
      const Duration(minutes: 2),
      onTimeout: () => earned ? RewardOutcome.earned : RewardOutcome.notEarned,
    );
  }

  /// اگر تبلیغی از قبل آماده نیست، همین حالا بارگذاری کن و کمی صبر کن.
  Future<RewardedAd?> _loadRewardedNow() {
    final c = Completer<RewardedAd?>();
    // خودِ Completer با تایمر کامل می‌شود (نه Future.timeout، که c را باز می‌گذاشت و
    // تبلیغِ دیرآمده در آینده‌ای بی‌شنونده گم و نشت می‌شد)
    final timer = Timer(const Duration(seconds: 12), () {
      if (!c.isCompleted) c.complete(null);
    });
    final token = _generation;
    RewardedAd.load(
      adUnitId: _rewardedId!,
      request: const AdRequest(),
      rewardedAdLoadCallback: RewardedAdLoadCallback(
        onAdLoaded: (ad) {
          timer.cancel();
          if (!_enabled || token != _generation) {
            ad.dispose();
            if (!c.isCompleted) c.complete(null);
            return;
          }
          if (!c.isCompleted) {
            c.complete(ad);
          } else if (_rewarded == null) {
            _rewarded = ad; // دیر رسید: برای دفعه‌ی بعد نگه دار
          } else {
            ad.dispose();
          }
        },
        onAdFailedToLoad: (_) {
          timer.cancel();
          if (!c.isCompleted) c.complete(null);
        },
      ),
    );
    return c.future;
  }

  void dispose() {
    _interstitial?.dispose();
    _rewarded?.dispose();
  }
}
