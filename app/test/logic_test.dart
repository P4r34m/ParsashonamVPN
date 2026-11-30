import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:dio/dio.dart';

import 'package:flutter/services.dart' show PlatformException;
import 'package:flutter_test/flutter_test.dart';

import 'package:freevpn/l10n/strings.dart';
import 'package:freevpn/models/remote_settings.dart';
import 'package:freevpn/services/app_exceptions.dart';
import 'package:freevpn/services/app_failure.dart';
import 'package:freevpn/services/vpn_endpoint.dart';
import 'package:freevpn/services/settings_service.dart';
import 'package:freevpn/services/ping_service.dart';
import 'package:freevpn/security/secure_config_client.dart';
import 'package:freevpn/ui/widgets/server_tile.dart';

VpnServerConfig _srv(String name, {String? country}) => VpnServerConfig(
      name: name,
      country: country,
      protocol: 'vless',
      premium: false,
      uri: 'vless://example',
    );

void main() {
  group('RemoteSettings.fromJson', () {
    test('parses nested ads/announcement/maintenance maps', () {
      final s = RemoteSettings.fromJson(<String, dynamic>{
        'min_version': '2.1.0',
        'latest_version': '2.5.0',
        'force_update': true,
        'update_url': 'https://example.com/apk',
        'ads': {
          'enabled': true,
          'banner_id': 'ban-1',
          'interstitial_id': 'int-1',
          'rewarded_id': 'rew-1',
        },
        'announcement': {
          'enabled': true,
          'text': 'hello',
        },
        'maintenance': {
          'enabled': true,
          'message': 'brb',
        },
        'config_rotation_id': 7,
      });

      expect(s.minVersion, '2.1.0');
      expect(s.latestVersion, '2.5.0');
      expect(s.forceUpdate, isTrue);
      expect(s.updateUrl, 'https://example.com/apk');

      expect(s.adsEnabled, isTrue);
      expect(s.bannerId, 'ban-1');
      expect(s.interstitialId, 'int-1');
      expect(s.rewardedId, 'rew-1');

      expect(s.announcementEnabled, isTrue);
      expect(s.announcementText, 'hello');

      expect(s.maintenanceEnabled, isTrue);
      expect(s.maintenanceMessage, 'brb');

      expect(s.configRotationId, 7);
    });

    test('applies defaults for empty/missing json', () {
      final s = RemoteSettings.fromJson(<String, dynamic>{});

      expect(s.minVersion, '1.0.0');
      expect(s.latestVersion, '1.0.0');
      expect(s.forceUpdate, isFalse);
      expect(s.updateUrl, isNull);

      expect(s.adsEnabled, isFalse);
      expect(s.bannerId, isNull);
      expect(s.interstitialId, isNull);
      expect(s.rewardedId, isNull);

      expect(s.announcementEnabled, isFalse);
      expect(s.announcementText, isNull);

      expect(s.maintenanceEnabled, isFalse);
      expect(s.maintenanceMessage, isNull);

      expect(s.configRotationId, 1);
    });

    test('missing nested maps fall back to disabled defaults', () {
      final s = RemoteSettings.fromJson(<String, dynamic>{
        'min_version': '3.0.0',
      });
      expect(s.adsEnabled, isFalse);
      expect(s.announcementEnabled, isFalse);
      expect(s.maintenanceEnabled, isFalse);
      expect(s.minVersion, '3.0.0');
    });
  });

  group('Subscription expiry', () {
    test('shows days, hours, minutes, seconds and expiration', () {
      expect(S.en.quotaExpiresIn(const Duration(days: 3)), 'Expires in 3 days');
      expect(S.en.quotaExpiresIn(const Duration(hours: 1)), 'Expires in 1 hour');
      expect(S.en.quotaExpiresIn(const Duration(minutes: 2)), 'Expires in 2 minutes');
      expect(S.en.quotaExpiresIn(const Duration(milliseconds: 600)), 'Expires in 1 second');
      expect(S.en.quotaExpiresIn(Duration.zero), 'Expired');
      expect(S.fa.quotaExpiresIn(const Duration(days: 2, hours: 23)), '۲ روز و ۲۳ ساعت تا پایان');
      expect(S.fa.quotaExpiresIn(const Duration(hours: 5, minutes: 12)), '۵ ساعت و ۱۲ دقیقه تا پایان');
      expect(S.en.quotaExpiresIn(const Duration(hours: 1, minutes: 1)), 'Expires in 1 hour and 1 minute');
      expect(S.fa.quotaExpiresIn(const Duration(days: 3)), '۳ روز تا پایان');
    });
  });

  group('SettingsService.needsForceUpdate', () {
    test('true when current < min', () {
      expect(SettingsService.needsForceUpdate('1.2.0', '1.3.0', false, '2.0.0'), isTrue);
      expect(SettingsService.needsForceUpdate('1.0.9', '1.1.0', false, '2.0.0'), isTrue);
      expect(SettingsService.needsForceUpdate('0.9.9', '1.0.0', false, '2.0.0'), isTrue);
    });

    test('force flag applies only before reaching the latest version', () {
      expect(SettingsService.needsForceUpdate('2.0.0', '1.0.0', true, '2.0.0'), isFalse);
      expect(SettingsService.needsForceUpdate('1.0.0', '1.0.0', true, '2.0.0'), isTrue);
    });

    test('false when current >= min and no force flag', () {
      expect(SettingsService.needsForceUpdate('1.3.0', '1.3.0', false, '2.0.0'), isFalse);
      expect(SettingsService.needsForceUpdate('2.0.0', '1.3.0', false, '2.0.0'), isFalse);
      expect(SettingsService.needsForceUpdate('1.3.1', '1.3.0', false, '2.0.0'), isFalse);
    });
  });

  group('PingService.sortByPing', () {
    test('orders ascending with failures (-1) last', () {
      final results = <PingResult>[
        PingResult(_srv('c'), 300),
        PingResult(_srv('fail1'), -1),
        PingResult(_srv('a'), 50),
        PingResult(_srv('b'), 120),
        PingResult(_srv('fail2'), -1),
      ];

      final sorted = PingService.sortByPing(results);

      expect(sorted.map((r) => r.ms).toList(), [50, 120, 300, -1, -1]);
      expect(sorted[0].server.name, 'a');
      expect(sorted[1].server.name, 'b');
      expect(sorted[2].server.name, 'c');
      expect(sorted.last.ok, isFalse);
    });

    test('does not mutate the input list', () {
      final input = <PingResult>[
        PingResult(_srv('x'), 200),
        PingResult(_srv('y'), 10),
      ];
      PingService.sortByPing(input);
      expect(input.map((r) => r.ms).toList(), [200, 10]);
    });
  });

  group('PingService.fastest', () {
    test('returns lowest-ping server', () {
      final results = <PingResult>[
        PingResult(_srv('slow'), 400),
        PingResult(_srv('quick'), 30),
        PingResult(_srv('mid'), 150),
        PingResult(_srv('dead'), -1),
      ];
      final best = PingService.fastest(results);
      expect(best, isNotNull);
      expect(best!.name, 'quick');
    });

    test('returns null when all failed', () {
      final results = <PingResult>[
        PingResult(_srv('a'), -1),
        PingResult(_srv('b'), -1),
      ];
      expect(PingService.fastest(results), isNull);
    });

    test('returns null on empty list', () {
      expect(PingService.fastest(<PingResult>[]), isNull);
    });
  });

  group('flagEmoji', () {
    test("maps 'DE' -> 🇩🇪", () {
      expect(flagEmoji('DE'), '🇩🇪');
    });

    test('is case-insensitive', () {
      expect(flagEmoji('de'), '🇩🇪');
    });

    test('null / invalid length -> 🌐', () {
      expect(flagEmoji(null), '🌐');
      expect(flagEmoji(''), '🌐');
      expect(flagEmoji('D'), '🌐');
      expect(flagEmoji('DEU'), '🌐');
    });
  });

  group('VpnEndpoint.parse', () {
    test('vless URI -> host/port', () {
      final e = VpnEndpoint.parse(
          'vless://56ef4bcb-fa50-4bcf-aaaa-bbbbbbbbbbbb@de.example.net:8443?security=tls#Germany');
      expect(e, const VpnEndpoint('de.example.net', 8443));
    });

    test('trojan URI -> host/port', () {
      final e = VpnEndpoint.parse('trojan://secret@tj.example.org:443#TJ');
      expect(e?.host, 'tj.example.org');
      expect(e?.port, 443);
    });

    test('vmess base64 JSON -> add/port', () {
      const json = '{"v":"2","ps":"NL","add":"nl.example.com","port":"2053","id":"x"}';
      final uri = 'vmess://${base64.encode(utf8.encode(json))}';
      expect(VpnEndpoint.parse(uri), const VpnEndpoint('nl.example.com', 2053));
    });

    test('shadowsocks با اعتبارسنجیِ انکدشده و هاست خام', () {
      final creds = base64.encode(utf8.encode('aes-256-gcm:pass'));
      final e = VpnEndpoint.parse('ss://$creds@ss.example.io:8388#SS');
      expect(e, const VpnEndpoint('ss.example.io', 8388));
    });

    test('shadowsocksِ کاملاً انکدشده (شکل قدیمی)', () {
      final all = base64.encode(utf8.encode('aes-256-gcm:pass@old.example.io:9999'));
      expect(VpnEndpoint.parse('ss://$all#SS'), const VpnEndpoint('old.example.io', 9999));
    });

    test('ورودی نامعتبر یا ناشناخته -> null', () {
      expect(VpnEndpoint.parse(null), isNull);
      expect(VpnEndpoint.parse(''), isNull);
      expect(VpnEndpoint.parse('چیزی که لینک نیست'), isNull);
      expect(VpnEndpoint.parse('http://example.com:80'), isNull); // پروتکل پشتیبانی‌نشده
      expect(VpnEndpoint.parse('vmess://not-base64!!'), isNull);
    });

    test('پورت خارج از بازه -> null', () {
      expect(VpnEndpoint.parse('vless://id@h.example.com:0#x'), isNull);
      expect(VpnEndpoint.parse('vless://id@h.example.com:70000#x'), isNull);
    });
  });

  group('PingService با probe ساختگی', () {
    VpnServerConfig srv(String name, String host, int port) => VpnServerConfig(
          name: name,
          country: 'DE',
          protocol: 'vless',
          premium: false,
          uri: 'vless://id@$host:$port#$name',
        );

    test('هر نتیجه به‌محض آماده شدن گزارش می‌شود (پینگ زنده)', () async {
      final latencies = {'a.example.com': 120, 'b.example.com': 30};
      final svc = PingService(
        null,
        probe: (host, port) async => latencies[host] ?? -1,
      );

      final streamed = <String>[];
      final out = await svc.pingAll(
        [srv('A', 'a.example.com', 443), srv('B', 'b.example.com', 443)],
        onEach: (r) => streamed.add('${r.server.name}=${r.ms}'),
      );

      expect(streamed.length, 2); // هر دو جداگانه گزارش شدند
      expect(out.first.server.name, 'B'); // سریع‌ترین اول
      expect(out.first.ms, 30);
    });

    test('سروری که مقصدش از لینک درنمی‌آید، بدون تماس شبکه -1 می‌گیرد', () async {
      var probeCalls = 0;
      final svc = PingService(
        null,
        probe: (host, port) async {
          probeCalls++;
          return 10;
        },
      );

      final broken = VpnServerConfig(
        name: 'X',
        country: null,
        protocol: 'vless',
        premium: false,
        uri: 'vless://example', // بدون host:port
      );

      expect(await svc.measure(broken), -1);
      expect(probeCalls, 0);
    });

    test('لیست خالی امن است', () async {
      final svc = PingService(null, probe: (h, p) async => 1);
      expect(await svc.pingAll([]), isEmpty);
    });
  });
  group('AppFailure.from — هرگز متن فنی به کاربر نرسد', () {
    DioException dio(
      DioExceptionType t, {
      int? status,
      Object? error,
      Object? data,
      Map<String, List<String>> headers = const {},
    }) =>
        DioException(
          requestOptions: RequestOptions(path: '/api/v1/configs'),
          type: t,
          error: error,
          response: status == null
              ? null
              : Response(
                  requestOptions: RequestOptions(path: '/x'),
                  statusCode: status,
                  data: data,
                  headers: Headers.fromMap(headers),
                ),
        );
    FailureKind kindOf(Object e) => AppFailure.from(e).kind;
    List<int> json(Map<String, Object?> m) => utf8.encode(jsonEncode(m));

    test('ECONNREFUSED (111) = سرور ما نمی‌پذیرد، نه «بدون اینترنت»', () {
      final e = dio(
        DioExceptionType.connectionError,
        error: const SocketException('Connection refused',
            osError: OSError('Connection refused', 111)),
      );
      expect(kindOf(e), FailureKind.serverRefused);
    });

    test('شکست DNS: با شبکه = hostNotFound، بدون شبکه = offline', () async {
      const e = SocketException("Failed host lookup: 'api.example.com'",
          osError: OSError('No address associated with hostname', 7));
      final f = AppFailure.from(e);
      expect(f.kind, FailureKind.hostNotFound);
      expect((await AppFailure.refine(f, hasNetwork: () async => true)).kind,
          FailureKind.hostNotFound);
      expect((await AppFailure.refine(f, hasNetwork: () async => false)).kind,
          FailureKind.offline);
    });

    test('حالت هواپیما با آدرس IP (ENETUNREACH) = offline', () {
      const e = SocketException('Network is unreachable',
          osError: OSError('Network is unreachable', 101));
      expect(kindOf(e), FailureKind.offline);
    });

    test('reset وسط راه = connectionDropped (رایج در DPI)', () {
      expect(
          kindOf(dio(DioExceptionType.connectionError,
              error: const SocketException('Connection reset by peer',
                  osError: OSError('Connection reset by peer', 104)))),
          FailureKind.connectionDropped);
      expect(
          kindOf(dio(DioExceptionType.connectionError,
              error: const HttpException('Connection closed before full header was received'))),
          FailureKind.connectionDropped);
    });

    test('تایم‌اوت اتصال از تایم‌اوت پاسخ جداست', () {
      expect(kindOf(dio(DioExceptionType.connectionTimeout)), FailureKind.connectTimeout);
      for (final t in [
        DioExceptionType.sendTimeout,
        DioExceptionType.receiveTimeout,
        DioExceptionType.transformTimeout,
      ]) {
        expect(kindOf(dio(t)), FailureKind.responseTimeout, reason: t.name);
      }
      expect(kindOf(TimeoutException('x')), FailureKind.responseTimeout);
    });

    test('TLS داخل DioExceptionType.unknown باز می‌شود؛ ساعتِ عقب = clockWrong', () {
      final e = dio(DioExceptionType.unknown,
          error: const HandshakeException('CERTIFICATE_VERIFY_FAILED'));
      expect(AppFailure.from(e, now: () => DateTime.utc(2026, 10, 1)).kind,
          FailureKind.insecureConnection);
      expect(AppFailure.from(e, now: () => DateTime.utc(2019, 1, 1)).kind,
          FailureKind.clockWrong);
    });

    test('pin نخورد = identityMismatch', () {
      expect(kindOf(dio(DioExceptionType.badCertificate)), FailureKind.identityMismatch);
    });

    test('401/403 بر اساس کد خطای بک‌اند (بدنه‌ی بایتی)', () {
      expect(
          kindOf(dio(DioExceptionType.badResponse,
              status: 401, data: json({'error': 'stale_timestamp'}))),
          FailureKind.clockWrong);
      expect(
          kindOf(dio(DioExceptionType.badResponse,
              status: 401, data: json({'error': 'needs_reattest'}))),
          FailureKind.deviceNotVerified);
      expect(
          kindOf(dio(DioExceptionType.badResponse,
              status: 403, data: json({'error': 'bad_signature'}))),
          FailureKind.deviceNotVerified);
      expect(
          kindOf(dio(DioExceptionType.badResponse,
              status: 403, data: {'error': 'attestation_failed'})),
          FailureKind.deviceRejected);
      // 403 بدون کدِ ما = CDN/فایروال
      expect(kindOf(dio(DioExceptionType.badResponse, status: 403)), FailureKind.accessDenied);
      expect(
          kindOf(dio(DioExceptionType.badResponse, status: 403, headers: {
            'content-type': ['text/html; charset=utf-8'],
          })),
          FailureKind.captivePortal);
    });

    test('بقیه‌ی کدهای HTTP', () {
      FailureKind st(int c) => kindOf(dio(DioExceptionType.badResponse, status: c));
      expect(st(302), FailureKind.captivePortal);
      for (final c in [400, 404, 405, 410, 422]) {
        expect(st(c), FailureKind.appOutOfSync, reason: '$c');
      }
      expect(st(409), FailureKind.conflict);
      expect(st(426), FailureKind.outdatedApp);
      expect(st(429), FailureKind.rateLimited);
      expect(st(500), FailureKind.serverError);
      for (final c in [502, 503, 504, 522]) {
        expect(st(c), FailureKind.serviceUnavailable, reason: '$c');
      }
    });

    test('429 با Retry-After ثانیه‌ها را در پیام می‌آورد', () {
      final f = AppFailure.from(dio(DioExceptionType.badResponse, status: 429, headers: {
        'retry-after': ['42'],
      }));
      expect(f.retryAfter, const Duration(seconds: 42));
      expect(f.message(S.en), contains('42 seconds'));
      expect(f.message(S.fa), contains('۴۲'));
      expect(AppFailure.from(dio(DioExceptionType.badResponse, status: 429)).message(S.en),
          contains('a minute'));
    });

    test('پاکت: HTML = پورتال، key_id/نسخه‌ی ناشناس = اپ قدیمی، tag = نامعتبر', () {
      expect(kindOf(const ConfigProtocolException(ProtocolFault.notOurs, networkPage: true)),
          FailureKind.captivePortal);
      expect(kindOf(const ConfigProtocolException(ProtocolFault.unknownKey)),
          FailureKind.outdatedApp);
      expect(kindOf(const ConfigProtocolException(ProtocolFault.unsupportedVersion)),
          FailureKind.outdatedApp);
      expect(kindOf(const ConfigProtocolException(ProtocolFault.decryptFailed)),
          FailureKind.invalidResponse);
      expect(kindOf(const ConfigProtocolException(ProtocolFault.notOurs)),
          FailureKind.invalidResponse);
      // StateError خام دیگر «اپ قدیمی» نیست: تطبیق رشته حذف شد
      expect(kindOf(StateError('unknown key_id 2')), FailureKind.unknown);
    });

    test('دستگاه و VPN', () {
      expect(kindOf(const DeviceKeyException('x')), FailureKind.deviceKeyUnavailable);
      expect(kindOf(PlatformException(code: 'STRONGBOX_ERROR')), FailureKind.deviceKeyUnavailable);
      expect(kindOf(const SecureStorageException('x')), FailureKind.secureStorage);
      expect(kindOf(const IntegrityException('x')), FailureKind.integrityUnavailable);
      expect(kindOf(const VpnException(VpnFault.permissionDenied)), FailureKind.vpnPermission);
      expect(kindOf(const VpnException(VpnFault.badConfig)), FailureKind.badServerConfig);
      expect(kindOf(const VpnException(VpnFault.startTimeout)), FailureKind.vpnStartFailed);
      expect(kindOf(const VpnException(VpnFault.stopFailed)), FailureKind.disconnectFailed);
      expect(AppFailure.from(const VpnException(VpnFault.cancelled)).silent, isTrue);
    });

    test('هر دسته در هر دو زبان پیام غیرخالی و بدون جزئیات فنی دارد', () {
      for (final k in FailureKind.values) {
        final f = AppFailure(k, detail: 'SocketException address = 127.0.0.1, port = 50468');
        for (final s in [S.fa, S.en]) {
          final msg = f.message(s);
          if (k == FailureKind.cancelled) {
            expect(msg, isEmpty);
            continue;
          }
          expect(msg, isNotEmpty, reason: '${k.name}/${identical(s, S.fa) ? 'fa' : 'en'}');
          for (final leak in ['127.0.0.1', '50468', 'Exception', 'Dio', 'errno', 'http']) {
            expect(msg.contains(leak), isFalse, reason: '${k.name} leaks $leak');
          }
        }
        expect(f.code, isNot(contains('127.0.0.1')));
      }
    });

    test('اسکرین‌شات واقعی: پیام بدون آدرس، لاگ هم بدون آدرس', () {
      final e = dio(
        DioExceptionType.connectionError,
        error: const SocketException('Connection refused',
            osError: OSError('Connection refused', 111), port: 50468),
      );
      final f = AppFailure.from(e);
      expect(f.message(S.en), isNot(contains('50468')));
      expect(f.detail, contains('Connection refused'));
      expect(f.detail, isNot(contains('50468')));
    });
  });

  group('SecureConfigClient.parseConfigs', () {
    test('یک مورد خراب کل فهرست را نمی‌کشد', () {
      final list = SecureConfigClient.parseConfigs({
        'configs': [
          {'name': 'A', 'protocol': 'vless', 'config': 'vless://a'},
          {'name': 'broken'}, // بدون protocol/config
        ],
      });
      expect(list.map((s) => s.name), ['A']);
    });

    test('هیچ مورد سالم = badPayload، فهرست خالی = بدون خطا', () {
      expect(
          () => SecureConfigClient.parseConfigs({
                'configs': [
                  {'x': 1}
                ]
              }),
          throwsA(isA<ConfigProtocolException>()));
      expect(SecureConfigClient.parseConfigs({'configs': []}), isEmpty);
      expect(() => SecureConfigClient.parseConfigs({}), throwsA(isA<ConfigProtocolException>()));
    });
  });

  group('S.ago — زمان نسبیِ کشِ آفلاین', () {
    test('فارسی با ارقام فارسی', () {
      final now = DateTime.now();
      expect(S.fa.ago(now.subtract(const Duration(minutes: 5))), '۵ دقیقه پیش');
      expect(S.fa.ago(now.subtract(const Duration(hours: 2))), '۲ ساعت پیش');
      expect(S.fa.ago(now.subtract(const Duration(days: 3))), '۳ روز پیش');
    });

    test('انگلیسی با مفرد/جمع', () {
      final now = DateTime.now();
      expect(S.en.ago(now.subtract(const Duration(hours: 1))), '1 hour ago');
      expect(S.en.ago(now.subtract(const Duration(hours: 4))), '4 hours ago');
    });

    test('زمان نامعلوم', () {
      expect(S.en.ago(null), 'an unknown time');
      expect(S.fa.ago(DateTime.fromMillisecondsSinceEpoch(0)), 'زمانی نامشخص');
    });
  });
}
