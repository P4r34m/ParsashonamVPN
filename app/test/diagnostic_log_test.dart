import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/services/diagnostic_log.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('report identifies requests using safe fields and device timezone', () {
    final log = DiagnosticLog();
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
