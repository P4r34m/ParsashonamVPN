import 'dart:convert';
import 'dart:io' show HttpDate;
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart' show debugPrint;
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:sodium_libs/sodium_libs_sumo.dart';

import '../models/quota_status.dart';
import '../services/app_exceptions.dart';
import '../services/app_failure.dart';
import 'config_envelope.dart';
import 'device_signer.dart';
import 'install_id.dart';
import 'integrity_provider.dart';
import 'vpn_manifest.dart';

/// یک سرور VPN که پس از رمزگشایی به اپ می‌رسد.
class VpnServerConfig {
  VpnServerConfig({
    required this.name,
    required this.country,
    required this.protocol,
    required this.premium,
    required this.uri,
    this.isPublic = false,
  });

  final String name;
  final String? country;
  final String protocol;
  final bool premium;
  final String uri;

  /// سرورِ «عمومی» (دستیِ ادمین)، در برابرِ کانفیگِ شخصیِ همین دستگاه روی پنل.
  /// با حجمِ شخصیِ تمام‌شده فقط عمومی‌ها (اگر ادمین اجازه داده باشد) قابل‌اتصال‌اند.
  final bool isPublic;

  factory VpnServerConfig.fromJson(Map<String, dynamic> j) => VpnServerConfig(
        name: j['name'] as String,
        country: j['country'] as String?,
        protocol: j['protocol'] as String,
        premium: (j['premium'] as bool?) ?? false,
        uri: j['config'] as String,
        isPublic: (j['public'] as bool?) ?? false,
      );

  /// قرینه‌ی دقیقِ [VpnServerConfig.fromJson] (کلید «config» برای uri)، تا
  /// نسخه‌ی کش‌شده با همان مسیرِ پاسخ سرور خوانده شود.
  Map<String, dynamic> toJson() => {
        'name': name,
        'country': country,
        'protocol': protocol,
        'premium': premium,
        'config': uri,
        'public': isPublic,
      };
}

/// کلاینت امن دریافت کانفیگ (NOX-DEFENSE سمت اپ).
/// enrollment یک‌بار، سپس هر اجرا fetchConfigs.
///
/// همه‌ی خطاهای خروجی یا [DioException] اند یا یکی از استثناهای نوع‌دارِ
/// app_exceptions.dart — هرگز StateError/TypeError خام، تا [AppFailure.from]
/// بدون تطبیق رشته بداند چه بگوید.
class SecureConfigClient {
  SecureConfigClient({
    required this.sodium,
    required this.manifest,
    required this.dio,
    required this.signer,
    required this.integrity,
    this.appVersion = '1.0.0',
    FlutterSecureStorage? storage,
  })  : _storage = storage ?? const FlutterSecureStorage(),
        _envelope = ConfigEnvelope(sodium, kdfContext: manifest.kdfContext);

  final SodiumSumo sodium;
  final VpnManifest manifest;
  final Dio dio;
  final DeviceSigner signer;
  final IntegrityProvider integrity;
  final String appVersion;
  final FlutterSecureStorage _storage;
  final ConfigEnvelope _envelope;

  static const _deviceIdKey = 'vpn_device_id';

  /// نسخه‌ی پاکتی که این اپ می‌فهمد (همان vpn.envelope_version سرور).
  static const envelopeVersion = 0x01;

  /// اختلاف ساعت دستگاه با سرور، یادگرفته از هدر Date پاسخِ stale_timestamp.
  /// در ایران بسیاری از گوشی‌ها بعد از حذف ساعت تابستانی دستی یک ساعت جابه‌جا
  /// شده‌اند؛ بدون این، آن‌ها هرگز کانفیگ نمی‌گیرند. امنیت کم نمی‌شود: ts زیر
  /// امضاست، nonce ضد replay است و پنجره‌ی ۶۰ثانیه‌ای سرور دست نمی‌خورد.
  int _clockOffsetMs = 0;

  /// لیست سرورها را می‌گیرد و رمزگشایی می‌کند.
  ///
  /// بازیابی‌های خودکار (هر کدام حداکثر یک‌بار):
  ///  • 401 stale_timestamp → تصحیح ساعت از هدر Date و تکرار
  ///  • 401 needs_reattest / 403 bad_signature|bad_device_key|bad_challenge →
  ///    ثبت‌نام دوباره و تکرار
  ///  • کلید امضای محلی خراب/پاک‌شده → ساخت کلید تازه، ثبت‌نام دوباره
  ///  • 409 replay → تکرار با nonce تازه
  Future<List<VpnServerConfig>> fetchConfigs({bool fresh = false}) async {
    var deviceId = await _readDeviceId() ?? await _enroll();
    var reenrolled = false, clockFixed = false, replayRetried = false;

    while (true) {
      try {
        return await _fetch(deviceId, fresh);
      } on DioException catch (e) {
        final status = e.response?.statusCode;
        final code = AppFailure.apiErrorCode(e.response);

        if (status == 401 && code == 'stale_timestamp') {
          if (!clockFixed && _learnClockOffset(e.response)) {
            clockFixed = true;
            continue;
          }
          rethrow; // → FailureKind.clockWrong
        }
        final reenrollable = status == 401 ||
            (status == 403 && const {'bad_signature', 'bad_device_key', 'bad_challenge'}.contains(code));
        if (reenrollable && !reenrolled) {
          reenrolled = true;
          deviceId = await _reenroll();
          continue;
        }
        if (status == 409 && !replayRetried) {
          replayRetried = true;
          continue;
        }
        rethrow;
      } on DeviceKeyException {
        if (reenrolled) rethrow;
        reenrolled = true;
        deviceId = await _reenroll(resetKey: true);
      }
    }
  }

  // ------------------------------------------------------------ سهمیه

  /// sub_version همراهِ آخرین کانفیگ‌ها (null = پنل خاموش یا سرور قدیمی). اپ آن را
  /// با /quota مقایسه می‌کند تا بفهمد UUIDها چرخیده‌اند.
  int? lastSubVersion;

  /// منبعِ آخرین فهرست (panel | last_good | manual | public)؛ null = سرورِ قدیمی.
  String? lastSource;

  /// وقتی کانفیگِ شخصی بسته است و فقط عمومی‌ها آمده‌اند: quota_exhausted یا
  /// subscription_inactive. null = کانفیگِ شخصی در دسترس است.
  String? lastPersonal;

  /// وضعیت سهمیه. null وقتی هنوز ثبت‌نام نشده — ثبت‌نام فقط کارِ [fetchConfigs] است،
  /// تا یک نظرسنجیِ دوره‌ای هرگز Device تازه نسازد.
  Future<QuotaStatus?> fetchQuota() async {
    final data = await _signedJson('/api/v1/quota');
    return data == null ? null : QuotaStatus.fromJson(data);
  }

  /// بلیتی که به‌عنوان user_id به AdMob داده می‌شود؛ گوگل آن را در کال‌بکِ SSV
  /// برمی‌گرداند و سرور با آن دستگاه را پیدا می‌کند. خودِ device_id به گوگل نمی‌رود.
  Future<String> adTicket() async {
    // کارِ خودِ کاربر است (نه نظرسنجی)، پس اگر هنوز ثبت‌نامی نیست همین حالا ثبت‌نام کن؛
    // وگرنه «پاسخِ نامعتبر» (ENV) می‌دید در حالی که علت «ثبت‌نشده» بود
    if (await _readDeviceId() == null) await _enroll();
    final data = await _signedJson('/api/v1/ads/ticket');
    final t = data?['ticket'];
    if (t is String && t.isNotEmpty) return t;
    throw const ConfigProtocolException(ProtocolFault.notOurs, detail: 'missing "ticket"');
  }

  Future<String> supportDevice() async => await _readDeviceId() ?? await _enroll();

  Future<Map<String, dynamic>> supportHistory(String deviceId, {int? after, int? before}) =>
      _supportRequest('/api/v1/support/history', deviceId, {
        if (after != null) 'after_id': after,
        if (before != null) 'before_id': before,
      });

  Future<Map<String, dynamic>> sendSupport(String deviceId, String id, String text) =>
      _supportRequest('/api/v1/support/send', deviceId, {'client_id': id, 'text': text});

  Future<Map<String, dynamic>> respondToDiagnostics(String deviceId, String requestId, {String? report}) =>
      _supportRequest('/api/v1/support/diagnostics/respond', deviceId, {
        'request_id': requestId,
        'approved': report != null,
        if (report != null) 'report': report,
      });

  Future<Map<String, dynamic>> _supportRequest(
    String path, String deviceId, Map<String, Object> fields,
  ) async {
    try {
      return await _signedDeviceJson(path, deviceId, fields);
    } on DioException catch (error) {
      if (error.response?.statusCode != 401 ||
          AppFailure.apiErrorCode(error.response) != 'needs_reattest') {
        rethrow;
      }
      // Renew only the same identity. A draft belongs to its original chat.
      if (await _enroll() != deviceId) rethrow;
      return _signedDeviceJson(path, deviceId, fields);
    }
  }

  /// Reuses the enrolled device key. Reporting never enrolls a device on its own.
  Future<bool> reportUsage(List<Map<String, int>> buckets) async {
    final result = await _signedJson('/api/v1/usage', {
      'app_version': appVersion,
      'buckets': buckets,
    });
    return result?['ok'] == true;
  }

  Future<Map<String, dynamic>?> _signedJson(String path, [Map<String, Object> fields = const {}]) async {
    final deviceId = await _readDeviceId();
    if (deviceId == null) return null;
    return _signedDeviceJson(path, deviceId, fields);
  }

  Future<Map<String, dynamic>> _signedDeviceJson(String path, String deviceId, Map<String, Object> fields) async {
    var clockFixed = false;
    while (true) {
      try {
        return await _postSigned(path, deviceId, fields);
      } on DioException catch (e) {
        final stale = e.response?.statusCode == 401 && AppFailure.apiErrorCode(e.response) == 'stale_timestamp';
        if (stale && !clockFixed && _learnClockOffset(e.response)) {
          clockFixed = true;
          continue;
        }
        rethrow;
      }
    }
  }

  Future<Map<String, dynamic>> _postSigned(String path, String deviceId, Map<String, Object> fields) async {
    final ts = DateTime.now().millisecondsSinceEpoch + _clockOffsetMs;
    final nonce = base64Encode(sodium.randombytes.buf(16));
    final raw = jsonEncode({...fields, 'device_id': deviceId, 'ts': ts, 'nonce': nonce});

    final res = await dio.post<Object?>(
      path,
      data: raw,
      options: Options(
        contentType: 'application/json',
        headers: {'X-Sig': await _signature(path, ts, nonce, raw)},
      ),
    );
    final data = res.data;
    if (data is Map) return data.cast<String, dynamic>();
    throw ConfigProtocolException(
      ProtocolFault.notOurs,
      networkPage: _isHtml(res.headers.value(Headers.contentTypeHeader), data),
      detail: 'not json',
    );
  }

  /// امضای ECDSA روی همان رشته‌ای که سرور می‌سازد (RequestSecurity::stringToSign).
  /// مسیر داخل رشته است، پس امضای یک endpoint روی دیگری قابل replay نیست.
  Future<String> _signature(String path, int ts, String nonce, String raw) async {
    final bodyHash = sha256.convert(utf8.encode(raw)).toString(); // hex
    try {
      return base64Encode(await signer.sign('POST\n$path\n$ts\n$nonce\n$bodyHash'));
    } on DeviceKeyException {
      rethrow;
    } catch (e) {
      throw DeviceKeyException(e);
    }
  }

  // ------------------------------------------------------------ enrollment

  Future<String> _reenroll({bool resetKey = false}) async {
    await _forgetDeviceId();
    if (resetKey) {
      try {
        await signer.reset();
      } catch (e) {
        throw DeviceKeyException(e);
      }
    }
    return _enroll();
  }

  Future<String>? _enrollment;
  Future<String> _enroll() => _enrollment ??= _performEnrollment().whenComplete(() { _enrollment = null; });

  Future<String> _performEnrollment() async {
    final ch = await dio.get<Object?>('/api/v1/enroll/challenge');
    final challenge = _field(ch, 'challenge');

    final String signPub;
    try {
      signPub = await signer.publicKeyB64();
    } on DeviceKeyException {
      rethrow;
    } catch (e) {
      throw DeviceKeyException(e);
    }

    final String token;
    try {
      token = await integrity.token(challenge);
    } catch (e) {
      throw IntegrityException(e);
    }

    final installId = await InstallId.get();
    final res = await dio.post<Object?>('/api/v1/enroll', data: {
      'integrity_token': token,
      'challenge': challenge,
      'sign_pub': signPub,
      'platform': 'android',
      'app_version': appVersion,
      if (installId != null) 'install_id': installId,
    });

    final deviceId = _field(res, 'device_id');
    try {
      await _storage.write(key: _deviceIdKey, value: deviceId);
    } catch (e) {
      // ماندگار نشد؛ این اجرا کار می‌کند و اجرای بعد دوباره ثبت‌نام می‌کند
      debugPrint('[enroll] ذخیره‌ی device_id ناموفق: $e');
    }
    return deviceId;
  }

  /// یک فیلد رشته‌ای از پاسخ JSON؛ هر چیز دیگری (صفحه‌ی HTML پورتال، پاسخ پروکسی)
  /// = «این پاسخ مال ما نیست».
  static String _field(Response<Object?> res, String key) {
    final data = res.data;
    final value = data is Map ? data[key] : null;
    if (value is String && value.isNotEmpty) return value;
    throw ConfigProtocolException(
      ProtocolFault.notOurs,
      networkPage: _isHtml(res.headers.value(Headers.contentTypeHeader), data),
      detail: 'missing "$key"',
    );
  }

  /// خواندنِ خرابِ FlutterSecureStorage (مثلاً بعد از بازیابی بکاپ روی گوشی
  /// دیگر، BadPaddingException) قابل ترمیم است: کلید را پاک کن و دوباره ثبت‌نام کن.
  Future<String?> _readDeviceId() async {
    try {
      return await _storage.read(key: _deviceIdKey);
    } catch (e) {
      debugPrint('[enroll] device_id خوانده نشد، ثبت‌نام دوباره: $e');
      await _forgetDeviceId();
      return null;
    }
  }

  Future<void> _forgetDeviceId() async {
    try {
      await _storage.delete(key: _deviceIdKey);
    } catch (e) {
      // اگر حتی پاک کردن هم نشد، حافظه‌ی امن واقعاً از کار افتاده است
      throw SecureStorageException(e);
    }
  }

  bool _learnClockOffset(Response<dynamic>? res) {
    final raw = res?.headers.value('date');
    if (raw == null) return false;
    try {
      final server = HttpDate.parse(raw).millisecondsSinceEpoch;
      _clockOffsetMs = server - DateTime.now().millisecondsSinceEpoch;
      debugPrint('[configs] ساعت دستگاه ${_clockOffsetMs ~/ 1000}s اختلاف دارد؛ تصحیح شد');
      return true;
    } catch (_) {
      return false;
    }
  }

  // ------------------------------------------------------------ configs

  Future<List<VpnServerConfig>> _fetch(String deviceId, bool fresh) async {
    final eph = _envelope.newEphemeral();
    try {
      final ts = DateTime.now().millisecondsSinceEpoch + _clockOffsetMs;
      final nonce = base64Encode(sodium.randombytes.buf(16));

      // ترتیب و کدگذاری باید با آنچه سرور روی همان بایت‌ها هش می‌کند یکی بماند.
      final body = <String, dynamic>{
        'v': 1,
        'key_id': manifest.activeKeyId,
        'device_id': deviceId,
        'ec': base64Encode(eph.public),
        if (fresh) 'refresh': true,
        'ts': ts,
        'nonce': nonce,
      };
      final raw = jsonEncode(body);

      final res = await dio.post<List<int>>(
        '/api/v1/configs',
        data: raw,
        options: Options(
          responseType: ResponseType.bytes,
          contentType: 'application/json',
          headers: {'X-Sig': await _signature('/api/v1/configs', ts, nonce, raw)},
        ),
      );

      final envelope = _checkedEnvelope(res);
      final keyId = ByteData.sublistView(envelope, 1, 5).getUint32(0, Endian.big);
      final sPub = manifest.publicKeyFor(keyId);
      if (sPub == null) {
        throw ConfigProtocolException(ProtocolFault.unknownKey, detail: 'key_id $keyId');
      }

      final Map<String, dynamic> payload;
      try {
        payload = _envelope.open(
          envelope: envelope,
          ephemeralSecret: eph.secret,
          ephemeralPublic: eph.public,
          serverStaticPublic: sPub,
        );
      } on SodiumException catch (e) {
        throw ConfigProtocolException(ProtocolFault.decryptFailed, detail: '$e');
      } on FormatException catch (e) {
        throw ConfigProtocolException(ProtocolFault.badPayload, detail: '$e');
      } on TypeError catch (e) {
        throw ConfigProtocolException(ProtocolFault.badPayload, detail: '$e');
      }

      lastSubVersion = (payload['sub_version'] as num?)?.toInt();
      lastSource = payload['source'] as String?;
      lastPersonal = payload['personal'] as String?;
      return parseConfigs(payload);
    } finally {
      eph.secret.dispose();
    }
  }

  /// پیش از خواندن key_id مطمئن شو این واقعاً پاکت ماست. قبلاً صفحه‌ی HTML یک
  /// پورتال وای‌فای به‌عنوان «key_id ناشناس» خوانده می‌شد و کاربر پیام «اپ
  /// قدیمی است» می‌دید؛ پاکت کوتاه هم RangeError بی‌نام می‌داد.
  static Uint8List _checkedEnvelope(Response<List<int>> res) {
    final data = res.data;
    final bytes = data == null ? Uint8List(0) : Uint8List.fromList(data);
    final ctype = res.headers.value(Headers.contentTypeHeader);

    if (_isHtml(ctype, bytes)) {
      throw const ConfigProtocolException(ProtocolFault.notOurs, networkPage: true);
    }
    if (bytes.length < ConfigEnvelope.headerLen + 16) {
      throw ConfigProtocolException(ProtocolFault.notOurs, detail: 'len ${bytes.length}');
    }
    if (bytes[0] != envelopeVersion) {
      // نسخه‌ی کوچکِ بزرگ‌تر = سرور جلوتر است؛ هر بایت دیگری = اصلاً پاکت نیست
      final plausible = bytes[0] > envelopeVersion && bytes[0] < 0x10;
      throw ConfigProtocolException(
        plausible ? ProtocolFault.unsupportedVersion : ProtocolFault.notOurs,
        detail: 'version ${bytes[0]}',
      );
    }
    return bytes;
  }

  static bool _isHtml(String? contentType, Object? data) {
    if ((contentType ?? '').contains('text/html')) return true;
    List<int>? head;
    if (data is List<int>) head = data.take(64).toList();
    if (data is String) head = utf8.encode(data.substring(0, data.length.clamp(0, 64)));
    if (head == null) return false;
    final text = String.fromCharCodes(head.where((b) => b < 128)).trimLeft().toLowerCase();
    return text.startsWith('<!doctype') || text.startsWith('<html') || text.startsWith('<');
  }

  /// یک مورد خراب نباید کل فهرست را بکشد؛ فقط وقتی هیچ مورد سالمی نیست خطاست.
  static List<VpnServerConfig> parseConfigs(Map<String, dynamic> payload) {
    final list = payload['configs'];
    if (list is! List) {
      throw const ConfigProtocolException(ProtocolFault.badPayload, detail: 'configs not a list');
    }
    final out = <VpnServerConfig>[];
    for (final item in list) {
      try {
        out.add(VpnServerConfig.fromJson(Map<String, dynamic>.from(item as Map)));
      } catch (e) {
        debugPrint('[configs] یک مورد نامعتبر کنار گذاشته شد: $e');
      }
    }
    if (out.isEmpty && list.isNotEmpty) {
      throw const ConfigProtocolException(ProtocolFault.badPayload, detail: 'no usable entries');
    }
    return out; // فهرست خالیِ واقعی = «سروری نیست»، نه خطا
  }
}
