import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../l10n/strings.dart';
import '../services/app_failure.dart';
import '../state/app_state.dart';
import 'widgets/server_tile.dart';

class ServerListScreen extends StatefulWidget {
  const ServerListScreen({super.key});

  @override
  State<ServerListScreen> createState() => _ServerListScreenState();
}

class _ServerListScreenState extends State<ServerListScreen> {
  Widget _silentHint(BuildContext context, String message) => Padding(
        padding: const EdgeInsets.fromLTRB(8, 4, 8, 12),
        child: Row(
          children: [
            const Icon(Icons.wifi_tethering_error_rounded, color: Color(0xFFF59E0B), size: 20),
            const SizedBox(width: 10),
            Expanded(
              child: Text(
                message,
                style: Theme.of(context).textTheme.bodySmall,
              ),
            ),
          ],
        ),
      );

  @override
  void initState() {
    super.initState();
    // کاربر وارد این صفحه شده تا سرورها را مقایسه کند؛ پس همان لحظه پینگ تازه بگیر.
    // بعد از اولین فریم اجرا می‌شود تا notifyListeners وسط build صدا زده نشود.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      final app = context.read<AppState>();
      if (!app.pinging) app.pingAll();
    });
  }

  @override
  Widget build(BuildContext context) {
    final app = context.watch<AppState>();

    // مثل V2rayNG فهرست خودبه‌خود جابه‌جا نمی‌شود: با رسیدنِ هر نتیجه ردیف‌ها زیرِ انگشتِ
    // کاربر می‌پریدند. ترتیب همان ترتیبِ سرور است؛ حالت «سریع‌ترین» خودش بهترین را برمی‌دارد.
    final servers = app.servers;

    final s = S.of(context);
    final hint = app.directProbeUnavailable ? s.directProbeHint
        : app.allServersSilent ? const AppFailure(FailureKind.allServersSilent).message(s) : null;

    return Scaffold(
      appBar: AppBar(
        title: Text(s.chooseServer),
        actions: [
          IconButton(
            icon: app.pinging
                ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
                : const Icon(Icons.refresh),
            onPressed: app.pinging ? null : app.pingAll,
            tooltip: s.pingTest,
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () async {
          // refreshConfigs هرگز پرتاب نمی‌کند؛ نتیجه‌اش را خودمان اعلام می‌کنیم.
          final f = await app.refreshConfigs();
          if (!context.mounted) return;
          if (f != null && f.kind != FailureKind.noServers) {
            ScaffoldMessenger.of(context).showSnackBar(SnackBar(
              // با کش: خطای شبکه = «همان فهرست قبلی»؛ علت قابل‌اقدام = خودِ علت
              content: Text(app.configsStale && f.isNetwork ? s.refreshKeptOldList : f.message(s)),
            ));
          }
          await app.pingAll();
        },
        child: app.servers.isEmpty
            ? ListView(children: [
                const SizedBox(height: 160),
                Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 24),
                  child: Text(
                    (app.loadFailure ?? const AppFailure(FailureKind.noServers)).message(s),
                    textAlign: TextAlign.center,
                  ),
                ),
              ])
            : ListView.builder(
                padding: const EdgeInsets.all(8),
                itemCount: servers.length + (hint != null ? 1 : 0),
                itemBuilder: (context, index) {
                  // همه بی‌پاسخ: راهنمای درون‌خطی بالای فهرست، نه snackbar
                  if (hint != null) {
                    if (index == 0) return _silentHint(context, hint);
                    index--;
                  }
                  final s = servers[index];
                  final badge = app.badgeFor(s);
                  return ServerTile(
                    server: s,
                    ping: app.pingOf(s),
                    badge: badge == null ? null : (badge == 'public' ? S.of(context).badgePublic : S.of(context).badgePersonal),
                    selected: app.selected?.uri == s.uri,
                    onTap: () {
                      app.selectServer(s);
                      Navigator.pop(context);
                    },
                  );
                },
              ),
      ),
    );
  }
}
