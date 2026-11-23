import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../l10n/strings.dart';
import '../../services/app_failure.dart';
import '../../state/app_state.dart';
import '../../theme.dart';

/// باز کردن لینک بروزرسانی؛ شکستش (نبودِ مرورگر، URL خرابِ ادمین) پیام دارد.
Future<void> openUpdateLink(AppState app, String url) async {
  var ok = false;
  try {
    final uri = Uri.parse(url);
    ok = await launchUrl(uri, mode: LaunchMode.externalApplication);
  } catch (_) {
    ok = false;
  }
  if (!ok) app.showFailure(const AppFailure(FailureKind.cannotOpenLink));
}

IconData _iconFor(AppFailure f) => switch (f.kind) {
      FailureKind.offline || FailureKind.hostNotFound => Icons.wifi_off_rounded,
      FailureKind.clockWrong => Icons.schedule_rounded,
      FailureKind.outdatedApp || FailureKind.appOutOfSync => Icons.system_update_rounded,
      FailureKind.deviceRejected ||
      FailureKind.deviceNotVerified ||
      FailureKind.identityMismatch ||
      FailureKind.insecureConnection =>
        Icons.gpp_bad_outlined,
      FailureKind.rateLimited => Icons.hourglass_top_rounded,
      FailureKind.quotaExhausted => Icons.data_usage_rounded,
      FailureKind.deviceDisabled || FailureKind.subscriptionInactive => Icons.block_rounded,
      FailureKind.noServers => Icons.dns_outlined,
      FailureKind.captivePortal => Icons.login_rounded,
      _ => Icons.cloud_off_rounded,
    };

/// حالت خطای «تمام‌بدنه»: جای دکمه‌ی اتصال را می‌گیرد وقتی هیچ سروری نداریم.
/// پیام + کد کوتاه + یک دکمه‌ی اصلی (تلاش دوباره / بروزرسانی).
class FailureView extends StatelessWidget {
  const FailureView({
    super.key,
    required this.failure,
    this.title,
    this.onRetry,
    this.updateUrl,
    this.onUpdate,
  });

  final AppFailure failure;
  final String? title;
  final VoidCallback? onRetry;
  final String? updateUrl;
  final void Function(String url)? onUpdate;

  @override
  Widget build(BuildContext context) {
    final s = S.of(context);
    final theme = Theme.of(context);
    final wantsUpdate = failure.action == FailureAction.update && updateUrl != null && onUpdate != null;
    final canRetry = failure.action != FailureAction.none && onRetry != null;

    return Center(
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(24),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(_iconFor(failure), size: 64, color: const Color(0xFFF59E0B)),
            const SizedBox(height: 16),
            if (title != null) ...[
              Text(title!, style: theme.textTheme.titleMedium, textAlign: TextAlign.center),
              const SizedBox(height: 8),
            ],
            Text(failure.message(s), textAlign: TextAlign.center),
            const SizedBox(height: 20),
            if (wantsUpdate)
              FilledButton.icon(
                icon: const Icon(Icons.download),
                label: Text(s.updateAction),
                onPressed: () => onUpdate!(updateUrl!),
              )
            else if (canRetry)
              FilledButton.icon(
                icon: const Icon(Icons.refresh),
                label: Text(s.retryAction),
                onPressed: onRetry,
              ),
            const SizedBox(height: 12),
            Text(
              s.errorCode(failure.code),
              style: theme.textTheme.bodySmall?.copyWith(color: Colors.white38),
            ),
          ],
        ),
      ),
    );
  }
}

/// وقتی حتی AppState هم ساخته نمی‌شود (libsodium بالا نیامد یا manifest ناقص است).
/// قبلاً main() پرتاب می‌کرد و کاربر فقط صفحه‌ی خالی/بسته شدن اپ را می‌دید.
class StartupFailureApp extends StatelessWidget {
  const StartupFailureApp(this.failure, {super.key});

  final AppFailure failure;

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      title: 'Parsashonam',
      debugShowCheckedModeBanner: false,
      theme: AppTheme.dark(),
      supportedLocales: AppStringsDelegate.supportedLocales,
      localizationsDelegates: const [
        AppStringsDelegate(),
        GlobalMaterialLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
      ],
      home: Scaffold(body: SafeArea(child: FailureView(failure: failure))),
    );
  }
}
