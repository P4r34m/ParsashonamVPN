
import 'package:dio/dio.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/services/direct_api_adapter.dart';

class _StandardAdapter implements HttpClientAdapter {
  int calls = 0;

  @override
  Future<ResponseBody> fetch(RequestOptions options, Stream<Uint8List>? body, Future<void>? cancel) async {
    calls++;
    return ResponseBody.fromString('default', 200);
  }

  @override
  void close({bool force = false}) {}
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  const channel = MethodChannel('freevpn/direct_api');
  final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
  final options = RequestOptions(path: 'https://example.test/api/v1/configs', method: 'POST',
      headers: {'X-Test-Signature': 'signed'});
  late _StandardAdapter standard;
  late DirectApiAdapter adapter;

  setUp(() {
    standard = _StandardAdapter();
    adapter = DirectApiAdapter(standard, ['test-pin']);
  });
  tearDown(() => messenger.setMockMethodCallHandler(channel, null));

  test('ordinary networking keeps the existing adapter', () async {
    messenger.setMockMethodCallHandler(channel, (call) async => null);
    expect((await adapter.fetch(options, null, null)).statusCode, 200);
    expect(standard.calls, 1);
  });

  test('a selected network receives the original signed request and returns binary data', () async {
    messenger.setMockMethodCallHandler(channel, (call) async {
      if (call.method == 'network') return 15642012345;
      expect(call.arguments['network'], 15642012345);
      expect(call.arguments['headers']['X-Test-Signature'], 'signed');
      expect(call.arguments['body'], [1, 2, 3]);
      expect(call.arguments['pins'], ['test-pin']);
      return {'status': 200, 'headers': {'Content-Type': ['application/octet-stream']},
        'body': Uint8List.fromList([255, 0])};
    });
    final response = await adapter.fetch(options, Stream.value(Uint8List.fromList([1, 2, 3])), null);
    expect(response.headers['content-type'], ['application/octet-stream']);
    expect(await response.stream.expand((chunk) => chunk).toList(), [255, 0]);
    expect(standard.calls, 0);
  });

  test('a blocked route never retries the request through the VPN', () async {
    messenger.setMockMethodCallHandler(channel, (call) async {
      if (call.method == 'network') return 15642012345;
      throw PlatformException(code: 'DIRECT_NETWORK');
    });
    await expectLater(adapter.fetch(options, null, null), throwsA(isA<DioException>()));
    expect(standard.calls, 0);
  });
}
