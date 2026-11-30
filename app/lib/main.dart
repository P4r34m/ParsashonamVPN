import 'dart:io' show Platform;
import 'dart:ui' show PlatformDispatcher;

import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart' show kReleaseMode;
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:provider/provider.dart';
import 'package:sodium_libs/sodium_libs_sumo.dart';

import 'config.dart';
import 'l10n/strings.dart';
import 'security/cert_pinning.dart';
import 'security/device_signer.dart';
import 'security/integrity_provider.dart';
import 'security/secure_config_client.dart';
import 'security/vpn_manifest.dart';
import 'services/ads_service.dart';
import 'services/direct_api_adapter.dart';
import 'services/diagnostic_log.dart';
import 'services/app_update_service.dart';
import 'services/app_failure.dart';
import 'services/app_usage.dart';
import 'services/ping_service.dart';
import 'services/settings_service.dart';
import 'services/vpn_connection_service.dart';
import 'state/app_state.dart';
import 'theme.dart';
import 'ui/root_gate.dart';
import 'ui/widgets/failure_notices.dart';
import 'ui/widgets/failure_view.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();

  // خطای رهاشده‌ی async (مثلاً onTap) نباید بی‌صدا گم شود؛ متن فنی فقط در لاگ.
  PlatformDispatcher.instance.onError = (e, st) {
    debugPrint('[uncaught] ${AppFailure.from(e)}');
    debugPrintStack(stackTrace: st);
    return true;
  };
  // در release، به‌جای جعبه‌ی خاکستریِ خالی (یا متن استثنا در debug) یک پیام ساده.
  if (kReleaseMode) {
    ErrorWidget.builder = (_) => const Center(child: Icon(Icons.error_outline, color: Colors.white24));
  }

  // هر دو پیش از runApp بودند؛ شکستشان = اپ بی‌صدا بسته می‌شد یا صفحه‌ی خالی.
  final SodiumSumo sodium;
  try {
    sodium = await SodiumSumoInit.init();
  } catch (e) {
    debugPrint('[startup] libsodium: $e');
    runApp(const StartupFailureApp(AppFailure(FailureKind.cryptoUnavailable)));
    return;
  }
  final VpnManifest manifest;
  try {
    manifest = await VpnManifest.loadFromAsset();
    if (manifest.keys.isEmpty || manifest.activeKeyId == null) {
      throw const FormatException('manifest has no active key');
    }
  } catch (e) {
    debugPrint('[startup] manifest: $e');
    runApp(const StartupFailureApp(AppFailure(FailureKind.appDamaged)));
    return;
  }

  final dio = AppConfig.certPins.isEmpty
      ? Dio(BaseOptions(baseUrl: AppConfig.apiBaseUrl))
      : buildPinnedDio(baseUrl: AppConfig.apiBaseUrl, pinsSha256B64: AppConfig.certPins);

  await DiagnosticLog.instance.restore();
  dio.interceptors.add(DiagnosticLog.instance.http);
  if (Platform.isAndroid) {
    dio.httpClientAdapter = DirectApiAdapter(dio.httpClientAdapter, AppConfig.certPins);
  }

  // بدون سقف زمانی، یک شبکه‌ی بی‌جواب کاربر را تا تایم‌اوت TCP سیستم‌عامل
  // روی صفحه‌ی اسپلش نگه می‌دارد (روی هر دو شاخه‌ی pinned و ساده اعمال می‌شود).
  dio.options.connectTimeout = const Duration(seconds: 8);
  dio.options.receiveTimeout = const Duration(seconds: 12);
  dio.options.sendTimeout = const Duration(seconds: 12);

  // در production کلید در StrongBox؛ برای تست روی امولاتور می‌توان SoftwareDeviceSigner() گذاشت.
  final DeviceSigner signer = StrongBoxDeviceSigner();

  final appVersion = await AppUpdateService.installedVersion() ?? AppConfig.appVersion;

  final client = SecureConfigClient(
    sodium: sodium,
    manifest: manifest,
    dio: dio,
    signer: signer,
    integrity: DevIntegrityProvider(), // production: Play Integrity واقعی
    appVersion: appVersion,
  );

  AppUsageMonitor(client.reportUsage).start();

  final vpn = VpnConnectionService();
  final app = AppState(
    configClient: client,
    settingsService: SettingsService(dio),
    vpn: vpn,
    pingService: PingService(vpn.delay),
    ads: AdsService(),
    appVersion: appVersion,
  )..bootstrap();

  runApp(
    ChangeNotifierProvider<AppState>.value(
      value: app,
      child: const FreeVpnApp(),
    ),
  );
}

class FreeVpnApp extends StatefulWidget {
  const FreeVpnApp({super.key});

  @override
  State<FreeVpnApp> createState() => _FreeVpnAppState();
}

class _FreeVpnAppState extends State<FreeVpnApp> {
  final _messengerKey = GlobalKey<ScaffoldMessengerState>();
  final _navigatorKey = GlobalKey<NavigatorState>();

  @override
  Widget build(BuildContext context) {
    // locale اگر null باشد یعنی «زبان سیستم»؛ آن وقت فلاتر خودش از میان
    // supportedLocales نزدیک‌ترین را انتخاب می‌کند و اگر هیچ‌کدام نبود، اولی.
    final locale = context.select<AppState, Locale?>((a) => a.locale);

    return MaterialApp(
      title: 'Parsashonam',
      debugShowCheckedModeBanner: false,
      theme: AppTheme.dark(),
      locale: locale,
      supportedLocales: AppStringsDelegate.supportedLocales,
      localizationsDelegates: const [
        AppStringsDelegate(),
        GlobalMaterialLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
      ],
      // جهت متن دیگر هاردکد نیست: GlobalWidgetsLocalizations بر اساس زبانِ
      // انتخاب‌شده RTL یا LTR را خودش اعمال می‌کند.
      scaffoldMessengerKey: _messengerKey,
      navigatorKey: _navigatorKey,
      // زیر Localizations است (S.of کار می‌کند) و روی همه‌ی مسیرها اثر دارد
      builder: (context, child) => FailureNotices(
        messengerKey: _messengerKey,
        navigatorKey: _navigatorKey,
        child: child!,
      ),
      home: const RootGate(),
    );
  }
}
