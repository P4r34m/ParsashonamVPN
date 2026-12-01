import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/services/diagnostic_log.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('support report window uses elapsed time across local UTC offsets', () {
    final now = DateTime.utc(2026, 12, 1, 12);
    expect(DiagnosticLog.isRecent('2026-11-30 15:30:00 UTC+03:30  old', now), isFalse);
    expect(DiagnosticLog.isRecent('2026-11-30 07:00:01 UTC-05:00  kept', now), isTrue);
    expect(DiagnosticLog.isRecent('2026-12-01 12:00:00 UTCZ  tunnel-service TUN_READY', now), isTrue);
    expect(DiagnosticLog.isRecent('unknown time', now), isFalse);
  });

  test('merged support events keep their severity and sort by absolute time', () {
    final log = DiagnosticLog();
    addTearDown(log.dispose);
    final now = DateTime.now();
    log.configs('panel', 3, 0);
    final tunnel = '${localLogTime(now.subtract(const Duration(minutes: 2)))}  tunnel-service CORE_START_FAILED';
    final events = log.events(tunnel: tunnel);
    expect(events.map((e) => e.level), [SupportLogLevel.error, SupportLogLevel.info]);
    expect(log.report('test', tunnel: tunnel, level: SupportLogLevel.error), isNot(contains('source=panel')));
    expect(SupportLogLevel.warning, DiagnosticEvent.levelFor('real-delay results=3 responded=2 direct-unavailable=0'));
    expect(SupportLogLevel.error, DiagnosticEvent.levelFor('/api/v1/settings route=system http=503 API-DOWN-503'));
    expect(SupportLogLevel.info, DiagnosticEvent.levelFor('tunnel stopped-by-app'));
  });

  test('requested reports keep only recent allow-listed events at selected levels within the limit', () {
    final log = DiagnosticLog();
    addTearDown(log.dispose);
    final now = localLogTime(DateTime.now());
    final old = localLogTime(DateTime.now().subtract(const Duration(hours: 25)));
    final tunnel = [
      '$old  tunnel-service TUN_START_FAILED',
      '$now  tunnel-service ANDROID_REVOKED',
      '$now  tunnel-service TUN_READY',
      '$now  configs failure=NET-DNS retained=1 token=secret',
      '$now  /api/v1/configs route=wifi http=503 ref=secret',
      for (var i = 0; i < 80; i++) '$now  configs failure=NET-DNS retained=$i',
    ].join('\n');
    final report = log.requestedReport({SupportLogLevel.warning, SupportLogLevel.error}, 'empty', tunnel: tunnel);
    expect(report.length, lessThanOrEqualTo(2800));
    expect(report, contains('[ERROR] configs failure=NET-DNS retained=79'));
    expect(report, isNot(contains('retained=0\n')));
    expect(report, isNot(contains('secret')));
    final warning = log.requestedReport({SupportLogLevel.warning}, 'empty', tunnel: tunnel);
    expect(warning, contains('[WARNING] tunnel-service ANDROID_REVOKED'));
    expect(warning.split('\n'), hasLength(2));
    final errors = log.requestedReport({SupportLogLevel.error}, 'empty', tunnel: tunnel.split('\n').take(5).join('\n'));
    expect(errors, endsWith('\nempty'));
  });

  test('report identifies requests using safe fields and device timezone', () {
    final log = DiagnosticLog();
    addTearDown(log.dispose);
    final request = RequestOptions(
      path: 'https://private.example/api/v1/configs?token=hidden',
      headers: {'X-Sig': 'do-not-export'},
      extra: {'route': 'physical'},
    );
    final response = Response<dynamic>(
      requestOptions: request, statusCode: 200, data: 'secret-config',
      headers: Headers.fromMap({'X-Request-Id': ['123456abcdef']}),
    );
    log.http.onResponse(response, ResponseInterceptorHandler());
    log.configs('panel', 3, 0);
    final report = log.report('test');
    expect(report, contains('route=physical http=200 ref=123456abcdef'));
    expect(report, contains('source=panel count=3 public=0'));
    for (final secret in ['private.example', 'hidden', 'do-not-export', 'secret-config']) {
      expect(report, isNot(contains(secret)));
    }
    final now = DateTime.now();
    final minutes = now.timeZoneOffset.inMinutes;
    final offset = '${minutes < 0 ? '-' : '+'}${(minutes.abs() ~/ 60).toString().padLeft(2, '0')}:${(minutes.abs() % 60).toString().padLeft(2, '0')}';
    expect(localLogTime(now), endsWith('UTC$offset'));
  });
}
