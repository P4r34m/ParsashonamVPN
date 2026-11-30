import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/l10n/strings.dart';
import 'package:freevpn/ui/widgets/app_update_button.dart';
import 'package:freevpn/ui/widgets/update_notice.dart';

void main() {
  test('formats download size in decimal megabytes for both locales', () {
    expect(S.fa.updateSize(65034079), 'حجم دانلود: ۶۵٫۰ مگابایت');
    expect(S.en.updateSize(65034079), 'Download size: 65.0 MB');
  });

  for (final bytes in <int?>[65034079, null]) {
    testWidgets('shows download size before starting the update ($bytes)', (tester) async {
      final result = Completer<int?>();
      await tester.pumpWidget(MaterialApp(
        locale: const Locale('en'),
        localizationsDelegates: const [AppStringsDelegate()],
        home: Scaffold(body: AppUpdateButton(
          url: 'https://example.test/app.apk',
          readSize: (url, token) => result.future,
        )),
      ));
      await tester.pumpAndSettle();
      expect(find.text(S.en.checkingUpdateSize), findsOneWidget);
      result.complete(bytes);
      await tester.pumpAndSettle();
      expect(find.text(bytes == null ? S.en.unknownUpdateSize : S.en.updateSize(bytes)), findsOneWidget);
      expect(tester.widget<FilledButton>(find.byWidgetPredicate((w) => w is FilledButton)).onPressed, isNotNull);
    });
  }

  for (final lang in ['fa', 'en']) {
    testWidgets('update can be reopened after Later ($lang)', (tester) async {
      final s = lang == 'fa' ? S.fa : S.en;
      await tester.pumpWidget(MaterialApp(
        locale: Locale(lang),
        supportedLocales: AppStringsDelegate.supportedLocales,
        localizationsDelegates: const [
          AppStringsDelegate(), GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate, GlobalCupertinoLocalizations.delegate,
        ],
        home: Builder(builder: (context) => Scaffold(
          appBar: AppBar(leadingWidth: 88, leading: UpdateAppBarButton(onPressed: () =>
            showDialog<void>(context: context, builder: (dialog) => Dialog(
              child: UpdateNotice(version: '1.0.7', url: 'https://example.test/app.apk',
                  onLater: () => Navigator.pop(dialog)),
            )),
          )),
        )),
      ));
      await tester.pumpAndSettle();
      await tester.tap(find.text(s.updateShort));
      await tester.pumpAndSettle();
      final title = find.text(s.updateTitle('1.0.7'));
      final logo = find.image(const AssetImage('assets/icon/logo_small.png'));
      expect(tester.getCenter(logo).dx, closeTo(tester.getCenter(title).dx, 1));
      expect(tester.widget<Text>(title).textAlign, TextAlign.center);
      expect(s.updateDownloadInfo.split('\n'), hasLength(2));
      expect(find.text(s.updateDownloadInfo), findsOneWidget);
      await tester.tap(find.text(s.updateLater));
      await tester.pumpAndSettle();
      expect(find.byType(Dialog), findsNothing);
      await tester.tap(find.text(s.updateShort));
      await tester.pumpAndSettle();
      expect(find.byType(UpdateNotice), findsOneWidget);
    });
  }
}
