import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../l10n/strings.dart';
import '../../services/app_failure.dart';
import '../../services/app_update_service.dart';
import '../../state/app_state.dart';
import '../server_list_screen.dart';
import 'failure_view.dart';

/// تنها جایی که snackbar خطا ساخته می‌شود.
///
/// زیر MaterialApp.builder می‌نشیند تا روی هر صفحه‌ای (اصلی، فهرست سرورها،
/// تنظیمات) کار کند. قبلاً HomeScreen وسط build با addPostFrameCallback
/// snackbar می‌ساخت و state را دست‌کاری می‌کرد؛ و «تلاش دوباره» برای هر خطایی
/// کل bootstrap (و اسپلش) را از نو اجرا می‌کرد.
class FailureNotices extends StatefulWidget {
  const FailureNotices({
    super.key,
    required this.messengerKey,
    required this.navigatorKey,
    required this.child,
  });

  final GlobalKey<ScaffoldMessengerState> messengerKey;
  final GlobalKey<NavigatorState> navigatorKey;
  final Widget child;

  @override
  State<FailureNotices> createState() => _FailureNoticesState();
}

class _FailureNoticesState extends State<FailureNotices> {
  late final AppState _app = context.read<AppState>();

  @override
  void initState() {
    super.initState();
    _app.noticeTick.addListener(_show);
    // پیامی که پیش از ساخته شدن این ویجت در صف رفته (مثلاً از تایل، حین اسپلش)
    WidgetsBinding.instance.addPostFrameCallback((_) => _show());
  }

  @override
  void dispose() {
    _app.noticeTick.removeListener(_show);
    super.dispose();
  }

  void _show() {
    if (!mounted) return;
    final messenger = widget.messengerKey.currentState;
    if (messenger == null) return; // هنوز آماده نیست؛ پیام در صف می‌ماند
    final notice = _app.takeNotice();
    if (notice == null) return;

    final s = S.of(context);
    final f = notice.failure;
    messenger
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(
        content: Text(f.message(s)),
        duration: const Duration(seconds: 6),
        action: _action(f, notice, s),
      ));
  }

  SnackBarAction? _action(AppFailure f, Notice n, S s) {
    switch (f.action) {
      case FailureAction.retry:
        final retry = n.retry;
        if (retry == null) return null;
        return SnackBarAction(label: s.retryAction, onPressed: () => retry());
      case FailureAction.chooseServer:
        return SnackBarAction(
          label: s.chooseAnotherServer,
          onPressed: () => widget.navigatorKey.currentState?.push(
            MaterialPageRoute(builder: (_) => const ServerListScreen()),
          ),
        );
      case FailureAction.update:
        final url = _app.settings.updateUrl;
        if (!AppUpdateService.canDownload(url)) return null;
        return SnackBarAction(
          label: s.updateAction,
          onPressed: () {
            final navigatorContext = widget.navigatorKey.currentContext;
            if (navigatorContext != null) openUpdateDialog(navigatorContext, url!);
          },
        );
      case FailureAction.none:
        return null;
    }
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
