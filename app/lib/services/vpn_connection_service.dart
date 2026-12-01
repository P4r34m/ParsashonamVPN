import 'dart:async';
import 'dart:io';

import 'package:flutter/services.dart';

import 'app_routing.dart';

import 'package:flutter/foundation.dart';
import 'package:flutter_v2ray/flutter_v2ray.dart';

import '../security/secure_config_client.dart';
import 'app_exceptions.dart';
import 'tile_bridge.dart';

/// وضعیت اتصال ساده‌شده برای UI.
enum ConnState { disconnected, connecting, connected }

/// رَپر روی flutter_v2ray: اتصال/قطع، وضعیت، و delay test.
///
/// همه‌ی خطاهای خروجی [VpnException] اند.
class VpnConnectionService {
  VpnConnectionService({this.startTimeout = const Duration(seconds: 20)});

  /// سقف انتظار برای «متصل». پلاگین startV2Ray را بی‌درنگ success می‌کند و
  /// هسته را در پروسه‌ی جدا بالا می‌آورد؛ اگر آنجا شکست بخورد هیچ خطایی به Dart
  /// نمی‌رسد و وضعیت تا ابد «در حال اتصال» می‌ماند (دکمه هم غیرفعال بود).
  final Duration startTimeout;

  late final FlutterV2ray _v2ray = FlutterV2ray(onStatusChanged: _onStatus);

  final ValueNotifier<ConnState> state = ValueNotifier(ConnState.disconnected);
  final ValueNotifier<V2RayStatus?> raw = ValueNotifier(null);

  bool _initialized = false;

  /// اتصالی که الان منتظر نتیجه‌اش هستیم.
  Completer<void>? _pending;
  bool _nativeSawConnecting = false;

  /// کاربر قطع کرد ولی هسته (در پروسه‌ی جدا) هنوز تیکِ ثانیه‌ایِ «CONNECTED» را
  /// می‌فرستد تا STOP به آن برسد. آن تیکِ دیرهنگام وضعیت را دوباره «متصل» می‌کرد و
  /// DISCONNECTEDِ واقعیِ بعدی به‌شکلِ «اتصال قطع شد» به کاربر اعلام می‌شد.
  bool _stopping = false;
  Timer? _stoppingGuard;

  Future<void> init() async {
    if (_initialized) return;
    try {
      // آیکن نوتیفیکیشن باید تک‌رنگ با آلفا باشد؛ اندروید آن را سفید می‌کند و
      // آیکن لانچرِ رنگی به‌صورت یک لکه‌ی بی‌شکل رندر می‌شود.
      await _v2ray.initializeV2Ray(
        notificationIconResourceType: 'drawable',
        notificationIconResourceName: 'ic_stat_logo',
      );
    } catch (e) {
      throw VpnException(VpnFault.startFailed, e);
    }
    _initialized = true;
  }

  void _onStatus(V2RayStatus status) {
    final s = status.state.toUpperCase();
    if (_stopping && _pending == null) {
      if (s == 'CONNECTED' || s == 'CONNECTING') return; // تیکِ پیش از رسیدنِ STOP
      _clearStopping(); // DISCONNECTEDِ واقعیِ نیتیو رسید
    }
    raw.value = status;
    state.value = switch (s) {
      'CONNECTED' => ConnState.connected,
      'CONNECTING' => ConnState.connecting,
      _ => ConnState.disconnected,
    };

    final p = _pending;
    if (p == null || p.isCompleted) return;
    if (s == 'CONNECTING') {
      _nativeSawConnecting = true;
    } else if (s == 'CONNECTED') {
      p.complete();
    } else if (_nativeSawConnecting) {
      // از «در حال اتصال» مستقیم به «قطع» = هسته یا establish() شکست خورد
      p.completeError(const VpnException(VpnFault.startFailed, 'native went DISCONNECTED'));
    }
  }

  /// مجوز VPN را می‌گیرد. false = کاربر رد کرد.
  Future<bool> ensurePermission() async {
    await init();
    try {
      return await _v2ray.requestPermission();
    } catch (e) {
      throw VpnException(VpnFault.startFailed, e);
    }
  }

  /// اتصال به یک سرور؛ تا رسیدن به «متصل» صبر می‌کند.
  /// [blockedApps] بسته‌هایی که از تونل رد نمی‌شوند (حالت bypass) و
  /// [allowedApps] بسته‌هایی که فقط آن‌ها از تونل رد می‌شوند (حالت allow-list).
  Future<void> connect(
    VpnServerConfig server, {
    List<String>? blockedApps,
    List<String>? allowedApps,
    // دکمه‌ی داخل نوتیفیکیشن VPN؛ هسته پیش‌فرض را همیشه انگلیسی می‌گذاشت
    String disconnectLabel = 'Disconnect',
  }) async {
    if (!await ensurePermission()) {
      throw const VpnException(VpnFault.permissionDenied);
    }

    // parse پیش از هر تغییر وضعیت: لینک خراب نباید دکمه را «در حال اتصال» کند
    final String remark;
    final String fullConfig;
    try {
      final parser = FlutterV2ray.parseFromURL(server.uri);
      remark = parser.remark.isNotEmpty ? parser.remark : server.name;
      fullConfig = parser.getFullConfiguration();
    } on UnencryptedTunnel {
      throw const VpnException(VpnFault.unencrypted);
    } catch (e) {
      throw VpnException(VpnFault.badConfig, e);
    }

    if (Platform.isAndroid && blockedApps == null && allowedApps == null) {
      try {
        final rules = await AppRouting.active();
        blockedApps = rules.blocked;
        allowedApps = rules.allowed;
      } on PlatformException catch (error) {
        throw VpnException(error.code == 'NO_SELECTED_APPS' ? VpnFault.noSelectedApps : VpnFault.startFailed);
      }
    }

    _clearStopping();
    final pending = _pending = Completer<void>();
    // اگر خطا پیش از await پایین برسد، «unhandled» نشود (await بعدی باز هم آن را می‌گیرد)
    pending.future.ignore();
    _nativeSawConnecting = false;
    state.value = ConnState.connecting;
    try {
      try {
        await _v2ray.startV2Ray(
          remark: remark,
          config: fullConfig,
          blockedApps: blockedApps,
          allowedApps: allowedApps,
          proxyOnly: false,
          notificationDisconnectButtonName: disconnectLabel,
        );
      } on ArgumentError catch (e) {
        throw VpnException(VpnFault.badConfig, e); // JSON نهایی نامعتبر
      } catch (e) {
        throw VpnException(VpnFault.startFailed, e);
      }

      await pending.future.timeout(startTimeout, onTimeout: () {
        throw const VpnException(VpnFault.startTimeout);
      });
    } catch (e) {
      // هسته‌ی نیمه‌جان را هم بخوابان تا سرویس foreground یتیم نماند
      try {
        await _v2ray.stopV2Ray();
      } catch (_) {}
      state.value = ConnState.disconnected;
      rethrow;
    } finally {
      if (identical(_pending, pending)) _pending = null;
    }

    // تایل باید بتواند بدون بالا آمدن فلاتر همین سرور را دوباره وصل کند.
    // سرور پرمیوم عمداً علامت می‌خورد تا تایل به‌جای اتصال مستقیم، اپ را باز
    // کند و گیت تبلیغِ AppState دور زده نشود.
    unawaited(TileBridge.saveLastServer(
      remark: remark,
      config: fullConfig,
      premium: server.premium,
    ));
  }

  Future<void> disconnect() async {
    // اگر وسط اتصال هستیم، منتظرِ connect را با «لغو» آزاد کن (پیامی نشان داده نمی‌شود)
    final p = _pending;
    if (p != null && !p.isCompleted) p.completeError(const VpnException(VpnFault.cancelled));
    _stopping = true;
    // اگر DISCONNECTEDِ نیتیو هرگز نرسید (هسته از قبل مرده بود)، گیر نماند
    _stoppingGuard?.cancel();
    _stoppingGuard = Timer(const Duration(seconds: 3), _clearStopping);
    try {
      await _v2ray.stopV2Ray();
    } catch (e) {
      _clearStopping();
      throw VpnException(VpnFault.stopFailed, e);
    }
    state.value = ConnState.disconnected;
  }

  void _clearStopping() {
    _stopping = false;
    _stoppingGuard?.cancel();
    _stoppingGuard = null;
  }

  /// تأیید اینکه واقعاً داده از تونل رد می‌شود. پلاگین «متصل» را درست بعد از
  /// runLoop اعلام می‌کند، حتی اگر سرور مقصد مرده یا UUID منقضی باشد.
  /// چند بار تلاش می‌کند چون اولین درخواست گاهی قبل از آماده شدن tun2socks می‌رود.
  Future<bool> verifyTraffic({int attempts = 3, Duration gap = const Duration(seconds: 2)}) async {
    for (var i = 0; i < attempts; i++) {
      if (state.value != ConnState.connected) return true; // دیگر مهم نیست
      if (await connectedDelay() >= 0) return true;
      await Future<void>.delayed(gap);
    }
    return state.value != ConnState.connected;
  }

  /// تأخیر واقعی سرور بر حسب میلی‌ثانیه؛ -1 یعنی ناموفق.
  /// این تست از داخل هسته‌ی v2ray یک درخواست HTTP می‌زند، پس کند است و به
  /// اینترنتِ قابل‌دسترس نیاز دارد؛
  Future<int> delay(VpnServerConfig server) async {
    try {
      await init();
      final parser = FlutterV2ray.parseFromURL(server.uri);
      // Allow both 12-second HTTP samples to finish inside the core.
      return await _v2ray
          .getServerDelay(config: parser.getFullConfiguration())
          .timeout(const Duration(seconds: 30), onTimeout: () => -1);
    } catch (_) {
      return -1;
    }
  }

  /// تأخیر سرتاسریِ اتصالِ فعال، از داخل خود تونل.
  /// مثل V2rayNG: اول gstatic، و اگر شکست خورد یک بار با google.
  Future<int> connectedDelay() async {
    if (state.value != ConnState.connected) return -1;
    try {
      final ms = await _v2ray.getConnectedServerDelay();
      if (ms >= 0 || state.value != ConnState.connected) return ms;
      return await _v2ray.getConnectedServerDelay(url: 'https://www.google.com/generate_204');
    } catch (_) {
      return -1;
    }
  }
}
