import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:freevpn/ui/widgets/splash_logo.dart';

/// هیچ‌وقت جواب نمی‌دهد: مثل رمزگشاییِ گیرکرده روی گوشیِ کُند.
class _HangingBundle extends AssetBundle {
  @override
  Future<ByteData> load(String key) => Completer<ByteData>().future;
}

/// همیشه خطا می‌دهد: مثل فایلِ جاافتاده یا خراب.
class _BrokenBundle extends AssetBundle {
  @override
  Future<ByteData> load(String key) => Future.error(FlutterError('missing asset: $key'));
}

void main() {
  // باید با زمان‌بندیِ داخل ویجت یکی بمانند
  const animation = Duration(milliseconds: 1300);
  const precacheTimeout = Duration(milliseconds: 600);

  Widget host(Widget child, {bool reduceMotion = false, AssetBundle? bundle}) => MaterialApp(
        home: MediaQuery(
          data: MediaQueryData(disableAnimations: reduceMotion),
          child: Scaffold(
            body: Center(
              child: bundle == null ? child : DefaultAssetBundle(bundle: bundle, child: child),
            ),
          ),
        ),
      );

  /// فریم‌به‌فریم جلو می‌رود تا onFinished صدا زده شود و زمانش را برمی‌گرداند.
  Future<Duration> pumpUntilFinished(WidgetTester tester, int Function() finished) async {
    const frame = Duration(milliseconds: 16);
    var elapsed = Duration.zero;
    while (finished() == 0) {
      if (elapsed > const Duration(seconds: 5)) fail('onFinished هیچ‌وقت صدا زده نشد');
      await tester.pump(frame);
      elapsed += frame;
    }
    return elapsed;
  }

  T inLogo<T extends Widget>(WidgetTester tester) => tester.widget<T>(
        find.descendant(of: find.byType(SplashLogo), matching: find.byType(T)),
      );

  testWidgets('onFinished فقط بعد از نشستن عینک صدا زده می‌شود', (tester) async {
    var finished = 0;
    await tester.pumpWidget(host(SplashLogo(onFinished: () => finished++)));

    // وسط انیمیشن هنوز نباید تمام‌شده اعلام شود؛ وگرنه RootGate آن را قطع می‌کند
    final at = await pumpUntilFinished(tester, () => finished);
    expect(at, greaterThanOrEqualTo(animation));

    // و فقط یک بار
    await tester.pump(const Duration(seconds: 2));
    expect(finished, 1);
  });

  testWidgets('با «کاهش حرکت» مستقیم به حالت نهایی می‌رود', (tester) async {
    var finished = 0;
    await tester.pumpWidget(
      host(SplashLogo(onFinished: () => finished++), reduceMotion: true),
    );
    await tester.pump(); // فریم بعدی برای postFrameCallback
    expect(finished, 1);

    // حالت نهایی یعنی عینک سرِ جایش و لوگو کامل
    expect(inLogo<SlideTransition>(tester).position.value, Offset.zero);
    expect(inLogo<FadeTransition>(tester).opacity.value, 1.0);
    expect(inLogo<ScaleTransition>(tester).scale.value, 1.0);

    await tester.pump(const Duration(seconds: 2));
    expect(finished, 1);
  });

  testWidgets('هر دو لایه‌ی لوگو رندر می‌شوند', (tester) async {
    await tester.pumpWidget(host(const SplashLogo()));
    await tester.pump(const Duration(milliseconds: 1800));

    final images = tester.widgetList<Image>(find.byType(Image)).toList();
    final names = images
        .map((i) => (i.image as AssetImage).assetName)
        .toSet();
    expect(names, containsAll(<String>[
      'assets/icon/splash_base.png',
      'assets/icon/splash_glasses.png',
    ]));
  });

  testWidgets('اگر رمزگشاییِ تصویرها گیر کند، بعد از تایم‌اوت باز هم تمام می‌شود', (tester) async {
    var finished = 0;
    await tester.pumpWidget(
      host(SplashLogo(onFinished: () => finished++), bundle: _HangingBundle()),
    );

    // تا تایم‌اوت منتظرِ تصویرها می‌ماند (روی هیچ شروع نمی‌کند)، ولی نه تا ابد
    const waited = Duration(milliseconds: 500);
    await tester.pump(waited);
    expect(inLogo<FadeTransition>(tester).opacity.value, 0.0);

    final at = waited + await pumpUntilFinished(tester, () => finished);
    expect(at, greaterThanOrEqualTo(precacheTimeout + animation));

    await tester.pump(const Duration(seconds: 2));
    expect(finished, 1);
  });

  testWidgets('اگر پیش‌بارگذاریِ تصویرها خطا بدهد، بی‌معطلی شروع و تمام می‌شود', (tester) async {
    var finished = 0;
    await tester.pumpWidget(
      host(SplashLogo(onFinished: () => finished++), bundle: _BrokenBundle()),
    );

    final at = await pumpUntilFinished(tester, () => finished);
    expect(at, lessThan(precacheTimeout + animation));
    expect(tester.takeException(), isNull);

    await tester.pump(const Duration(seconds: 2));
    expect(finished, 1);
  });

  testWidgets('وقتی تصویرها آماده‌اند، بی‌معطلیِ تایم‌اوت شروع می‌شود', (tester) async {
    await tester.pumpWidget(host(const SizedBox()));
    final context = tester.element(find.byType(Scaffold));

    // رمزگشاییِ واقعی فقط بیرون از زمانِ جعلیِ تست انجام می‌شود؛ این هم ثابت می‌کند
    // که هر دو فایل باندل شده‌اند و سالم باز می‌شوند.
    final errors = <Object>[];
    await tester.runAsync(() => Future.wait([
          for (final name in ['assets/icon/splash_base.png', 'assets/icon/splash_glasses.png'])
            precacheImage(AssetImage(name), context, onError: (e, _) => errors.add(e)),
        ]));
    expect(errors, isEmpty);

    var finished = 0;
    await tester.pumpWidget(host(SplashLogo(onFinished: () => finished++)));
    final at = await pumpUntilFinished(tester, () => finished);
    expect(at, greaterThanOrEqualTo(animation));
    expect(at, lessThan(precacheTimeout + animation));
  });
}
