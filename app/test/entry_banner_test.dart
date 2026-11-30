import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:freevpn/security/secure_config_client.dart';
import 'package:freevpn/services/ads_service.dart';
import 'package:freevpn/services/ping_service.dart';
import 'package:freevpn/services/settings_service.dart';
import 'package:freevpn/services/vpn_connection_service.dart';
import 'package:freevpn/state/app_state.dart';
import 'package:freevpn/ui/root_gate.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/models/remote_settings.dart';
import 'package:freevpn/ui/widgets/entry_banner.dart';

class _ConfigClient extends Fake implements SecureConfigClient {}

class _StartupApp extends AppState {
  _StartupApp() : super(configClient: _ConfigClient(), settingsService: SettingsService(Dio()),
      ads: AdsService(), vpn: VpnConnectionService(), pingService: PingService((_) async => -1)) {
    loading = false;
    settings = RemoteSettings.fromJson({
      'announcement': {'enabled': true, 'text': 'Top of screen'},
      'entry_banner': {'enabled': true, 'text': 'Popup'},
    });
  }

  @override
  Future<void> startDeferredInit() async {}

  void refresh() => notifyListeners();
}

void main() {
  testWidgets('startup displays the popup once and leaves the inline notice visible', (tester) async {
    final app = _StartupApp();
    await tester.pumpWidget(ChangeNotifierProvider<AppState>.value(value: app, child: MaterialApp(
      home: Builder(builder: (context) => MediaQuery(data: MediaQuery.of(context).copyWith(disableAnimations: true),
        child: const RootGate())),
    )));
    await tester.pumpAndSettle();
    expect(find.text('Popup'), findsOneWidget);
    await tester.tap(find.descendant(of: find.byType(EntryBannerDialog), matching: find.byType(FilledButton)));
    await tester.pumpAndSettle();
    app.refresh();
    await tester.pumpAndSettle();
    expect(find.byType(EntryBannerDialog), findsNothing);
    expect(find.text('Top of screen'), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
    app.dispose();
  });

  test('entry popup is independent of the home announcement and tolerates older settings', () {
    final old = RemoteSettings.fromJson({'announcement': {'enabled': true, 'text': 'Home'}});
    expect(old.hasEntryBanner, false);
    for (final (url, valid) in [('https://example.test/b.png', true), ('file:///tmp/banner', false)]) {
      final config = RemoteSettings.fromJson({
        'entry_banner': {'enabled': true, 'image_url': url},
      });
      expect(config.hasEntryBanner, valid);
      expect(config.announcementEnabled, false);
    }
    expect(RemoteSettings.fromJson({'entry_banner': {'enabled': true, 'text': '  '}}).hasEntryBanner, false);
  });

  testWidgets('text popup can be dismissed', (tester) async {
    await tester.pumpWidget(MaterialApp(home: Builder(builder: (context) => Scaffold(
      body: TextButton(onPressed: () => showDialog<void>(context: context,
        builder: (_) => const EntryBannerDialog(text: 'Welcome')), child: const Text('Open')),
    ))));
    await tester.tap(find.text('Open'));
    await tester.pumpAndSettle();
    expect(find.text('Welcome'), findsOneWidget);
    await tester.tap(find.byType(FilledButton));
    await tester.pumpAndSettle();
    expect(find.byType(EntryBannerDialog), findsNothing);
  });
}
