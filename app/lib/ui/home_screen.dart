import 'package:flutter/material.dart';
import '../config.dart';
import 'package:provider/provider.dart';

import '../l10n/strings.dart';
import '../services/app_failure.dart';
import '../services/vpn_connection_service.dart';
import '../state/app_state.dart';
import '../services/app_update_service.dart';
import '../services/settings_service.dart';
import 'widgets/update_notice.dart' show UpdateAppBarButton;
import 'server_list_screen.dart';
import 'settings_screen.dart';
import 'support_chat_screen.dart';
import 'tutorials_screen.dart';
import 'widgets/banner_ad_widget.dart';
import 'widgets/connect_button.dart';
import 'widgets/failure_view.dart';
import 'widgets/quota_card.dart';
import 'widgets/server_tile.dart';

class HomeScreen extends StatelessWidget {
  const HomeScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final app = context.watch<AppState>();

    // snackbarها در FailureNotices (زیر MaterialApp.builder) ساخته می‌شوند، نه اینجا.

    final updateUrl = app.settings.updateUrl;
    final showUpdate = SettingsService.hasUpdate(app.appVersion, app.settings.latestVersion)
        && AppUpdateService.canDownload(updateUrl);
    return Scaffold(
      appBar: AppBar(
        title: const FittedBox(fit: BoxFit.scaleDown, child: Text(AppConfig.appName)),
        leadingWidth: showUpdate ? 88 : null,
        leading: showUpdate ? UpdateAppBarButton(onPressed: () =>
          openUpdateDialog(context, updateUrl!, version: app.settings.latestVersion)) : null,
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(
              builder: (_) => TutorialsScreen(dio: app.settingsService.dio),
            )),
            child: Text(S.of(context).tutorials),
          ),
          IconButton(
            icon: const Icon(Icons.settings),
            onPressed: () => Navigator.push(
              context,
              MaterialPageRoute(builder: (_) => const SettingsScreen()),
            ),
          ),
        ],
      ),
      body: SafeArea(
        child: Column(
          children: [
            Expanded(
              child: CustomScrollView(
                slivers: [
                  if (app.settings.announcementEnabled &&
                      ((app.settings.announcementText?.isNotEmpty ?? false) || app.settings.announcementImageUrl != null))
                    SliverToBoxAdapter(
                      child: _announcement(context, app.settings.announcementText, app.settings.announcementImageUrl),
                    ),
                  if (app.configsStale && !_quotaReason(app))
                    SliverToBoxAdapter(child: _staleBanner(context, app)),
                  const SliverToBoxAdapter(child: QuotaCard()),
                  SliverFillRemaining(
                    hasScrollBody: false,
                    child: app.servers.isEmpty && app.loadFailure != null
                        ? _loadFailed(context, app, app.loadFailure!)
                        : Column(
                            mainAxisAlignment: MainAxisAlignment.center,
                            children: [
                              const SizedBox(height: 16),
                              ConnectButton(
                                state: (app.busy && !app.isConnected)
                                    ? ConnState.connecting
                                    : app.conn,
                                onTap: app.toggleConnection,
                              ),
                              const SizedBox(height: 24),
                              Text(
                                _statusText(S.of(context), app.conn),
                                style: Theme.of(context).textTheme.titleMedium,
                              ),
                              if (app.isConnected) _stats(context, app),
                              if (app.tunnelWarning != null)
                                _tunnelWarning(context, app.tunnelWarning!),
                              const SizedBox(height: 24),
                              _modeSelector(context, app),
                              const SizedBox(height: 16),
                              _currentServer(context, app),
                              const SizedBox(height: 16),
                            ],
                          ),
                  ),
                ],
              ),
            ),
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 4, 16, 8),
              child: SizedBox(
                width: double.infinity,
                child: OutlinedButton.icon(
                  icon: const Icon(Icons.chat_bubble_outline_rounded),
                  label: Text(S.of(context).reportAndChat),
                  onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(
                    builder: (_) => SupportChatScreen(chat: app.supportChat),
                  )),
                ),
              ),
            ),
            if (app.ads.enabled) BannerAdWidget(key: ValueKey(app.ads.generation), ads: app.ads),
          ],
        ),
      ),
    );
  }

  /// بنر فقط وقتی پنهان می‌شود که کارتِ سهمیه واقعاً همان علت را نشان می‌دهد.
  static bool _quotaReason(AppState app) => switch (app.staleReason?.kind) {
        FailureKind.quotaExhausted => app.quota?.isExhausted == true,
        FailureKind.subscriptionInactive => app.quota?.isInactive == true,
        _ => false,
      };

  /// هشدارِ پایدار (نه snackbar که محو شود): تا وقتی فهرست از کشِ آفلاین است
  /// روی صفحه می‌ماند، چون کاربر باید بداند کانفیگ‌ها ممکن است مرده باشند.
  Widget _staleBanner(BuildContext context, AppState app) {
    final s = S.of(context);
    const amber = Color(0xFFF59E0B);
    return Material(
      color: amber.withValues(alpha: 0.14),
      child: Padding(
        padding: const EdgeInsetsDirectional.fromSTEB(16, 8, 8, 8),
        child: Row(
          children: [
            const Icon(Icons.cloud_off, color: amber, size: 20),
            const SizedBox(width: 12),
            Expanded(
              child: Text(
                _staleText(s, app),
                style: Theme.of(context).textTheme.bodySmall,
              ),
            ),
            if (app.staleReason?.action != FailureAction.none)
              TextButton(
                onPressed: app.retryHome,
                child: Text(s.retryAction),
              ),
          ],
        ),
      ),
    );
  }

  /// علت شبکه‌ای = متن عمومی «ارتباط برقرار نشد»؛ علت قابل‌اقدام (ساعت، بروزرسانی،
  /// 429، رد دستگاه) = خودِ علت، چون «دوباره امتحان کن» آن‌ها را حل نمی‌کند.
  String _staleText(S s, AppState app) {
    final age = s.ago(app.configsFetchedAt);
    final reason = app.staleReason;
    if (reason == null) return s.staleBanner(age);
    return s.staleBannerBecause(age, reason.message(s));
  }

  /// هیچ سروری نداریم و دریافت هم نشد: به‌جای دکمه‌ی اتصالی که فقط «سروری نیست»
  /// می‌گفت، علت و راه‌حل را نشان بده.
  Widget _loadFailed(BuildContext context, AppState app, AppFailure f) {
    final s = S.of(context);
    return FailureView(
      failure: f,
      title: f.kind == FailureKind.noServers ? null : s.loadFailedTitle,
      onRetry: app.retryHome,
      updateUrl: app.settings.updateUrl,
      onUpdate: (url) => openUpdateDialog(context, url),
    );
  }

  /// «متصل» ولی بدون داده — درون‌خطی و پایدار تا وقتی وضعیت همین است.
  Widget _tunnelWarning(BuildContext context, AppFailure f) {
    const amber = Color(0xFFF59E0B);
    return Padding(
      padding: const EdgeInsets.fromLTRB(24, 10, 24, 0),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          const Icon(Icons.warning_amber_rounded, color: amber, size: 18),
          const SizedBox(width: 8),
          Flexible(
            child: Text(
              f.message(S.of(context)),
              style: Theme.of(context).textTheme.bodySmall?.copyWith(color: amber),
            ),
          ),
        ],
      ),
    );
  }

  Widget _announcement(BuildContext context, String? text, String? imageUrl) => ColoredBox(
        color: Theme.of(context).colorScheme.primary.withValues(alpha: 0.15),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          if (imageUrl != null)
            ConstrainedBox(
              constraints: const BoxConstraints(maxHeight: 180),
              child: Image.network(imageUrl, fit: BoxFit.contain, cacheWidth: 1080,
                semanticLabel: S.of(context).announcementImage,
                errorBuilder: (context, error, stack) => const SizedBox.shrink()),
            ),
          if (text != null && text.isNotEmpty)
            Padding(padding: const EdgeInsets.all(12), child: Text(text, textAlign: TextAlign.center)),
        ]),
      );

  String _statusText(S s, ConnState state) => switch (state) {
        ConnState.connected => s.connected,
        ConnState.connecting => s.connecting,
        ConnState.disconnected => s.disconnected,
      };

  Widget _stats(BuildContext context, AppState app) {
    final st = app.vpn.raw.value;
    if (st == null) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsets.only(top: 8),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          // مصرف تجمعیِ همین اتصال (هسته آن را با هر بار start از صفر می‌شمارد).
          // نرخ لحظه‌ای عمداً نمایش داده نمی‌شود: بیشتر وقت‌ها صفر است و چیزی نمی‌گوید،
          // در حالی که «چقدر مصرف کردم» هم مفید است هم مبنای سقف حجم خواهد بود.
          // محتوای عددی LTR است؛ داخل RTL سراسری باید صریحاً LTR شود.
          Directionality(
            textDirection: TextDirection.ltr,
            child: Text(
              '${st.duration}   ↓ ${_fmt(st.download)}   ↑ ${_fmt(st.upload)}',
              style: Theme.of(context).textTheme.bodySmall,
            ),
          ),
          const SizedBox(height: 2),
          Text(
            S.of(context).connectionUsage(_fmt(st.download + st.upload)),
            style: Theme.of(context).textTheme.bodySmall,
          ),
          const SizedBox(height: 6),
          _livePing(context, app),
        ],
      ),
    );
  }

  /// تأخیر سرورِ متصل. یک‌بار هنگام اتصال اندازه‌گیری می‌شود و بعد از آن فقط با
  /// دکمه‌ی کنارش — تا اندازه‌گیری دوره‌ای بی‌جهت باتری و سوکت مصرف نکند.
  Widget _livePing(BuildContext context, AppState app) {
    final small = Theme.of(context).textTheme.bodySmall;
    final s = S.of(context);
    final ms = app.connectedPing;

    final Widget value;
    if (app.connectedPinging) {
      value = const SizedBox(
        width: 14, height: 14,
        child: CircularProgressIndicator(strokeWidth: 2),
      );
    } else {
      value = PingBadge(ping: ms);
    }

    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Text(s.latency, style: small),
        value,
        const SizedBox(width: 4),
        IconButton(
          icon: const Icon(Icons.refresh, size: 16),
          padding: EdgeInsets.zero,
          constraints: const BoxConstraints(minWidth: 28, minHeight: 28),
          visualDensity: VisualDensity.compact,
          tooltip: s.measureAgain,
          onPressed: app.connectedPinging ? null : app.refreshConnectedPing,
        ),
      ],
    );
  }

  static String _fmt(int bytes) {
    const kb = 1024;
    const mb = kb * 1024;
    const gb = mb * 1024;
    if (bytes < kb) return '$bytes B';
    if (bytes < mb) return '${(bytes / kb).toStringAsFixed(1)} KB';
    // مصرف یک اتصال طولانی به‌راحتی از گیگابایت رد می‌شود
    if (bytes < gb) return '${(bytes / mb).toStringAsFixed(1)} MB';
    return '${(bytes / gb).toStringAsFixed(2)} GB';
  }

  Widget _modeSelector(BuildContext context, AppState app) {
    final s = S.of(context);
    return SegmentedButton<ConnectMode>(
      segments: [
        ButtonSegment(value: ConnectMode.auto, label: Text(s.fastest), icon: const Icon(Icons.bolt)),
        ButtonSegment(value: ConnectMode.manual, label: Text(s.manualPick), icon: const Icon(Icons.list)),
      ],
      selected: {app.mode},
      onSelectionChanged: (s) => app.setMode(s.first),
    );
  }

  Widget _currentServer(BuildContext context, AppState app) {
    final s = app.selected;
    final t = S.of(context);
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 16),
      child: Card(
        child: ListTile(
          leading: Text(s == null ? '🌐' : flagEmoji(s.country), style: const TextStyle(fontSize: 28)),
          title: Text(s?.name ?? t.chooseServer),
          subtitle: Text(app.mode == ConnectMode.auto ? t.autoFastest : (s?.protocol.toUpperCase() ?? '')),
          // پینگ زنده‌ی همین سرور، با همان رنگ‌بندی لیست سرورها
          trailing: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              if (s != null && !app.isConnected) PingBadge(ping: app.pingOf(s)),
              const SizedBox(width: 8),
              const Icon(Icons.chevron_left),
            ],
          ),
          onTap: () => Navigator.push(
            context,
            MaterialPageRoute(builder: (_) => const ServerListScreen()),
          ),
        ),
      ),
    );
  }
}
