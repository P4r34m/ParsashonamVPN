import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../l10n/strings.dart';
import '../services/app_update_service.dart';
import '../services/settings_service.dart';
import '../state/app_state.dart';
import 'home_screen.dart';
import 'widgets/update_notice.dart';
import 'widgets/external_vpn_notice.dart';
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
  bool _vpnNoticeDismissed = false;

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
      openUpdateDialog(context, url!, version: version);
    });
  }

  @override
  Widget build(BuildContext context) {
    final app = context.watch<AppState>();

    if (!app.externalVpn) _vpnNoticeDismissed = false;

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
    if (app.forceUpdate) return _Update(url: app.settings.updateUrl, version: app.settings.latestVersion);
    if (app.maintenance) {
      return _Maintenance(message: app.settings.maintenanceMessage);
    }
    if (app.externalVpn && !_vpnNoticeDismissed && !app.isConnected && !app.isConnecting) {
      return ExternalVpnNotice(
        check: app.checkExternalVpn,
        onContinue: () => setState(() => _vpnNoticeDismissed = true),
      );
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
  const _Update({required this.url, required this.version});
  final String? url;
  final String version;

  @override
  Widget build(BuildContext context) => Scaffold(
    body: SafeArea(child: Center(child: UpdateNotice(
      version: version, url: AppUpdateService.canDownload(url) ? url : null,
      onRetry: () => context.read<AppState>().bootstrap(),
    ))),
  );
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
