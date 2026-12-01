import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../l10n/strings.dart';
import '../services/tile_bridge.dart';
import '../state/app_state.dart';
import 'diagnostic_screen.dart';
import 'app_routing_screen.dart';
import 'widgets/share_app.dart';

class SettingsScreen extends StatelessWidget {
  const SettingsScreen({super.key});

  /// null در گزینه‌ها یعنی «زبان سیستم».
  static Future<void> _pickLanguage(BuildContext context, AppState app) async {
    final t = S.of(context);
    final choice = await showDialog<Object?>(
      context: context,
      builder: (ctx) => SimpleDialog(
        title: Text(t.language),
        children: [
          // نام هر زبان عمداً ترجمه نمی‌شود و به خط خودش می‌ماند؛ فقط گزینه‌ی
          // «زبان سیستم» باید به زبان جاری باشد.
          for (final item in [
            (null, t.languageSystem),
            (const Locale('fa'), 'فارسی'),
            (const Locale('en'), 'English'),
          ])
            ListTile(
              title: Text(item.$2),
              trailing: (app.locale?.languageCode ?? 'system') ==
                      (item.$1?.languageCode ?? 'system')
                  ? const Icon(Icons.check, color: Color(0xFF22C55E))
                  : null,
              onTap: () => Navigator.pop(ctx, item.$1 ?? 'system'),
            ),
        ],
      ),
    );

    if (choice == null) return; // دیالوگ بدون انتخاب بسته شد
    await app.setLocale(choice == 'system' ? null : choice as Locale);
  }

  @override
  Widget build(BuildContext context) {
    final app = context.watch<AppState>();
    final t = S.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(t.settingsTitle)),
      body: ListView(
        children: [
          ListTile(
            leading: const Icon(Icons.info_outline),
            title: Text(t.version),
            trailing: Text(app.appVersion),
          ),
          ListTile(
            leading: const Icon(Icons.refresh),
            title: Text(t.refetchConfigs),
            onTap: () async {
              final f = await app.refreshServerList();
              if (!context.mounted) return;
              ScaffoldMessenger.of(context).showSnackBar(SnackBar(
                // «به‌روز شد» فقط وقتی واقعاً از سرور آمده باشد
                content: Text(switch (f) {
                  null => t.configsUpdated,
                  _ when app.configsStale && f.isNetwork => t.refreshKeptOldList,
                  _ => f.message(t),
                }),
              ));
            },
          ),
          ListTile(
            leading: const Icon(Icons.alt_route),
            title: Text(t.routingTitle),
            onTap: () async {
              final saved = await Navigator.of(context).push<bool>(MaterialPageRoute(
                  builder: (_) => const AppRoutingScreen()));
              if (saved == true && context.mounted) {
                ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(t.routingSaved)));
              }
            },
          ),
          ListTile(
            leading: const Icon(Icons.share_outlined),
            title: Text(t.shareApp),
            onTap: () => shareApp(context, app.settings.updateUrl),
          ),
          ListTile(
            leading: const Icon(Icons.language),
            title: Text(t.language),
            // نام هر زبان به خطِ خودش نوشته می‌شود؛ ترجمه‌کردنش گمراه‌کننده است.
            subtitle: Text(switch (app.locale?.languageCode) {
              'fa' => 'فارسی',
              'en' => 'English',
              _ => t.languageSystem,
            }),
            onTap: () => _pickLanguage(context, app),
          ),
          ListTile(
            leading: const Icon(Icons.add_to_home_screen),
            title: Text(t.addTile),
            subtitle: Text(t.addTileSubtitle),
            onTap: () async {
              final added = await TileBridge.requestAddTile();
              if (!context.mounted) return;
              ScaffoldMessenger.of(context).showSnackBar(
                SnackBar(
                  // اندروید ۱۲ و پایین‌تر دیالوگ سیستمی ندارد
                  content: Text(added ? t.addTileRequested : t.addTileUnsupported),
                ),
              );
            },
          ),
          ListTile(
            leading: const Icon(Icons.privacy_tip_outlined),
            title: Text(t.privacyTitle),
            onTap: () => showDialog<void>(
              context: context,
              builder: (context) => AlertDialog(
                scrollable: true,
                title: Text(t.privacyTitle),
                content: Column(children: [
                  Text(t.privacySummary),
                  if (app.ads.privacyOptionsRequired)
                    TextButton(onPressed: () async {
                      try {
                        await app.reviewAdPrivacy();
                      } catch (_) {
                        if (context.mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(t.preferenceSaveError)));
                      }
                    }, child: Text(t.adPrivacy)) ,
                  ListenableBuilder(listenable: app.usage, builder: (context, _) => SwitchListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(t.usageChoice),
                    subtitle: Text(t.usageDetail),
                    value: app.usage.enabled,
                    onChanged: app.usage.busy ? null : (value) async {
                      try {
                        await app.usage.choose(value);
                      } catch (_) {
                        if (context.mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(t.preferenceSaveError)));
                      }
                    },
                  )),
                ]),
                actions: [TextButton(onPressed: () => Navigator.pop(context),
                    child: Text(MaterialLocalizations.of(context).closeButtonLabel))],
              ),
            ),
          ),
          ListTile(
            leading: const Icon(Icons.receipt_long),
            title: Text(t.diagnostics),
            onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(
              builder: (_) => DiagnosticScreen(version: app.appVersion),
            )),
          ),
        ],
      ),
    );
  }
}
