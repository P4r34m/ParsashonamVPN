import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/ui/tutorials_screen.dart';

void main() {
  testWidgets(
    'opens nested folders with independent parent state and leaf playback',
    (tester) async {
      final dio = Dio();
      final parents = <int?>[];
      dio.interceptors.add(
        InterceptorsWrapper(
          onRequest: (r, h) {
            final id = r.queryParameters['category_id'] as int?;
            final detail = r.path == '/api/v1/tutorials/4';
            if (!detail) parents.add(id);
            final folder = switch (id) {
              null => 'Android',
              1 => 'IPv6',
              2 => 'Samsung',
              _ => null,
            };
            final rows = [
              if (folder != null)
                {'type': 'category', 'id': (id ?? 0) + 1, 'title': folder},
              if (id == null || id == 3)
                {
                  'type': 'tutorial',
                  'id': id == null ? 1 : 4,
                  'title': id == null ? 'Intro' : 'Setup',
                },
            ];
            h.resolve(
              Response(
                requestOptions: r,
                data: detail
                    ? {
                        'data': {
                          'id': 4,
                          'title': 'Setup',
                          'video_url': 'https://example.invalid/video.mp4',
                        },
                      }
                    : {'data': rows, 'last_page': 1},
              ),
            );
          },
        ),
      );
      final calls = <MethodCall>[];
      const channel = MethodChannel('freevpn/tutorials');
      tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(channel, (
        call,
      ) async {
        calls.add(call);
        return null;
      });
      addTearDown(
        () => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
          channel,
          null,
        ),
      );
      await tester.pumpWidget(MaterialApp(home: TutorialsScreen(dio: dio)));
      await tester.pumpAndSettle();
      expect(find.text('Intro'), findsOneWidget);
      for (final title in ['Android', 'IPv6', 'Samsung', 'Setup']) {
        await tester.tap(find.text(title));
        await tester.pumpAndSettle();
      }
      expect(parents, [null, 1, 2, 3]);
      expect(calls.single.arguments['title'], 'Setup');
      await tester.pageBack();
      await tester.pumpAndSettle();
      expect(find.text('Samsung'), findsOneWidget);
      expect(find.text('Setup'), findsNothing);
      dio.close();
    },
  );

  testWidgets(
    'browse tutorial titles, retry a page and play the selected video',
    (tester) async {
      final dio = Dio();
      bool secondPageAvailable = false;
      bool playable = true;
      dio.interceptors.add(
        InterceptorsWrapper(
          onRequest: (request, handler) {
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
                          : 'file:///local',
                    },
                  }
                : {
                    'data': [
                      {'id': page, 'title': page == 1 ? 'Install' : 'Connect'},
                    ],
                    'last_page': 2,
                    'current_page': page,
                  };
            handler.resolve(
              Response(requestOptions: request, data: data, statusCode: 200),
            );
          },
        ),
      );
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
    },
  );
}
