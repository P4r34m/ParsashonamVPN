import 'dart:async';

import 'package:flutter/material.dart';

/// انیمیشن لود اول: آواتار از تاریکی ظاهر می‌شود، بعد عینک پیکسلی از بالا
/// می‌افتد و روی صورت می‌نشیند («Deal With It»).
///
/// عمداً بومی ساخته شده و نه با پخش ویدیو: نسخه‌ی webm فقط ۱۰۰×۱۰۰ پیکسل بود و
/// روی صفحه‌ی گوشی تار می‌شد؛ اینجا دو لایه‌ی ۳۶۰ پیکسلی (سرِ بی‌عینک + خودِ عینک)
/// جدا متحرک می‌شوند و روی هر تراکم صفحه‌ای شارپ می‌مانند.
///
/// در هر فریم فقط مقیاس، شفافیت و جابه‌جاییِ لایه‌ها عوض می‌شود و درختِ ویجت از
/// نو ساخته نمی‌شود؛ نسخه‌ی AnimatedBuilderیِ قبلی همه‌چیز را هر فریم می‌ساخت.
class SplashLogo extends StatefulWidget {
  const SplashLogo({super.key, this.size = 128, this.onFinished});

  final double size;

  /// وقتی عینک نشست صدا زده می‌شود، تا صفحه‌ی بعد انیمیشن را نیمه‌کاره قطع نکند.
  final VoidCallback? onFinished;

  @override
  State<SplashLogo> createState() => _SplashLogoState();
}

class _SplashLogoState extends State<SplashLogo> with SingleTickerProviderStateMixin {
  // زمان‌بندی به میلی‌ثانیه. «تلپ» باید دقیقاً با برخوردِ عینک شروع شود؛ در نسخه‌ی
  // قبلی بعد از سه بانس می‌آمد و به نظر بی‌ربط بود.
  static const _revealEnd = 450;
  static const _dropStart = 330;
  static const _impact = 710;
  static const _sinkEnd = 780;
  static const _settled = 980;
  static const _thudPeak = _impact + 80;
  static const _thudEnd = _impact + 300;
  static const _total = 1300;

  static const _base = AssetImage('assets/icon/splash_base.png');
  static const _glasses = AssetImage('assets/icon/splash_glasses.png');

  /// اگر رمزگشاییِ تصویرها گیر کند، کاربر نباید پشت اسپلش بماند.
  static const _precacheTimeout = Duration(milliseconds: 600);

  late final AnimationController _c = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: _total),
  )..addStatusListener((s) {
      if (s == AnimationStatus.completed) _finish();
    });

  bool _finished = false;
  bool _precacheRequested = false;
  Timer? _timeout;

  /// حداکثر یک بار، و همیشه بعد از فریم جاری.
  /// در مسیر «کاهش حرکت» تکمیل از داخل didChangeDependencies (یعنی وسط build)
  /// رخ می‌دهد و setState والد در آن لحظه خطای «setState during build» می‌داد.
  void _finish() {
    if (_finished) return;
    _finished = true;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) widget.onFinished?.call();
    });
  }

  // آواتار روی دایره‌ی تیره پررنگ می‌شود
  late final Animation<double> _reveal = _c.drive(
    CurveTween(curve: const Interval(0, _revealEnd / _total, curve: Curves.easeOut)),
  );

  // بزرگ شدن همراهِ ظاهر شدن، بعد «تلپ» لحظه‌ی برخورد: سریع بالا، آرام برگشت
  late final Animation<double> _scale = _c.drive(TweenSequence<double>([
    _step(Tween(begin: 0.86, end: 1.0), Curves.easeOutCubic, 0, _revealEnd),
    _hold(1.0, _revealEnd, _impact),
    _step(Tween(begin: 1.0, end: 1.05), Curves.easeOut, _impact, _thudPeak),
    _step(Tween(begin: 1.05, end: 1.0), Curves.easeInOut, _thudPeak, _thudEnd),
    _hold(1.0, _thudEnd, _total),
  ]));

  // عینک از کاملاً بیرونِ دایره با شتاب می‌افتد، لحظه‌ی برخورد کمی بیشتر فرو می‌رود
  // و نرم برمی‌گردد: یک فرودِ قاطع به‌جای bounceOut با سه بانسِ لرزان.
  static const _above = Offset(0, -0.5);
  static const _sunk = Offset(0, 0.025);
  late final Animation<Offset> _drop = _c.drive(TweenSequence<Offset>([
    _hold(_above, 0, _dropStart),
    _step(Tween(begin: _above, end: Offset.zero), Curves.easeIn, _dropStart, _impact),
    _step(Tween(begin: Offset.zero, end: _sunk), Curves.decelerate, _impact, _sinkEnd),
    _step(Tween(begin: _sunk, end: Offset.zero), Curves.easeInOut, _sinkEnd, _settled),
    _hold(Offset.zero, _settled, _total),
  ]));

  // وزنِ هر تکه همان مدتش به میلی‌ثانیه است؛ برای همین هر دنباله باید بی‌فاصله
  // از ۰ تا _total برود، وگرنه زمان‌ها کش می‌آیند و برخورد و «تلپ» از هم جدا می‌شوند.
  static TweenSequenceItem<T> _step<T>(Animatable<T> tween, Curve curve, int from, int to) =>
      TweenSequenceItem(tween: tween.chain(CurveTween(curve: curve)), weight: (to - from).toDouble());

  static TweenSequenceItem<T> _hold<T>(T value, int from, int to) =>
      TweenSequenceItem(tween: ConstantTween<T>(value), weight: (to - from).toDouble());

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    // احترام به تنظیمِ «کاهش حرکت» در دسترس‌پذیری: مستقیم به حالت نهایی برو.
    // خودِ ست‌کردنِ مقدار، وضعیت completed را اعلام می‌کند و _finish را صدا می‌زند؛
    // صدا زدنِ جداگانه‌ی onFinished اینجا همان باگِ «دو بار» بود.
    if (MediaQuery.disableAnimationsOf(context)) {
      _timeout?.cancel();
      if (_c.value < 1.0) _c.value = 1.0;
      return;
    }
    if (_precacheRequested) return;
    _precacheRequested = true;

    // تصویرها تا اولین نقاشی رمزگشایی نمی‌شدند؛ کنترلر زودتر راه می‌افتاد، فریم‌های
    // اول روی هیچ می‌گذشت و تصویرها وسط کار یک‌باره پیدا می‌شدند.
    _timeout = Timer(_precacheTimeout, _start);
    Future.wait([
      precacheImage(_base, context, onError: _precacheFailed),
      precacheImage(_glasses, context, onError: _precacheFailed),
    ]).then((_) => _start());
  }

  // precacheImage در خطا هم کامل می‌شود؛ خطا فقط یعنی بی‌معطلی شروع کن
  static void _precacheFailed(Object error, StackTrace? stack) =>
      debugPrint('SplashLogo: precache failed: $error');

  /// هم تایم‌اوت و هم آماده شدنِ تصویرها صدایش می‌زنند؛ فقط اولی اثر دارد.
  void _start() {
    _timeout?.cancel();
    if (!mounted || _c.status != AnimationStatus.dismissed) return;
    _c.forward();
  }

  @override
  void dispose() {
    _timeout?.cancel();
    _c.dispose();
    super.dispose();
  }

  // تصویرِ خراب نباید جعبه‌ی خطای دیباگ روی اسپلش بیندازد؛ انیمیشن ادامه می‌دهد
  static Widget _nothing(BuildContext context, Object error, StackTrace? stack) =>
      const SizedBox.shrink();

  @override
  Widget build(BuildContext context) {
    // چرخنده‌ی زیرِ لوگو حتی وقتی نامرئی است هر فریم می‌چرخد؛ این مرز نمی‌گذارد
    // لوگو به‌خاطر آن دوباره نقاشی شود، و برعکس.
    return RepaintBoundary(
      child: SizedBox.square(
        dimension: widget.size,
        child: ScaleTransition(
          scale: _scale,
          child: Stack(
            fit: StackFit.expand,
            children: [
              // تاریکیِ ابتدایی. به‌جای لایه‌ی سیاهِ نیمه‌شفاف روی تصویر (یک لایه‌ی
              // شفافِ اضافه در هر فریم)، خودِ تصویر روی این دایره پررنگ می‌شود.
              const DecoratedBox(
                decoration: BoxDecoration(color: Colors.black, shape: BoxShape.circle),
              ),
              FadeTransition(
                opacity: _reveal,
                // فایل از قبل دایره‌ای و شفاف بریده شده، پس برشِ زمان اجرا نمی‌خواهد
                child: const Image(
                  image: _base,
                  fit: BoxFit.cover,
                  filterQuality: FilterQuality.medium,
                  errorBuilder: _nothing,
                ),
              ),
              // فقط عینک بریده می‌شود، تا به نظر برسد از لبه‌ی دایره داخل می‌افتد
              ClipOval(
                child: SlideTransition(
                  position: _drop,
                  child: const Image(
                    image: _glasses,
                    fit: BoxFit.cover,
                    // none (نزدیک‌ترین پیکسل) الگوی عینک را در جابه‌جاییِ زیرپیکسلی و
                    // بزرگ‌شدنِ «تلپ» می‌لرزاند؛ خودِ فایل هم لبه‌ی نرم دارد و در
                    // اندازه‌ی نمایش (تقریباً ۱:۱) low تیزی‌اش را کم نمی‌کند.
                    filterQuality: FilterQuality.low,
                    errorBuilder: _nothing,
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
