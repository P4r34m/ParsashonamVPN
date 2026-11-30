import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../l10n/strings.dart';
import '../services/app_update_service.dart';
import '../services/settings_service.dart';
import '../state/app_state.dart';
import 'home_screen.dart';
import 'widgets/app_update_button.dart';
import 'widgets/splash_logo.dart';

/// بر اساس وضعیت AppState صفحه‌ی مناسب را نشان می‌دهد.
class RootGate extends StatefulWidget {
  const RootGate({super.key});

  @override
  State<RootGate> createState() => _RootGateState();
}

class _RootGateState extends State<RootGate> {
  /// انیمیشن لود اول تمام شده؟ اگر بارگذاری سریع‌تر از انیمیشن تمام شود،
  /// بدون این پرچم عینک وسط سقوط قطع می‌شد و یک‌باره صفحه‌ی اصلی می‌آمد.
  bool _introDone = false;
  String? _offeredVersion;

  void _offerUpdate(AppState app) {
    final version = app.settings.latestVersion;
    final url = app.settings.updateUrl;
    if (_offeredVersion == version ||
        !SettingsService.hasUpdate(app.appVersion, version) ||
        !AppUpdateService.canDownload(url)) {
      return;
    }
    _offeredVersion = version;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted || app.forceUpdate || app.maintenance) return;
      showDialog<void>(
        context: context,
        builder: (context) => AlertDialog(
          title: Text(S.of(context).updateAvailable),
          content: AppUpdateButton(key: ValueKey(url), url: url!),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop(),
              child: Text(Localizations.localeOf(context).languageCode == 'fa'
                  ? 'بعداً'
                  : 'Later'),
            ),
          ],
        ),
      );
    });
  }

  @override
  Widget build(BuildContext context) {
    final app = context.watch<AppState>();

    if (app.loading || !_introDone) {
      return _Splash(
        // چرخنده فقط وقتی لازم است که انیمیشن تمام شده ولی بارگذاری هنوز نه
        showSpinner: _introDone && app.loading,
        onIntroFinished: () {
          // کارهای سنگینِ سمتِ اندروید تا نشستنِ عینک عقب افتاده بودند
          context.read<AppState>().startDeferredInit();
          if (mounted && !_introDone) setState(() => _introDone = true);
        },
      );
    }
    if (app.forceUpdate) return _Update(url: app.settings.updateUrl);
    if (app.maintenance) {
      return _Maintenance(message: app.settings.maintenanceMessage);
    }
    _offerUpdate(app);
    return const HomeScreen();
  }
}

class _Splash extends StatelessWidget {
  const _Splash({required this.showSpinner, required this.onIntroFinished});

  final bool showSpinner;
  final VoidCallback onIntroFinished;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            SplashLogo(size: 132, onFinished: onIntroFinished),
            const SizedBox(height: 28),
            // جا از قبل رزرو است تا ظاهر شدنِ چرخنده لوگو را جابه‌جا نکند
            SizedBox.square(
              dimension: 28,
              child: AnimatedOpacity(
                opacity: showSpinner ? 1 : 0,
                duration: const Duration(milliseconds: 300),
                // چرخنده‌ی نامرئی هم هر فریم تیک می‌خورد و در تمام انیمیشنِ لوگو
                // کار بیهوده می‌ساخت؛ تا وقتی دیده نمی‌شود، تیکرش خاموش است.
                child: TickerMode(
                  enabled: showSpinner,
                  child: const CircularProgressIndicator(strokeWidth: 2.5),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _Update extends StatelessWidget {
  const _Update({this.url});
  final String? url;
  @override
  Widget build(BuildContext context) {
    final s = S.of(context);
    return Scaffold(
      body: Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(Icons.system_update,
                  size: 72, color: Color(0xFF3B82F6)),
              const SizedBox(height: 16),
              Text(s.updateAvailable, style: const TextStyle(fontSize: 20)),
              const SizedBox(height: 8),
              Text(s.updateRequired, textAlign: TextAlign.center),
              const SizedBox(height: 24),
              if (AppUpdateService.canDownload(url))
                AppUpdateButton(key: ValueKey(url), url: url!)
              else
                Text(
                  Localizations.localeOf(context).languageCode == 'fa'
                      ? 'لینک دانلود نسخه در دسترس نیست.'
                      : 'The update download link is unavailable.',
                  textAlign: TextAlign.center,
                ),
              const SizedBox(height: 8),
              // همیشه راه خروج بده تا صفحه dead-end نشود
              TextButton(
                onPressed: () => context.read<AppState>().bootstrap(),
                child: Text(s.retry),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _Maintenance extends StatelessWidget {
  const _Maintenance({this.message});
  final String? message;
  @override
  Widget build(BuildContext context) {
    final s = S.of(context);
    return Scaffold(
      body: Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(Icons.build_circle_outlined,
                  size: 72, color: Color(0xFFF59E0B)),
              const SizedBox(height: 16),
              Text(s.maintenanceTitle, style: const TextStyle(fontSize: 20)),
              const SizedBox(height: 8),
              Text(message ?? s.maintenanceDefault,
                  textAlign: TextAlign.center),
              const SizedBox(height: 24),
              FilledButton.icon(
                icon: const Icon(Icons.refresh),
                label: Text(s.retry),
                onPressed: () => context.read<AppState>().bootstrap(),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
