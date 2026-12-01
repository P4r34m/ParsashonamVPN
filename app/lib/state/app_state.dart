import 'dart:async';

import 'package:flutter/widgets.dart'; // شامل foundation هم هست (ChangeNotifier/debugPrint)
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../l10n/strings.dart';
import '../models/quota_status.dart';
import '../models/remote_settings.dart';
import '../security/secure_config_client.dart';
import '../services/ads_service.dart';
import '../services/app_exceptions.dart';
import '../services/app_failure.dart';
import '../services/app_usage.dart';
import '../services/support_chat.dart';
import '../services/config_cache.dart';
import '../services/diagnostic_log.dart';
import '../services/ping_service.dart';
import '../services/settings_service.dart';
import '../services/tile_bridge.dart';
import '../services/vpn_connection_service.dart';

enum ConnectMode { auto, manual }

/// نتیجه‌ی «حجم در ازای تبلیغ»، برای پیامِ UI.
enum AdRewardResult { granted, pending, notEarned, unavailable, failed, busy }

/// حالت مرکزی اپ: تنظیمات، سرورها، پینگ، اتصال، تبلیغات.
///
/// خطاها سه مسیر جدا دارند، هر کدام با یک شیوه‌ی نمایش:
///  • [loadFailure]   — پایدار، تمام‌صفحه: سروری نداریم و نتوانستیم بگیریم.
///  • [staleReason] / [tunnelWarning] — پایدار، درون‌خطی (بنر).
///  • [noticeTick] + [takeNotice] — یک‌بارمصرف، snackbar: نتیجه‌ی یک کار کاربر.
class AppState extends ChangeNotifier with WidgetsBindingObserver {
  AppState({
    required this.configClient,
    required this.settingsService,
    required this.vpn,
    required this.pingService,
    required this.ads,
    this.appVersion = '1.0.0',
  }) {
    vpn.state.addListener(_onConn);
    vpn.raw.addListener(_onConn); // آمار زنده (مدت/سرعت) هنگام اتصال
  }

  final SecureConfigClient configClient;
  late final usage = UsagePreferences(configClient.reportUsage);
  late final supportChat = SupportChat(configClient);
  final SettingsService settingsService;
  final VpnConnectionService vpn;
  final PingService pingService;
  final AdsService ads;
  final String appVersion;

  // ---- state ----
  ConnectMode mode = ConnectMode.auto;
  List<VpnServerConfig> servers = [];
  VpnServerConfig? selected;
  RemoteSettings settings = RemoteSettings.defaults();

  bool loading = true;
  bool pinging = false;
  bool directProbeUnavailable = false;
  bool externalVpn = false;
  bool _disposed = false;
  int _vpnCheck = 0;

  Future<bool?> checkExternalVpn() async {
    final check = ++_vpnCheck;
    final active = await TileBridge.otherVpnActive();
    if (_disposed || check != _vpnCheck || active == null) return null;
    if (active != externalVpn) {
      externalVpn = active;
      notifyListeners();
      if (!active && !loading) unawaited(_pingAfterVpnOff());
    }
    return active;
  }

  Future<void> _pingAfterVpnOff() async {
    final running = _pingRound;
    if (running != null) await running;
    if (!_disposed && !externalVpn && _tunnelIdle && !_inBackground && !forceUpdate && !maintenance) {
      await pingAll();
    }
  }

  bool busy = false; // گارد ضدِ فشردن دوباره‌ی دکمه‌ی اتصال
  bool forceUpdate = false;
  bool maintenance = false;

  ConnState get conn => vpn.state.value;
  bool get isConnected => conn == ConnState.connected;
  bool get isConnecting => conn == ConnState.connecting;

  // ---------------------------------------------------------------- خطاها

  /// چرا فهرست سرورها خالی است (نه پاسخ سرور، نه کش). تا وقتی هست، صفحه‌ی
  /// اصلی به‌جای دکمه‌ی اتصال، حالت خطای تمام‌صفحه نشان می‌دهد.
  AppFailure? loadFailure;

  /// متصل است ولی داده رد نمی‌شود — هشدار درون‌خطی زیر وضعیت.
  AppFailure? tunnelWarning;

  /// هر بار که پیام یک‌بارمصرف تازه‌ای هست، یکی زیاد می‌شود.
  final ValueNotifier<int> noticeTick = ValueNotifier(0);
  Notice? _pendingNotice;

  /// پیام در صف را برمی‌دارد (و پاک می‌کند) — فقط FailureNotices صدایش می‌زند.
  Notice? takeNotice() {
    final n = _pendingNotice;
    _pendingNotice = null;
    return n;
  }

  void _notify(AppFailure f, {Future<void> Function()? retry}) {
    debugPrint('[notice] $f');
    if (f.silent) return;
    _pendingNotice = Notice(f, retry: retry);
    noticeTick.value++;
  }

  /// برای UI (مثلاً شکستِ باز کردن لینک بروزرسانی).
  void showFailure(AppFailure f, {Future<void> Function()? retry}) => _notify(f, retry: retry);

  /// هر استثنا → خطای نوع‌دار، به‌همراه تفکیک آفلاین/DNS.
  static Future<AppFailure> _failureOf(Object e) => AppFailure.refine(AppFailure.from(e));

  // ---------------------------------------------------------------- زبان

  static const _localeKey = 'app_locale';
  static const _storage = FlutterSecureStorage();

  /// null یعنی «زبان سیستم» — در آن حالت فلاتر خودش از روی locale دستگاه
  /// نزدیک‌ترین زبانِ پشتیبانی‌شده را انتخاب می‌کند.
  Locale? locale;

  /// متن‌ها به زبانِ واقعاً در حال اجرا، برای جاهایی که context در دسترس نیست.
  /// باید دقیقاً همان منطقِ fallback فلاتر را داشته باشد: فقط «fa» فارسی است و
  /// هر زبان دیگری به انگلیسی (اولین مورد supportedLocales) می‌رود.
  S get strings {
    final code = locale?.languageCode ??
        WidgetsBinding.instance.platformDispatcher.locale.languageCode;
    return code == 'fa' ? S.fa : S.en;
  }

  Future<void> _loadLocale() async {
    try {
      final saved = await _storage.read(key: _localeKey);
      if (saved != null && saved != 'system') {
        locale = Locale(saved);
      }
      unawaited(TileBridge.setAppLocale(locale?.languageCode));
    } catch (_) {
      // خواندن ناموفق = همان زبان سیستم
    }
  }

  Future<void> setLocale(Locale? value) async {
    locale = value;
    notifyListeners();
    unawaited(TileBridge.setAppLocale(value?.languageCode));
    try {
      await _storage.write(
        key: _localeKey,
        value: value?.languageCode ?? 'system',
      );
    } catch (_) {
      // ماندگار نشد؛ در همین اجرا اعمال شده است
    }
  }

  // ------------------------------------------------------- وضعیت اتصال

  /// تأخیر سرورِ متصل (null = هنوز اندازه‌گیری نشده).
  int? connectedPing;
  bool connectedPinging = false;

  int _pingSession = 0;
  VpnServerConfig? _connectedServer;
  bool _wasConnected = false;

  /// قطع را خودِ کاربر (دکمه/تایل) خواسته؛ پس «قطع شد» نباید اعلام شود.
  bool _userStopped = false;

  AppLifecycleState _lifecycle = AppLifecycleState.resumed;

  /// اپ دیده نمی‌شود: هیچ کارِ دوره‌ای (پینگ، سهمیه) نباید اجرا شود.
  bool get _inBackground => switch (_lifecycle) {
        AppLifecycleState.paused || AppLifecycleState.hidden || AppLifecycleState.detached => true,
        _ => false,
      };

  void _onConn() {
    final nowConnected = isConnected;
    if (nowConnected != _wasConnected) DiagnosticLog.instance.tunnel(nowConnected, _userStopped);
    if (nowConnected && !_wasConnected) {
      // یک بار پس از اتصال (مثل V2rayNG)؛ بعد از آن فقط با دکمه‌ی کاربر
      _connectedServer = selected;
      unawaited(_checkTunnel());
    } else if (!nowConnected && _wasConnected) {
      unawaited(checkExternalVpn());
      _stopConnectedPing();
      tunnelWarning = null;
      if (!_inBackground) _retestIfStale();
      // تا وقتی وصل بودیم /quota از تونل می‌رفت و اگر حجم یا دوره تمام شده بود
      // (تونل مرده) هرگز نمی‌رسید؛ حالا که مستقیم می‌رود، وضعیت را تازه کن تا
      // اتصالِ بعدی درست گیت شود (و تمدیدِ سمتِ سرور هم همین‌جا راه بیفتد).
      if (!_inBackground && !forceUpdate && !maintenance) unawaited(refreshQuota());
      // فقط وقتی اپ جلوی چشم است: کشیدن شید (دکمه‌ی اعلان/تایل) اپ را inactive
      // می‌کند و آن‌جا خودِ کاربر قطع کرده است.
      if (!_userStopped && _lifecycle == AppLifecycleState.resumed) {
        _notify(const AppFailure(FailureKind.vpnDropped));
      }
      _userStopped = false;
    }
    _wasConnected = nowConnected;
    unawaited(TileBridge.setState(switch (conn) {
      ConnState.connected => 'CONNECTED',
      ConnState.connecting => 'CONNECTING',
      ConnState.disconnected => 'DISCONNECTED',
    }));
    notifyListeners();
  }

  /// پس از اتصال: تأخیرِ واقعیِ همین اتصال (مثل «Success: HTTP connection took…» در
  /// V2rayNG) — که هم پینگِ سرورِ متصل است، هم اثباتِ اینکه داده واقعاً رد می‌شود.
  /// پلاگین «متصل» را درست بعد از بالا آمدنِ هسته اعلام می‌کند، پس چند بار تلاش می‌شود.
  Future<void> _checkTunnel() async {
    final session = _pingSession;
    final server = _connectedServer;
    connectedPinging = true;
    notifyListeners();
    var ms = -1;
    for (var i = 0; i < 3 && session == _pingSession && isConnected; i++) {
      ms = await vpn.connectedDelay();
      if (ms >= 0) break;
      await Future<void>.delayed(const Duration(seconds: 2));
    }
    if (session != _pingSession || !isConnected) return;
    connectedPinging = false;
    connectedPing = ms;
    DiagnosticLog.instance.tunnelProbe(ms);
    tunnelWarning = ms >= 0 ? null : const AppFailure(FailureKind.vpnNoTraffic);
    // وصل شد ولی داده رد نشد: این سرور در عمل کار نمی‌کند، هر چقدر هم پینگش خوب باشد
    if (server != null) _realByUri[server.uri] = (ms: ms, at: DateTime.now());
    notifyListeners();
  }

  /// اکشنی که کاربر از تایل زده و اپ به‌خاطرش باز شده است را اجرا می‌کند.
  Future<void> handleTileAction() async {
    // حین bootstrap دست نزن: فهرست هنوز خالی است و اکشن بی‌جهت به «سروری
    // نیست» ختم می‌شد. bootstrap در انتها خودش دوباره صدا می‌زند.
    // حینِ نمایشِ تبلیغ هم نه: اکشن مصرف و گم می‌شد؛ پایانِ جریانِ تبلیغ دوباره صدا می‌زند
    if (loading || _adOnScreen) return;
    final action = await TileBridge.consumePendingAction();
    if (action == null) return;
    if (action.endsWith('TILE_CONNECT')) {
      if (servers.isEmpty) {
        _notify(loadFailure ?? const AppFailure(FailureKind.noServers), retry: reloadConfigs);
        return;
      }
      if (!isConnected && !busy) await toggleConnection();
    } else if (action.endsWith('TILE_DISCONNECT')) {
      // بی‌شرط: روی engine تازه، وضعیت Dart تا اولین پیام نیتیو «قطع» است و
      // شرطِ isConnected درخواستِ قطع را بی‌صدا دور می‌انداخت.
      await _disconnect();
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    _lifecycle = state;
    if (state == AppLifecycleState.resumed) {
      unawaited(checkExternalVpn());
      unawaited(handleTileAction());
      if (!loading) {
        unawaited(_refreshRemoteSettings());
        final failure = staleReason ?? loadFailure;
        if (failure != null) _retryNetworkIfNeeded(failure);
      }
      if (!loading && !forceUpdate && !maintenance) {
        unawaited(refreshQuota());
        _startQuotaPolling();
        if (!isConnected) _retestIfStale();
      }
    } else if (_inBackground) {
      _networkRetry?.cancel();
      _networkRetry = null;
      _retryStep = 0;
      // در پس‌زمینه نظرسنجیِ امضاشده‌ی سهمیه نه
      _stopQuotaPolling();
    }
  }

  void _stopConnectedPing() {
    _pingSession++;
    _connectedServer = null;
    connectedPing = null;
    connectedPinging = false;
  }

  /// تأخیرِ سرورِ متصل، مثل V2rayNG: یک درخواستِ HTTPِ واقعی از داخلِ همین اتصال (از
  /// هسته، نه سوکتِ خام به تونل — آن «فاصله تا ورودیِ تونل» یعنی ~۸ms می‌داد). پینگِ
  /// TCP هم جواب نیست: روی همراه اول جعبه‌ی DPI جوابش را جعل می‌کند.
  /// یک بار پس از اتصال خودکار ([_checkTunnel])؛ بعد از آن فقط با دکمه‌ی کاربر.
  Future<void> refreshConnectedPing() async {
    if (!isConnected || connectedPinging) return;
    final session = _pingSession;
    final server = _connectedServer;
    connectedPinging = true;
    notifyListeners();

    // این خط عمداً مانده: تشخیص «پینگ مکرر» بدون آن سخت است.
    debugPrint('[ping] اندازه‌گیری تأخیر سرور متصل');

    final ms = await vpn.connectedDelay();

    if (session != _pingSession || !isConnected) return;
    connectedPinging = false;
    connectedPing = ms;
    DiagnosticLog.instance.tunnelProbe(ms);
    if (server != null) _realByUri[server.uri] = (ms: ms, at: DateTime.now());
    notifyListeners();
  }

  // ------------------------------------------------------- راه‌اندازی

  bool _observerAdded = false;

  Future<void> bootstrap() async {
    if (!_observerAdded) {
      WidgetsBinding.instance.addObserver(this);
      _observerAdded = true;
      unawaited(usage.restore());
      unawaited(checkExternalVpn());
      _lifecycle = WidgetsBinding.instance.lifecycleState ?? AppLifecycleState.resumed;
    }
    loading = true;
    loadFailure = null;
    await _loadLocale();
    notifyListeners();

    final cachedSettings = await SettingsService.cached();
    if (cachedSettings != null) _applySettings(cachedSettings);
    final cachedConfigs = await ConfigCache.load();
    if (cachedConfigs != null) {
      servers = cachedConfigs.servers;
      configsFetchedAt = cachedConfigs.savedAt;
      _reselectIfGone();
    }

    // Check for a required update before opening the home screen.
    await _bootstrapNetwork();
  }

  Timer? _networkRetry;
  int _retryStep = 0;

  void _retryNetworkIfNeeded(AppFailure reason) {
    final networkFailure = reason.isNetwork && reason.status == null;
    if (!networkFailure || _inBackground || _networkRetry != null || _retryStep >= 3) {
      return;
    }
    final delay = [3, 10, 30][_retryStep++];
    _networkRetry = Timer(Duration(seconds: delay), () async {
      _networkRetry = null;
      if (_inBackground || forceUpdate || maintenance) return;
      await reloadConfigs();
      if (!configsStale && loadFailure == null) {
        await refreshQuota();
        await _refreshRemoteSettings();
      }
    });
  }

  Future<void> _refreshRemoteSettings() async {
    try {
      _applySettings(await settingsService.fetch());
      notifyListeners();
    } catch (_) {
      // Keep the cached settings while connectivity recovers.
    }
  }

  void _applySettings(RemoteSettings s) {
    settings = s;
    forceUpdate = SettingsService.needsForceUpdate(appVersion, s.minVersion, s.forceUpdate, s.latestVersion);
    maintenance = s.maintenanceEnabled;
  }

  Future<void> _bootstrapNetwork() async {
    try {
      _applySettings(await settingsService.fetch().timeout(const Duration(seconds: 8)));
    } catch (e) {
      // عمداً بی‌صدا: بدون تنظیمات ریموت هم اپ کار می‌کند (یا با نسخه‌ی کش‌شده)
      debugPrint('[settings] ${AppFailure.from(e)}');
    }

    // راه‌اندازی AdMob و هسته‌ی v2ray اینجا نیست؛ به startDeferredInit منتقل شد.
    if (!_settingsReady.isCompleted) _settingsReady.complete();

    if (!forceUpdate && !maintenance) {
      await refreshConfigs();
      if (servers.isNotEmpty) unawaited(pingAll());
      unawaited(refreshQuota());
      // اگر کاربر حین اسپلش اپ را به پس‌زمینه برده، resume خودش شروع می‌کند
      if (!_inBackground) _startQuotaPolling();
    }

    loading = false;
    notifyListeners();
    // بعد از loading=false، تا گارد handleTileAction رد شود
    if (!forceUpdate && !maintenance) unawaited(handleTileAction());
  }

  final Completer<void> _settingsReady = Completer<void>();
  bool _deferredStarted = false;

  /// کارهای سنگینِ سمتِ اندروید، عمداً بعد از انیمیشن لود اول (RootGate صدا می‌زند).
  /// MobileAds.initialize() و initializeV2Ray روی ترد اصلی اندروید کار می‌کنند و
  /// هم‌زمانی‌شان با انیمیشن فریم‌ها را عقب می‌انداخت. هر دو بی‌صدا شکست می‌خورند:
  /// connect خودش init() را دوباره صدا می‌زند و خطایش را به VpnException می‌برد.
  Future<void> startDeferredInit() async {
    if (_deferredStarted) return;
    _deferredStarted = true;
    await _settingsReady.future;
    unawaited(_initAds());
    await _guard(vpn.init(), 'vpn.init');
    // تستِ واقعی به هسته (فایل‌های geo) نیاز دارد که همین حالا آماده شد
    if (!_vpnReady.isCompleted) _vpnReady.complete();
    notifyListeners(); // حالا بنر تبلیغ می‌تواند ظاهر شود
    // دورِ در جریان (اگر هست) خودش منتظرِ همین بود و تستِ واقعی را ادامه می‌دهد
    unawaited(pingAll());
  }

  Future<void> _initAds() async {
    try {
      await ads.init(settings);
    } catch (_) {
      // The VPN works independently of the ad SDK and its consent service.
    }
    if (!_disposed) notifyListeners();
  }

  Future<void> reviewAdPrivacy() async {
    final pending = ads.reviewPrivacy();
    notifyListeners();
    try {
      await pending;
    } finally {
      if (!_disposed) notifyListeners();
    }
  }

  final Completer<void> _vpnReady = Completer<void>();

  /// «تلاش دوباره» برای شکستِ دریافت فهرست — بدون اسپلش و بدون bootstrap کامل.
  Future<void> reloadConfigs() async {
    final f = await refreshConfigs();
    if (f == null && servers.isNotEmpty) unawaited(pingAll());
  }

  Future<void> retryHome() async {
    await reloadConfigs();
    await refreshQuota();
  }

  Future<AppFailure?> refreshServerList() async {
    unawaited(checkExternalVpn());
    final previous = _inflight;
    if (previous != null) await previous;
    final failure = await refreshConfigs(fresh: true);
    if (failure == null) {
      final oldRound = _pingRound;
      if (oldRound != null) await oldRound;
      if (isConnected) {
        await refreshConnectedPing();
      } else {
        await pingAll();
      }
    }
    return failure;
  }

  static Future<void> _guard(
    Future<void> f,
    String label, {
    Duration limit = const Duration(seconds: 6),
  }) async {
    try {
      await f.timeout(limit);
    } catch (e) {
      debugPrint('[bootstrap] $label ناموفق/تایم‌اوت: ${AppFailure.from(e)}');
    }
  }

  // ------------------------------------------------------- کش آفلاین

  bool configsStale = false;
  DateTime? configsFetchedAt;

  /// علت شکست آخرین تازه‌سازی — فقط وقتی [configsStale] است معنا دارد.
  AppFailure? staleReason;

  Future<AppFailure?>? _inflight;

  /// کانفیگ‌ها را از سرور می‌گیرد؛ اگر نشد، آخرین فهرست سالم را نگه می‌دارد.
  ///
  /// هرگز پرتاب نمی‌کند. null = موفق؛ در غیر این صورت علت شکست، که یا در
  /// [staleReason] (فهرست از کش) یا در [loadFailure] (هیچ فهرستی نداریم) هم هست.
  /// درخواست هم‌زمان همان Future را می‌گیرد: دو fetch موازی سهمیه‌ی ۶ در دقیقه‌ی
  /// سرور (429) را دوبرابر مصرف می‌کرد.
  Future<AppFailure?> refreshConfigs({bool fresh = false}) =>
      _inflight ??= _refreshConfigs(fresh).whenComplete(() => _inflight = null);

  Future<AppFailure?> _refreshConfigs(bool bypassCache) async {
    try {
      final fresh = await configClient.fetchConfigs(fresh: bypassCache);
      DiagnosticLog.instance.configs(configClient.lastSource, fresh.length, fresh.where((s) => s.isPublic).length);
      _networkRetry?.cancel();
      _networkRetry = null;
      _retryStep = 0;
      servers = fresh;
      configsStale = false;
      staleReason = null;
      loadFailure = fresh.isEmpty ? const AppFailure(FailureKind.noServers) : null;
      configsFetchedAt = DateTime.now();
      _knownSubVersion = configClient.lastSubVersion ?? _knownSubVersion;
      _manualStreak = configClient.lastSource == 'manual' && _configSource == 'manual' ? _manualStreak + 1 : 0;
      _configSource = configClient.lastSource;
      _personalBlocked = _personalKind(configClient.lastPersonal);
      // فهرستِ تازه = چرخشی که منتظرش بودیم انجام شد
      if (!_rotationStillNeeded()) _rotationPending = false;
      // سرورهای تازه هنوز تست نشده‌اند؛ نتیجه‌ی سرورهای حذف‌شده هم دور ریخته شود
      _realRoundAt = null;
      final uris = fresh.map((s) => s.uri).toSet();
      _realByUri.removeWhere((uri, _) => !uris.contains(uri));
      unawaited(ConfigCache.save(fresh));
      return loadFailure;
    } catch (e) {
      final f = await _failureOf(e);
      DiagnosticLog.instance.configFailure(f, _blocks(f.kind) ? 0 : servers.length);
      _retryNetworkIfNeeded(f);
      debugPrint('[configs] $f');
      if (_blocks(f.kind)) {
        // تصمیمِ قطعیِ پنل، نه قطعی: فهرستِ قبلی (و کشِ آن و سرورِ ذخیره‌ی تایل) باید
        // برود. اگر فهرستِ دستیِ موقتی بود، تایل با آن اینترنتِ بی‌سهمیه می‌داد؛ اگر
        // کانفیگِ پنل بود، مرده است. کارت سهمیه راهِ برگشت (تبلیغ) را نشان می‌دهد.
        servers = [];
        selected = null;
        configsStale = false;
        staleReason = null;
        loadFailure = f;
        _configSource = null;
        // ۴۰۳ جوابِ قطعیِ همین نسخه است؛ چیزی برای «چرخش» نمانده. وگرنه /quota با
        // نسخه‌ی بالاتر دوباره چرخش را راه می‌انداخت و حلقه‌ی /quota ↔ /configs می‌ساخت.
        final qs = quota?.subVersion;
        if (qs != null && (_knownSubVersion ?? -1) < qs) _knownSubVersion = qs;
        _rotationPending = false;
        unawaited(ConfigCache.clear());
        unawaited(TileBridge.clearLastServer());
        if (isConnected || isConnecting) unawaited(_disconnect());
        unawaited(refreshQuota());
        return f;
      }
      if (servers.isEmpty) {
        final cached = await ConfigCache.load();
        if (cached != null) {
          servers = cached.servers;
          configsFetchedAt = cached.savedAt;
        }
      }
      if (servers.isEmpty) {
        loadFailure = f;
        configsStale = false;
      } else {
        loadFailure = null;
        configsStale = true;
        staleReason = f;
      }
      return f;
    } finally {
      _reselectIfGone();
      notifyListeners();
    }
  }

  void _reselectIfGone() {
    final cur = selected;
    if (cur != null) {
      if (servers.any((s) => s.uri == cur.uri)) return;
      // سرورِ ذخیره‌شده‌ی تایل هم دیگر معتبر نیست
      unawaited(TileBridge.clearLastServer());
      final byName = servers.where((s) => s.name == cur.name);
      if (byName.isNotEmpty) {
        selected = byName.first;
        return;
      }
    }
    selected = servers.isNotEmpty ? servers.first : null;
  }

  // ------------------------------------------------------- سهمیه

  /// وضعیت سهمیه‌ی این دستگاه روی پنل؛ null = هنوز نمی‌دانیم یا پنل خاموش است.
  QuotaStatus? quota;

  /// در حال دیدن تبلیغِ «حجم در ازای تبلیغ».
  bool watchingAd = false;

  /// sub_version کانفیگ‌هایی که داریم. بزرگ‌تر شدنش در /quota یعنی UUIDها روی
  /// سرور چرخیده‌اند (تمدید دوره) و کانفیگ‌های فعلی مرده‌اند.
  int? _knownSubVersion;

  /// منبعِ آخرین فهرست: panel | last_good | manual. «manual» موقتی است (پنل قطع
  /// بود)؛ به محضِ برگشتنِ پنل دوباره گرفته می‌شود، چون sub_version برایش عوض نمی‌شود.
  String? _configSource;

  /// چند دریافتِ خودکارِ پیاپی باز هم «manual» آورد؟ (پنل روشن ولی بی‌هاست) —
  /// بعد از ۳ بار دست نگه می‌داریم تا هر دقیقه یک /configs بیهوده نرود.
  int _manualStreak = 0;

  /// چرخشی که وقتی کارِ دیگری (اتصال) در جریان بود دیده شد؛ بعد از آن انجام می‌شود.
  bool _rotationPending = false;

  /// آخرین /quotaی موفق — برای تصمیمِ «پیش از اتصال تازه‌اش کن».
  DateTime? _quotaAt;

  /// سقفِ دریافتِ خودکارِ فهرست از مسیرِ سهمیه (ضد حلقه‌ی /configs ↔ /quota).
  DateTime? _autoReloadAt;

  /// آخرین تلاش برای ثبت‌نامِ دوباره از مسیرِ سهمیه (بعد از انقضای ۳۰روزه‌ی دستگاه).
  DateTime? _reenrollAt;

  /// کانفیگِ شخصی بسته است و فقط عمومی‌ها آمده‌اند (سرور: personal=...).
  FailureKind? _personalBlocked;

  /// تبلیغِ «حجم در ازای تبلیغ» واقعاً روی صفحه است (یا بلیتش در راه). فقط این بازه
  /// اتصال را می‌بندد، نه کلِ صبرِ بعدش برای دیدنِ حجمِ تازه.
  bool _adOnScreen = false;

  static FailureKind? _personalKind(String? code) => switch (code) {
        'quota_exhausted' => FailureKind.quotaExhausted,
        'subscription_inactive' => FailureKind.subscriptionInactive,
        _ => null,
      };

  bool _rotationStillNeeded() {
    final q = quota, known = _knownSubVersion;
    return q != null && known != null && q.subVersion > known;
  }

  bool _mayReenroll() {
    final at = _reenrollAt;
    if (at != null && DateTime.now().difference(at) < const Duration(minutes: 10)) return false;
    _reenrollAt = DateTime.now();
    return true;
  }

  static const quotaPollInterval = Duration(seconds: 60);
  Timer? _quotaTimer;
  Future<QuotaStatus?>? _quotaInflight;

  static bool _blocks(FailureKind? k) =>
      k == FailureKind.quotaExhausted || k == FailureKind.subscriptionInactive;

  /// هر دریافتِ خودکار حداکثر هر ۳۰ ثانیه یک بار؛ /configs سقفِ ۶ در دقیقه دارد.
  bool _mayAutoReload() {
    final at = _autoReloadAt;
    if (at != null && DateTime.now().difference(at) < const Duration(seconds: 30)) return false;
    _autoReloadAt = DateTime.now();
    return true;
  }

  void _startQuotaPolling() {
    _quotaTimer?.cancel();
    _quotaTimer = Timer.periodic(quotaPollInterval, (_) => unawaited(refreshQuota()));
  }

  void _stopQuotaPolling() {
    _quotaTimer?.cancel();
    _quotaTimer = null;
  }

  /// هرگز پرتاب نمی‌کند: سهمیه نمایشی است و شکستش نباید چیزی را بشکند.
  Future<QuotaStatus?> refreshQuota() =>
      _quotaInflight ??= _refreshQuota().whenComplete(() => _quotaInflight = null);

  Future<QuotaStatus?> _refreshQuota({bool afterReenroll = false}) async {
    try {
      final q = await configClient.fetchQuota();
      DiagnosticLog.instance.quota(q?.available);
      if (q == null) {
        // ثبت‌نامی نیست (مثلاً ثبت‌نامِ دوباره شکست خورد و شناسه پاک شد): fetchConfigs
        // ثبت‌نام می‌کند؛ وگرنه کارت و گیت برای همیشه روی سهمیه‌ی کهنه می‌ماندند
        if (!afterReenroll && !loading && _mayReenroll()) {
          await refreshConfigs();
          return _refreshQuota(afterReenroll: true);
        }
        return quota;
      }
      final prev = quota;
      quota = q;
      _quotaAt = DateTime.now();

      final known = _knownSubVersion;
      if (q.enabled && known != null && q.subVersion > known) {
        if (q.available && !q.isActive) {
          // کاربرِ بی‌حجم/غیرفعال: /configs با ۴۰۳ جواب می‌دهد، پس چیزی برای دریافت
          // نیست؛ فقط مبنا جلو برود (وگرنه حلقه‌ی /quota ↔ /configs)
          _knownSubVersion = q.subVersion;
          _rotationPending = false;
        } else {
          // مبنا عمداً اینجا جلو نمی‌رود؛ فقط یک دریافتِ *موفق* آن را جلو می‌برد. وگرنه
          // چرخشی که حینِ کارِ دیگری دیده شد یا دریافتش شکست خورد برای همیشه گم می‌شد
          // و کاربر روی UUIDِ باطل «وصل ولی بی‌اینترنت» می‌ماند.
          unawaited(_onSubscriptionRotated());
        }
      } else {
        _knownSubVersion ??= q.subVersion;
        final wasBlocked = (prev?.isExhausted ?? false) || (prev?.isInactive ?? false) ||
            _blocks(loadFailure?.kind) || _blocks(staleReason?.kind) || _personalBlocked != null;
        // فهرستِ موقتی: دستیِ هنگامِ قطعیِ پنل، یا کشی که تازه نشد
        final onTemporaryList = _configSource == 'manual' || (_configSource == null && configsStale);
        final panelBack = q.enabled && q.available && onTemporaryList && _manualStreak < 3;
        final tunnelUp = isConnected || isConnecting || busy;
        // بی‌حجم/غیرفعال با فهرستِ موقتی: همین حالا بگیر تا ۴۰۳ فهرست و تایل را پاک و
        // تونلِ بی‌سهمیه را قطع کند — حتی وسطِ اتصال
        final cutOff = panelBack && !q.isActive;
        // بقیه فقط وقتی تونلی نیست: وسطِ اتصال فهرست و «سرورِ انتخابی» زیرِ پای تونل عوض نشود
        final refresh = !tunnelUp && q.isActive && (wasBlocked || panelBack);
        if ((cutOff || refresh) && _mayAutoReload()) {
          // حجم برگشت (تبلیغ/شارژِ ادمین) یا پنل پس از قطعی برگشت: فهرستِ واقعی را بگیر
          unawaited(reloadConfigs());
        }
      }
      notifyListeners();
      return q;
    } catch (e) {
      final f = AppFailure.from(e);
      debugPrint('[quota] $f');
      // دستگاه بعد از ۳۰ روز باید دوباره ثبت‌نام کند و این کارِ fetchConfigs است؛
      // بدون این، کارت سهمیه یخ می‌زد و چرخش/تمدید هرگز دیده نمی‌شد تا اجرای سرد.
      // نتیجه‌ی fetchConfigs هر چه باشد (مثلاً ۴۰۳ برای بی‌حجم)، ثبت‌نام انجام شده؛ پس یک بار دیگر.
      if (!afterReenroll && f.kind == FailureKind.deviceNotVerified && _mayReenroll()) {
        await refreshConfigs();
        return _refreshQuota(afterReenroll: true);
      }
      return quota;
    }
  }

  /// لینک‌ها روی سرور چرخیدند: فهرست تازه بگیر و اگر وصل بودیم، به همان سرور با
  /// UUID تازه دوباره وصل شو — وگرنه «وصل ولی بی‌اینترنت» می‌ماند.
  ///
  /// ترتیب مهم است: اول قطع. خودِ اپ از تونل رد می‌شود و تونلِ UUIDِ مرده
  /// درخواستِ /configs را هم نمی‌رساند.
  Future<void> _onSubscriptionRotated() async {
    // دریافتی که هم‌زمان رسید (مثلاً /quotaِ لبه‌ی قطع) کارش را کرده باشد، دوباره نه
    if (!_rotationStillNeeded()) {
      _rotationPending = false;
      return;
    }
    debugPrint('[quota] sub_version عوض شد؛ دریافت دوباره‌ی کانفیگ‌ها');
    if (busy || _adOnScreen) {
      // وسطِ اتصال: همان اتصال با فهرستِ قدیمی انجام می‌شود، پس بلافاصله بعدش
      // قطع، دریافتِ تازه و اتصالِ دوباره
      _rotationPending = true;
      return;
    }
    _rotationPending = false;
    final wasConnected = isConnected || isConnecting;
    busy = true;
    notifyListeners();
    try {
      if (wasConnected) await _disconnect();
      // دریافتی که *پیش از* دیدنِ چرخش شروع شده ممکن است فهرستِ قدیمی بیاورد
      final running = _inflight;
      if (running != null) await running;
      final f = await refreshConfigs();
      final target = selected;
      if (!wasConnected || target == null) return;
      if (f != null) {
        // UUIDهای قبلی باطل‌اند؛ اتصالِ دوباره به آن‌ها بی‌فایده است. بگو چرا قطع شد.
        _notify(f, retry: reloadConfigs);
        return;
      }
      await vpn.connect(target, disconnectLabel: strings.disconnectAction);
    } catch (e) {
      _notify(await _failureOf(e), retry: toggleConnection);
    } finally {
      busy = false;
      notifyListeners();
      _runPendingRotation();
    }
  }

  void _runPendingRotation() {
    if (_rotationPending && !busy && !_adOnScreen) {
      _rotationPending = false;
      // فقط اگر هنوز لازم است: وگرنه یک قطع/وصلِ اضافه‌ی دومی می‌ساخت
      if (_rotationStillNeeded()) unawaited(_onSubscriptionRotated());
    }
  }

  /// «حجم در ازای تبلیغ». حجم را خودِ سرور بعد از کال‌بکِ امضاشده‌ی گوگل اضافه
  /// می‌کند؛ اینجا فقط تبلیغ نشان داده و بعد صبر می‌شود تا سهمیه‌ی تازه دیده شود.
  /// هرگز پرتاب نمی‌کند؛ نتیجه برای پیامِ UI برمی‌گردد.
  Future<AdRewardResult> watchAdForData() async {
    // هم‌زمان با اتصال نه: هر دو تبلیغِ تمام‌صفحه نشان می‌دهند
    if (watchingAd || busy) return AdRewardResult.busy;
    watchingAd = true;
    _adOnScreen = true;
    notifyListeners();
    try {
      final before = quota;
      String ticket;
      try {
        ticket = await configClient.adTicket();
      } catch (e) {
        var f = await _failureOf(e);
        if (f.kind != FailureKind.deviceNotVerified) {
          _notify(f, retry: () async => watchAdForData());
          return AdRewardResult.failed;
        }
        // دستگاه منقضی شده (۳۰روزه): ثبت‌نامِ دوباره کارِ fetchConfigs است. نتیجه‌اش هر
        // چه باشد (برای بی‌حجم ۴۰۳ است) ثبت‌نام انجام شده؛ پس بلیت را یک بار دیگر بگیر
        await refreshConfigs();
        try {
          ticket = await configClient.adTicket();
        } catch (e2) {
          f = await _failureOf(e2);
          _notify(f, retry: () async => watchAdForData());
          return AdRewardResult.failed;
        }
      }

      final RewardOutcome outcome;
      try {
        outcome = await ads.showRewardedForData(ticket);
      } finally {
        // تبلیغ بسته شد؛ از اینجا به بعد فقط صبر برای دیدنِ حجم است و اتصال آزاد است
        _adOnScreen = false;
        notifyListeners();
      }
      if (outcome == RewardOutcome.unavailable) return AdRewardResult.unavailable;
      if (outcome == RewardOutcome.notEarned) return AdRewardResult.notEarned;

      // کال‌بکِ گوگل معمولاً ظرف چند ثانیه می‌رسد
      for (final wait in const [2, 3, 4, 6]) {
        await Future<void>.delayed(Duration(seconds: wait));
        final q = await refreshQuota();
        if (q != null && _grew(before, q)) {
          // کسی که حجمش تمام شده بود حالا می‌تواند فهرست را هم بگیرد
          if (servers.isEmpty || configsStale) unawaited(reloadConfigs());
          return AdRewardResult.granted;
        }
      }
      return AdRewardResult.pending;
    } finally {
      watchingAd = false;
      _adOnScreen = false;
      notifyListeners();
      _runPendingRotation();
      unawaited(handleTileAction());
    }
  }

  static bool _grew(QuotaStatus? before, QuotaStatus now) {
    if (before == null) return true;
    if ((now.limitBytes ?? 0) > (before.limitBytes ?? 0)) return true;
    // شمارِ امروز کم شد = سرور تبلیغ را حساب کرد (مثلاً سهمیه نامحدود است)
    final b = before.adsLeftToday, n = now.adsLeftToday;
    return b != null && n != null && n < b;
  }

  // ------------------------------------------------------- پینگ (مثل V2rayNG)

  final Map<String, ({int ms, DateTime at})> _realByUri = {};
  static const _realStale = Duration(minutes: 5);
  DateTime? _realRoundAt;

  void _markDead(VpnServerConfig s) => _realByUri[s.uri] = (ms: -1, at: DateTime.now());

  /// null = هنوز تست نشده (در حال تست)، -1 = وصل نمی‌شود، وگرنه میلی‌ثانیه.
  int? pingOf(VpnServerConfig s) => _realByUri[s.uri]?.ms;

  /// «public» / «personal» فقط وقتی فهرست هر دو نوع را دارد؛ وگرنه null.
  String? badgeFor(VpnServerConfig s) {
    final mixed = servers.any((x) => x.isPublic) && servers.any((x) => !x.isPublic);
    return mixed ? (s.isPublic ? 'public' : 'personal') : null;
  }

  /// کاربرِ on_hold: اتصالِ آزمایشی به کانفیگِ شخصی دوره‌اش را پیش از اولین اتصالِ
  /// واقعی شروع می‌کرد (تنظیمِ «شروع از اولین استفاده» بی‌اثر می‌شد).
  bool _mayRealTest(VpnServerConfig s) => s.isPublic || quota?.isOnHold != true;

  bool get _tunnelIdle => !isConnected && !isConnecting;

  /// آیا در آخرین دور هیچ سروری وصل نشد؟ (راهنمای درون‌خطی فهرست سرورها)
  bool get allServersSilent =>
      servers.isNotEmpty && !pinging && servers.every((s) => (pingOf(s) ?? 0) < 0);

  void _retestIfStale() {
    final at = _realRoundAt;
    if (servers.isNotEmpty && (at == null || DateTime.now().difference(at) > _realStale)) {
      unawaited(pingAll());
    }
  }

  Future<void>? _pingRound;

  /// تست تأخیر واقعی از داخل کانفیگ هر سرور.
  /// فقط وقتی تونلی نیست: از داخلِ تونل عددها بی‌معنا بودند.
  Future<void> pingAll() =>
      _pingRound ??= _measureServers().whenComplete(() => _pingRound = null);

  Future<void> _measureServers() async {
    if (servers.isEmpty || !_tunnelIdle) return;
    directProbeUnavailable = false;
    pinging = true;
    notifyListeners();
    try {
      final list = List<VpnServerConfig>.from(servers);
      // هسته (فایل‌های geo) بعد از انیمیشنِ اول آماده می‌شود؛ تا آن موقع صبر کن
      if (!_vpnReady.isCompleted) {
        await _vpnReady.future.timeout(const Duration(seconds: 30), onTimeout: () {});
        if (!_vpnReady.isCompleted) return;
      }
      _realRoundAt = DateTime.now();
      await _testNow(list.where(_mayRealTest).toList());
    } finally {
      pinging = false;
      if (mode == ConnectMode.auto && _tunnelIdle && !busy) {
        selected = _fastestServer(publicOnly: _personalGate != null) ?? selected;
      }
      notifyListeners();
    }
  }

  Future<void> _testNow(List<VpnServerConfig> list) async {
    if (list.isEmpty || !_vpnReady.isCompleted || !_tunnelIdle) return;
    final snapshot = servers;
    int tested = 0, passed = 0, unavailable = 0;
    await pingService.realDelayAll(
      list,
      // وسطِ تست وصل شد: بقیه از داخلِ تونل می‌رفتند و عددشان بی‌معنا بود
      keepGoing: () => _tunnelIdle && identical(snapshot, servers),
      shouldTest: _mayRealTest,
      onEach: (s, ms) {
        tested++;
        if (ms >= 0) passed++;
        if (PingService.untested(ms)) {
          unavailable++;
          directProbeUnavailable = true;
          _realByUri.remove(s.uri);
          _realRoundAt = null;
          notifyListeners();
          return;
        }
        _realByUri[s.uri] = (ms: ms, at: DateTime.now());
        notifyListeners();
      },
    );
    DiagnosticLog.instance.probe(tested, passed, unavailable);
  }

  VpnServerConfig? _fastestServer({bool publicOnly = false}) {
    final pool = publicOnly ? servers.where((s) => s.isPublic) : servers;
    return PingService.fastest([
      for (final server in pool)
        if (pingOf(server) case final int ms) PingResult(server, ms),
    ]);
  }

  /// کانفیگِ شخصی بسته است؟ (حجم تمام/اشتراک غیرفعال) — آن‌وقت فقط عمومی‌ها مجازند.
  FailureKind? get _personalGate {
    if (quota?.isExhausted == true) return FailureKind.quotaExhausted;
    if (quota?.isInactive == true) return FailureKind.subscriptionInactive;
    final k = loadFailure?.kind;
    if (_blocks(k)) return k;
    return _personalBlocked;
  }

  void setMode(ConnectMode m) {
    mode = m;
    if (m == ConnectMode.auto) selected = _fastestServer() ?? selected;
    notifyListeners();
  }

  void selectServer(VpnServerConfig s) {
    selected = s;
    mode = ConnectMode.manual;
    notifyListeners();
  }

  // ------------------------------------------------------- اتصال

  Future<void> _disconnect() async {
    _userStopped = true;
    try {
      await vpn.disconnect();
    } catch (e) {
      _userStopped = false;
      _notify(await _failureOf(e), retry: _disconnect);
    }
  }

  /// دکمه‌ی اصلی: اگر وصل است (یا در حال اتصال) قطع کن، وگرنه وصل شو.
  /// هرگز پرتاب نمی‌کند — روی onTap صدا زده می‌شود و خطای رهاشده آنجا
  /// فقط در لاگ گم می‌شد.
  Future<void> toggleConnection() async {
    if (isConnected || isConnecting) {
      final wasConnected = isConnected;
      await _disconnect();
      if (wasConnected && conn == ConnState.disconnected && !_inBackground) {
        await _guard(ads.showInterstitial(), 'ads.interstitial');
      }
      return;
    }
    if (busy || _adOnScreen) return;
    busy = true;
    tunnelWarning = null;
    notifyListeners();

    VpnServerConfig? target;
    try {
      // سهمیه‌ی کهنه (مثلاً پس از قطع، که تا آن لحظه /quota از تونلِ مرده نمی‌رسید)
      // پیش از گیت تازه شود؛ همین درخواست تمدید/چرخشِ سمتِ سرور را هم راه می‌اندازد.
      final at = _quotaAt;
      if (quota?.enabled == true && (at == null || DateTime.now().difference(at) > const Duration(seconds: 20))) {
        try {
          await refreshQuota().timeout(const Duration(seconds: 3));
        } catch (_) {
          // کند بود؛ با همان وضعیتِ قبلی تصمیم بگیر
        }
      }
      // همین /quota نسخه‌ی تازه‌تری نشان داد: با فهرستِ تازه وصل شو، نه با UUIDهای
      // مرده و بعد قطع و وصلِ دوباره
      if (_rotationStillNeeded()) {
        _rotationPending = false;
        await refreshConfigs();
      }

      // کانفیگِ شخصی بسته است: فقط عمومی‌ها (اگر ادمین اجازه داده و آمده‌اند)
      final gate = _personalGate;
      final publicOnly = gate != null;
      if (publicOnly && !servers.any((s) => s.isPublic)) {
        _notify(AppFailure(gate));
        return;
      }

      target = selected;
      if (mode == ConnectMode.auto) {
        target = _fastestServer(publicOnly: publicOnly);
        if (target == null) {
          if (!externalVpn) await pingAll();
          target = _fastestServer(publicOnly: publicOnly) ??
              (publicOnly ? servers.where((s) => s.isPublic).firstOrNull : servers.firstOrNull);
        }
      } else if (publicOnly && target != null && !target.isPublic) {
        _notify(AppFailure(gate));
        return;
      }
      if (target == null) {
        _notify(loadFailure ?? const AppFailure(FailureKind.noServers), retry: reloadConfigs);
        return;
      }

      // مجوز VPN را قبل از مصرف تبلیغ بگیر (تا تبلیغ بی‌جهت هدر نرود)
      if (!await vpn.ensurePermission()) {
        throw const VpnException(VpnFault.permissionDenied);
      }

      if (target.premium) {
        if (!await ads.showRewarded()) {
          _notify(const AppFailure(FailureKind.premiumNeedsAd));
          return;
        }
      }

      selected = target;
      // لغوِ تلاش قبلی (حین «در حال اتصال») لبه‌ی connected→disconnected ندارد و
      // پرچم را پاک نمی‌کرد؛ بدون این، اولین قطع ناخواسته‌ی بعدی بی‌صدا می‌ماند.
      _userStopped = false;
      await vpn.connect(target, disconnectLabel: strings.disconnectAction);
    } catch (e) {
      // هسته بالا نیامد یا مهلت گذشت: این سرور در عمل کار نمی‌کند (هر چقدر پینگش خوب باشد)
      final t = target;
      if (t != null && e is VpnException &&
          (e.fault == VpnFault.startFailed || e.fault == VpnFault.startTimeout)) {
        _markDead(t);
      }
      _notify(await _failureOf(e), retry: toggleConnection);
    } finally {
      busy = false;
      notifyListeners();
      // چرخشی که حینِ همین اتصال دیده شد: اتصال با فهرستِ قدیمی بود → درستش کن
      _runPendingRotation();
    }
  }

  @override
  void dispose() {
    _disposed = true;
    usage.dispose();
    if (_observerAdded) WidgetsBinding.instance.removeObserver(this);
    _stopConnectedPing();
    vpn.state.removeListener(_onConn);
    vpn.raw.removeListener(_onConn);
    _networkRetry?.cancel();
    noticeTick.dispose();
    _stopQuotaPolling();
    super.dispose();
  }
}
