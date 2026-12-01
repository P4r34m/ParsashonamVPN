import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/ui/tutorials_screen.dart';

void main() {
  testWidgets(
      'browse tutorial titles, retry a page and play the selected video',
      (tester) async {
    final dio = Dio();
    bool secondPageAvailable = false;
    bool playable = true;
    dio.interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
      final page = request.queryParameters['page'];
      if (page == 2 && !secondPageAvailable) {
        handler.reject(DioException(requestOptions: request));
        return;
      }
      final data = request.path.endsWith('/2')
          ? {
              'data': {
                'id': 2,
                'title': 'Connect',
                'video_url': playable
                    ? 'https://media.example/intro.mp4'
                    : 'file:///local'
              }
            }
          : {
              'data': [
                {'id': page, 'title': page == 1 ? 'Install' : 'Connect'}
              ],
              'last_page': 2,
              'current_page': page
            };
      handler.resolve(
          Response(requestOptions: request, data: data, statusCode: 200));
    }));
    final calls = <MethodCall>[];
    const channel = MethodChannel('freevpn/tutorials');
    final messenger = tester.binding.defaultBinaryMessenger;
    messenger.setMockMethodCallHandler(channel, (call) async {
      calls.add(call);
      return null;
    });
    addTearDown(() => messenger.setMockMethodCallHandler(channel, null));
    await tester.pumpWidget(MaterialApp(home: TutorialsScreen(dio: dio)));
    await tester.pumpAndSettle();
    expect(find.text('Install'), findsOneWidget);
    await tester.tap(find.text('More tutorials'));
    await tester.pumpAndSettle();
    expect(find.text('Could not load tutorials.'), findsOneWidget);
    secondPageAvailable = true;
    await tester.tap(find.text('Try again'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Connect'));
    await tester.pumpAndSettle();
    expect(calls.single.method, 'play');
    expect(calls.single.arguments['url'], 'https://media.example/intro.mp4');
    expect(calls.single.arguments['title'], 'Connect');
    playable = false;
    await tester.tap(find.text('Connect'));
    await tester.pumpAndSettle();
    expect(find.text('This video is unavailable.'), findsOneWidget);
    expect(calls.length, 1);
    dio.close();
  });
}
