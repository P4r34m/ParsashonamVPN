import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart' show MissingPluginException, PlatformException;

import '../l10n/strings.dart';
import 'app_exceptions.dart';

/// دسته‌بندی خطاها از دید کاربر، نه از دید کد.
///
/// کاربر هرگز متن استثنا را نمی‌بیند: هم نامفهوم است و هم جزئیات داخلی (آدرس
/// بک‌اند، پورت، مسیرها) را لو می‌دهد — همان چیزی که روی اسکرین‌شات دیده شد.
enum FailureKind {
  // ---- شبکه‌ی کاربر ↔ بک‌اند
  directUnavailable,
  offline, //            هیچ شبکه‌ای روی دستگاه نیست (حالت هواپیما)
  hostNotFound, //       شبکه هست ولی DNS نشانی سرور ما را پیدا نمی‌کند
  serverRefused, //      ECONNREFUSED
  serverUnreachable, //  EHOSTUNREACH و بقیه‌ی خطاهای سوکت
  connectTimeout, //     SYN بی‌جواب — معمولاً کندی یا مسدودی
  responseTimeout, //    وصل شد ولی جواب دیر آمد
  connectionDropped, //  reset/قطع وسط راه — نشانه‌ی رایج DPI
  captivePortal, //      به‌جای سرور ما یک صفحه‌ی وب برگشت
  insecureConnection, // دست‌دهی TLS شکست خورد
  identityMismatch, //   pin گواهی نخورد

  // ---- پاسخ‌های بک‌اند
  clockWrong, //         401 stale_timestamp یا گواهی «هنوز معتبر نیست»
  deviceNotVerified, //  401/403 حتی بعد از ثبت‌نام دوباره
  deviceRejected, //     403 attestation_failed
  deviceDisabled, //     403 device_disabled — ادمین مسدود کرده؛ ثبت‌نام دوباره بی‌فایده است
  quotaExhausted, //     403 quota_exhausted — حجم تمام شده؛ راهش دیدن تبلیغ است
  subscriptionInactive, // 403 subscription_inactive
  accessDenied, //       403 بدون کد ما (CDN/WAF/مسدودی جغرافیایی)
  rateLimited, //        429
  serviceUnavailable, // 502/503/504/52x
  serverError, //        500 و بقیه‌ی 5xx
  appOutOfSync, //       400/404/405/410/415/422 — اپ و سرور هم‌زبان نیستند
  outdatedApp, //        426، نسخه‌ی پاکت یا key_id ناشناس
  invalidResponse, //    پاکت خراب/رمزگشایی‌نشدنی
  conflict, //           409 replay حتی بعد از تلاش دوباره

  // ---- خود دستگاه
  deviceKeyUnavailable, // StrongBox/TEE
  secureStorage, //        FlutterSecureStorage
  integrityUnavailable, // Play Integrity
  cryptoUnavailable, //    libsodium بالا نیامد (شروع اپ)
  appDamaged, //           manifest ناقص (شروع اپ)

  // ---- VPN
  noServers,
  allServersSilent,
  vpnPermission,
  premiumNeedsAd,
  badServerConfig,
  vpnStartFailed,
  vpnNoTraffic,
  vpnDropped,
  disconnectFailed,

  // ---- متفرقه
  cannotOpenLink,
  cancelled, // نمایش داده نمی‌شود
  unknown,
}

/// دکمه‌ای که کنار پیام معنا دارد.
enum FailureAction { retry, chooseServer, update, none }

/// یک خطای آماده‌ی نمایش، به‌همراه جزئیات فنی که فقط برای لاگ است.
@immutable
class AppFailure {
  const AppFailure(this.kind, {this.detail, this.status, this.retryAfter});

  final FailureKind kind;

  /// متن فنی — فقط debugPrint. هرگز به UI نمی‌رود.
  final String? detail;

  /// کد HTTP، اگر از پاسخ سرور آمده باشد (برای [code]).
  final int? status;

  /// از هدر Retry-After، برای 429.
  final Duration? retryAfter;

  /// آیا علت، شبکه/دسترسی است؟ در این حالت بنر «فهرست قدیمی» پیام عمومی
  /// نشان می‌دهد؛ در غیر این صورت علت واقعی (ساعت، بروزرسانی، …) را.
  bool get isNetwork => switch (kind) {
        FailureKind.offline ||
        FailureKind.hostNotFound ||
        FailureKind.serverRefused ||
        FailureKind.serverUnreachable ||
        FailureKind.connectTimeout ||
        FailureKind.responseTimeout ||
        FailureKind.connectionDropped ||
        FailureKind.serviceUnavailable ||
        FailureKind.serverError =>
          true,
        _ => false,
      };

  /// true یعنی کاربر نباید چیزی ببیند (لغو خودش).
  bool get silent => kind == FailureKind.cancelled;

  FailureAction get action => switch (kind) {
        FailureKind.outdatedApp || FailureKind.appOutOfSync => FailureAction.update,
        FailureKind.badServerConfig ||
        FailureKind.vpnStartFailed ||
        FailureKind.vpnNoTraffic =>
          FailureAction.chooseServer,
        // تلاش دوباره بی‌فایده است تا کاربر کاری بکند
        FailureKind.deviceRejected ||
        FailureKind.deviceDisabled ||
        FailureKind.quotaExhausted ||
        FailureKind.subscriptionInactive ||
        FailureKind.cryptoUnavailable ||
        FailureKind.appDamaged ||
        FailureKind.cancelled ||
        FailureKind.premiumNeedsAd ||
        FailureKind.vpnDropped =>
          FailureAction.none,
        _ => FailureAction.retry,
      };

  /// کد کوتاه و پایدار برای پشتیبانی — هیچ آدرس/پورت/مسیری در آن نیست.
  String get code {
    final base = switch (kind) {
      FailureKind.directUnavailable => 'NET-DIRECT',
      FailureKind.offline => 'NET-OFF',
      FailureKind.hostNotFound => 'NET-DNS',
      FailureKind.serverRefused => 'NET-REF',
      FailureKind.serverUnreachable => 'NET-UNR',
      FailureKind.connectTimeout => 'NET-TMO',
      FailureKind.responseTimeout => 'NET-SLOW',
      FailureKind.connectionDropped => 'NET-RST',
      FailureKind.captivePortal => 'NET-PORTAL',
      FailureKind.insecureConnection => 'TLS',
      FailureKind.identityMismatch => 'TLS-PIN',
      FailureKind.clockWrong => 'CLOCK',
      FailureKind.deviceNotVerified => 'DEV-AUTH',
      FailureKind.deviceRejected => 'DEV-ATT',
      FailureKind.deviceDisabled => 'DEV-OFF',
      FailureKind.quotaExhausted => 'SUB-QUOTA',
      FailureKind.subscriptionInactive => 'SUB-OFF',
      FailureKind.accessDenied => 'API-DENY',
      FailureKind.rateLimited => 'API-RATE',
      FailureKind.serviceUnavailable => 'API-DOWN',
      FailureKind.serverError => 'API-ERR',
      FailureKind.appOutOfSync => 'API-SYNC',
      FailureKind.outdatedApp => 'APP-OLD',
      FailureKind.invalidResponse => 'ENV',
      FailureKind.conflict => 'API-409',
      FailureKind.deviceKeyUnavailable => 'DEV-KEY',
      FailureKind.secureStorage => 'DEV-STORE',
      FailureKind.integrityUnavailable => 'DEV-INT',
      FailureKind.cryptoUnavailable => 'APP-CRYPTO',
      FailureKind.appDamaged => 'APP-FILES',
      FailureKind.noServers => 'SRV-NONE',
      FailureKind.allServersSilent => 'SRV-SILENT',
      FailureKind.vpnPermission => 'VPN-PERM',
      FailureKind.premiumNeedsAd => 'VPN-AD',
      FailureKind.badServerConfig => 'VPN-CFG',
      FailureKind.vpnStartFailed => 'VPN-START',
      FailureKind.vpnNoTraffic => 'VPN-DATA',
      FailureKind.vpnDropped => 'VPN-DROP',
      FailureKind.disconnectFailed => 'VPN-STOP',
      FailureKind.cannotOpenLink => 'LINK',
      FailureKind.cancelled => 'CANCEL',
      FailureKind.unknown => 'UNK',
    };
    return status == null ? base : '$base-$status';
  }

  /// پیام قابل نمایش، به زبان جاری.
  String message(S s) => switch (kind) {
        FailureKind.directUnavailable => s.directUnavailable,
        FailureKind.offline => s.errOffline,
        FailureKind.hostNotFound => s.errHostNotFound,
        FailureKind.serverRefused => s.errServerRefused,
        FailureKind.serverUnreachable => s.errServerUnreachable,
        FailureKind.connectTimeout => s.errConnectTimeout,
        FailureKind.responseTimeout => s.errTimeout,
        FailureKind.connectionDropped => s.errConnectionDropped,
        FailureKind.captivePortal => s.errCaptivePortal,
        FailureKind.insecureConnection => s.errInsecureConnection,
        FailureKind.identityMismatch => s.errIdentityMismatch,
        FailureKind.clockWrong => s.errClockWrong,
        FailureKind.deviceNotVerified => s.errUnauthorized,
        FailureKind.deviceRejected => s.errDeviceRejected,
        FailureKind.deviceDisabled => s.errDeviceDisabled,
        FailureKind.quotaExhausted => s.errQuotaExhausted,
        FailureKind.subscriptionInactive => s.errSubscriptionInactive,
        FailureKind.accessDenied => s.errAccessDenied,
        FailureKind.rateLimited => s.errRateLimited(retryAfter?.inSeconds),
        FailureKind.serviceUnavailable => s.errServiceUnavailable,
        FailureKind.serverError => s.errServerError,
        FailureKind.appOutOfSync => s.errAppOutOfSync,
        FailureKind.outdatedApp => s.errOutdatedApp,
        FailureKind.invalidResponse => s.errInvalidResponse,
        FailureKind.conflict => s.errUnknown,
        FailureKind.deviceKeyUnavailable => s.errDeviceKey,
        FailureKind.secureStorage => s.errSecureStorage,
        FailureKind.integrityUnavailable => s.errIntegrityUnavailable,
        FailureKind.cryptoUnavailable => s.errCryptoUnavailable,
        FailureKind.appDamaged => s.errAppDamaged,
        FailureKind.noServers => s.errNoServer,
        FailureKind.allServersSilent => s.errAllServersSilent,
        FailureKind.vpnPermission => s.errVpnPermission,
        FailureKind.premiumNeedsAd => s.errPremiumNeedsAd,
        FailureKind.badServerConfig => s.errBadServerConfig,
        FailureKind.vpnStartFailed => s.errConnectFailedShort,
        FailureKind.vpnNoTraffic => s.errVpnNoTraffic,
        FailureKind.vpnDropped => s.errVpnDropped,
        FailureKind.disconnectFailed => s.errDisconnectFailed,
        FailureKind.cannotOpenLink => s.errCannotOpenLink,
        FailureKind.cancelled => '',
        FailureKind.unknown => s.errUnknown,
      };

  // ======================================================================
  //  نگاشت: هر چیزی که پرتاب شده → یک دسته‌ی قابل‌فهم
  // ======================================================================

  /// ساعتی که حتماً از آن گذشته‌ایم (زمان ساخت این نسخه). اگر ساعت دستگاه
  /// عقب‌تر از این باشد، خطای گواهی تقریباً قطعاً از ساعت است نه از شبکه.
  static final DateTime _builtAfter = DateTime.utc(2026, 9, 1);

  /// [now] فقط برای تست.
  static AppFailure from(Object error, {DateTime Function()? now}) {
    if (error is AppFailure) return error;
    final detail = _redact(error.toString());
    return switch (error) {
      DioException(error: PlatformException(code: 'DIRECT_NETWORK', :final message)) =>
          AppFailure(switch (message) {
            'UnknownHostException' => FailureKind.hostNotFound,
            'SSLPeerUnverifiedException' => FailureKind.identityMismatch,
            'SSLHandshakeException' || 'SSLException' => FailureKind.insecureConnection,
            'SocketTimeoutException' => FailureKind.connectTimeout,
            _ => FailureKind.directUnavailable,
          }),
      DioException() => _fromDio(error, detail, now),
      _ => AppFailure(_classify(error, now), detail: detail),
    };
  }

  static FailureKind _classify(Object? e, DateTime Function()? now) {
    switch (e) {
      case ConfigProtocolException():
        if (e.networkPage) return FailureKind.captivePortal;
        return switch (e.fault) {
          ProtocolFault.unsupportedVersion || ProtocolFault.unknownKey => FailureKind.outdatedApp,
          ProtocolFault.notOurs ||
          ProtocolFault.decryptFailed ||
          ProtocolFault.badPayload =>
            FailureKind.invalidResponse,
        };
      case DeviceKeyException():
        return FailureKind.deviceKeyUnavailable;
      case SecureStorageException():
        return FailureKind.secureStorage;
      case IntegrityException():
        return FailureKind.integrityUnavailable;
      case VpnException():
        return switch (e.fault) {
          VpnFault.permissionDenied => FailureKind.vpnPermission,
          VpnFault.badConfig => FailureKind.badServerConfig,
          VpnFault.startFailed || VpnFault.startTimeout => FailureKind.vpnStartFailed,
          VpnFault.stopFailed => FailureKind.disconnectFailed,
          VpnFault.cancelled => FailureKind.cancelled,
        };
      case SocketException():
        return _fromSocket(e);
      case TlsException(): // HandshakeException هم زیرکلاس همین است
        return _fromTls(e, now);
      case HttpException():
        return FailureKind.connectionDropped;
      case TimeoutException():
        return FailureKind.responseTimeout;
      case FormatException():
        return FailureKind.invalidResponse;
      case MissingPluginException():
        return FailureKind.unknown;
      case PlatformException(code: 'STRONGBOX_ERROR'):
        return FailureKind.deviceKeyUnavailable;
      default:
        return FailureKind.unknown;
    }
  }

  static AppFailure _fromDio(DioException e, String detail, DateTime Function()? now) {
    final kind = switch (e.type) {
      DioExceptionType.connectionTimeout => FailureKind.connectTimeout,
      DioExceptionType.sendTimeout ||
      DioExceptionType.receiveTimeout ||
      DioExceptionType.transformTimeout =>
        FailureKind.responseTimeout,
      DioExceptionType.badCertificate => FailureKind.identityMismatch,
      DioExceptionType.cancel => FailureKind.cancelled,
      DioExceptionType.badResponse => null, // پایین‌تر، با کد وضعیت
      // Dio هر چیزی جز SocketException را (از جمله HandshakeException) با نوع
      // unknown می‌پیچد؛ باید علت درونی را باز کرد.
      DioExceptionType.connectionError || DioExceptionType.unknown => e.error == null
          ? FailureKind.serverUnreachable
          : _classify(e.error, now),
    };
    if (kind != null) return AppFailure(kind, detail: detail);

    final res = e.response;
    final status = res?.statusCode;
    return AppFailure(
      _fromStatus(status, apiErrorCode(res), res),
      detail: detail,
      status: status,
      retryAfter: status == 429 ? _retryAfter(res) : null,
    );
  }

  /// تفکیک «اینترنت ندارم» از «سرور جواب نمی‌دهد»: اولی راهنمایی می‌خواهد،
  /// دومی فقط صبر.
  static FailureKind _fromSocket(SocketException e) {
    final code = e.osError?.errorCode;
    final msg = '${e.message} ${e.osError?.message ?? ''}'.toLowerCase();

    if (msg.contains('failed host lookup') ||
        msg.contains('no address associated') ||
        code == 7) {
      // اندروید برای «آفلاین» و «DNS مسدود» هر دو همین را می‌دهد؛ [refine]
      // با نگاه به اینترفیس‌های شبکه این دو را جدا می‌کند.
      return FailureKind.hostNotFound;
    }
    if (code == 101 || msg.contains('network is unreachable')) return FailureKind.offline;
    if (code == 111 || msg.contains('connection refused')) return FailureKind.serverRefused;
    if (code == 110 || msg.contains('timed out')) return FailureKind.connectTimeout;
    if (code == 104 || // ECONNRESET
        code == 103 || // ECONNABORTED
        code == 32 || //  EPIPE
        msg.contains('reset by peer') ||
        msg.contains('connection abort') ||
        msg.contains('broken pipe')) {
      return FailureKind.connectionDropped;
    }
    return FailureKind.serverUnreachable;
  }

  static FailureKind _fromTls(TlsException e, DateTime Function()? now) {
    final msg = e.toString().toLowerCase();
    final clockBehind = (now ?? DateTime.now)().toUtc().isBefore(_builtAfter);
    if (clockBehind ||
        msg.contains('not yet valid') ||
        msg.contains('certificate_not_yet_valid')) {
      return FailureKind.clockWrong;
    }
    return FailureKind.insecureConnection;
  }

  static FailureKind _fromStatus(int? status, String? apiCode, Response<dynamic>? res) {
    if (status == null) return FailureKind.unknown;
    if (status >= 300 && status < 400) return FailureKind.captivePortal; // POST ریدایرکت شد
    switch (status) {
      case 401:
        return apiCode == 'stale_timestamp' ? FailureKind.clockWrong : FailureKind.deviceNotVerified;
      case 403:
        return switch (apiCode) {
          'attestation_failed' => FailureKind.deviceRejected,
          'device_disabled' => FailureKind.deviceDisabled,
          'quota_exhausted' => FailureKind.quotaExhausted,
          'subscription_inactive' => FailureKind.subscriptionInactive,
          'bad_signature' || 'bad_device_key' || 'bad_challenge' => FailureKind.deviceNotVerified,
          // 403 بدون کد ما = کسی جز اپلیکیشن ما جواب داده (CDN، فایروال، فیلترینگ)
          _ => _isHtml(res) ? FailureKind.captivePortal : FailureKind.accessDenied,
        };
      case 409:
        return FailureKind.conflict;
      case 426:
        return FailureKind.outdatedApp;
      case 429:
        return FailureKind.rateLimited;
      case 400 || 404 || 405 || 410 || 415 || 422:
        return FailureKind.appOutOfSync;
      case 502 || 503 || 504:
        return FailureKind.serviceUnavailable;
    }
    if (status >= 520 && status <= 527) return FailureKind.serviceUnavailable; // Cloudflare
    if (status >= 500) return FailureKind.serverError;
    return FailureKind.appOutOfSync;
  }

  /// فیلد «error» پاسخ‌های ApiSecurityException بک‌اند. پاسخ /configs با
  /// ResponseType.bytes خوانده می‌شود، پس بدنه‌ی خطا هم بایت است.
  static String? apiErrorCode(Response<dynamic>? res) {
    final data = res?.data;
    try {
      final Object? json = switch (data) {
        Map() => data,
        String() => jsonDecode(data),
        List<int>() => jsonDecode(utf8.decode(data, allowMalformed: true)),
        _ => null,
      };
      if (json is Map && json['error'] is String) return json['error'] as String;
    } catch (_) {
      // بدنه JSON نبود
    }
    return null;
  }

  static bool _isHtml(Response<dynamic>? res) =>
      (res?.headers.value(Headers.contentTypeHeader) ?? '').contains('text/html');

  static Duration? _retryAfter(Response<dynamic>? res) {
    final raw = res?.headers.value('retry-after');
    final secs = int.tryParse(raw?.trim() ?? '');
    if (secs == null || secs <= 0) return null;
    return Duration(seconds: secs.clamp(1, 3600));
  }

  /// حتی لاگ هم نباید آدرس کامل بک‌اند را نگه دارد (لاگ‌ها گاهی برای
  /// پشتیبانی فرستاده می‌شوند).
  static String _redact(String s) => s
      .replaceAll(RegExp(r'https?://[^\s,)]+'), '<url>')
      .replaceAll(RegExp(r'address = [^,\s]+'), 'address = <host>')
      .replaceAll(RegExp(r'port = \d+'), 'port = <n>');

  /// «آفلاین» را از «DNS این شبکه نشانی ما را پیدا نمی‌کند» جدا می‌کند.
  /// جدا از [from] است چون async است و به دستگاه دست می‌زند؛ [from] خالص می‌ماند.
  static Future<AppFailure> refine(
    AppFailure f, {
    Future<bool> Function()? hasNetwork,
  }) async {
    if (f.kind != FailureKind.hostNotFound) return f;
    final online = await (hasNetwork ?? deviceHasNetwork)();
    return online ? f : AppFailure(FailureKind.offline, detail: f.detail);
  }

  /// آیا دستگاه اصلاً آدرس شبکه‌ای (جز loopback و تونل خودمان) دارد؟
  /// روی API < 24 پشتیبانی نمی‌شود؛ آنجا «نمی‌دانم» = true، تا هرگز به دروغ
  /// نگوییم «آفلاینی».
  static Future<bool> deviceHasNetwork() async {
    try {
      final ifs = await NetworkInterface.list(includeLinkLocal: false);
      return ifs.any((i) =>
          !i.name.startsWith('tun') &&
          !i.name.startsWith('dummy') &&
          i.addresses.any((a) => !a.isLoopback));
    } catch (_) {
      return true;
    }
  }

  @override
  String toString() => 'AppFailure($code): ${detail ?? '-'}';
}

/// یک پیام یک‌بارمصرف برای snackbar، به‌همراه کاری که «تلاش دوباره» باید بکند.
@immutable
class Notice {
  const Notice(this.failure, {this.retry});
  final AppFailure failure;
  final Future<void> Function()? retry;
}
