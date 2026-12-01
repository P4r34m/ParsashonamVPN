import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/security/secure_config_client.dart';
import 'package:freevpn/services/support_chat.dart';
import 'package:freevpn/services/ads_service.dart';
import 'package:freevpn/services/ping_service.dart';
import 'package:freevpn/services/settings_service.dart';
import 'package:freevpn/services/vpn_connection_service.dart';
import 'package:freevpn/state/app_state.dart';
import 'package:freevpn/ui/home_screen.dart';
import 'package:freevpn/ui/support_chat_screen.dart';
import 'package:freevpn/ui/settings_screen.dart';

class _Client extends Fake implements SecureConfigClient {
  String device = 'first';
  bool offline = false;
  final db = <Map<String, dynamic>>[];
  final keys = <String>[];

  @override
  Future<String> supportDevice() async => device;

  @override
  Future<Map<String, dynamic>> supportHistory(String deviceId,
      {int? after, int? before}) async {
    if (offline) throw Exception('offline');
    final rows =
        db.where((m) => m['device'] == deviceId && m['id'] > (after ?? 0));
    return {'alias': 'یار ۱', 'messages': rows.toList(), 'has_more': false};
  }

  @override
  Future<Map<String, dynamic>> sendSupport(
      String deviceId, String id, String text) async {
    keys.add(id);
    final existing = db.where((m) => m['client_id'] == id).firstOrNull;
    final message = existing ?? add('user', text, id: id);
    if (offline) throw Exception('response lost');
    return {'alias': 'یار ۱', 'message': message};
  }

  final decisions = <String?>[];
  @override
  Future<Map<String, dynamic>> respondToDiagnostics(String deviceId, String requestId, {String? report}) async {
    decisions.add(report);
    final message = add('user', report ?? 'Declined')
      ..addAll({'kind': report == null ? 'diagnostic_declined' : 'diagnostic_report', 'request_id': requestId,
        'levels': ['error'], 'status': report == null ? 'declined' : 'approved'});
    return {'alias': 'یار ۱', 'message': message};
  }

  Map<String, dynamic> add(String role, String text, {String? id}) {
    final m = <String, dynamic>{
      'device': device,
      'id': db.length + 1,
      'client_id': id,
      'text': text,
      'role': role,
      'created_at': '2026-11-30T12:00:00Z'
    };
    db.add(m);
    return m;
  }
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUp(() => FlutterSecureStorage.setMockInitialValues({}));

  test(
      'restores an unconfirmed send offline and retries with the same id after restart',
      () async {
    final api = _Client();
    final chat = SupportChat(api);
    await chat.refresh();
    api.offline = true;
    expect(await chat.send('help'), isTrue);
    final retry = chat.messages.single.clientId!;
    final reopened = SupportChat(api);
    await reopened.refresh();
    expect(reopened.messages.single.text, 'help');
    api.offline = false;
    await reopened.send('help', retryId: retry);
    expect(api.keys, [retry, retry]);
    expect(reopened.messages.single.id, 1);
    api.device = 'different';
    await reopened.refresh();
    expect(reopened.messages, isEmpty);
  });

  test('reply preceding a concurrent send is still pulled in order', () async {
    final api = _Client();
    final chat = SupportChat(api);
    await chat.refresh();
    api.add('support', 'reply');
    await chat.send('follow-up');
    await chat.refresh();
    expect(chat.messages.map((m) => m.text), ['reply', 'follow-up']);
  });

  for (final approve in [true, false]) {
    testWidgets('shows diagnostics before consent; approval=$approve', (tester) async {
      const channel = MethodChannel('freevpn/tunnel_diagnostics');
      final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
      messenger.setMockMethodCallHandler(channel, (_) async => '');
      addTearDown(() => messenger.setMockMethodCallHandler(channel, null));
      final api = _Client();
      api.add('support', 'Prepared request').addAll({
        'kind': 'diagnostic_request', 'request_id': 'request-1', 'levels': ['error'], 'status': 'pending',
      });
      final chat = SupportChat(api);
      await tester.pumpWidget(MaterialApp(home: SupportChatScreen(chat: chat)));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Review report'));
      await tester.pumpAndSettle();
      final preview = tester.widgetList<SelectableText>(find.byType(SelectableText))
          .singleWhere((text) => text.data?.contains('No matching events.') == true).data;
      expect(preview, isNotNull);
      await tester.tap(find.text('Cancel'));
      await tester.pumpAndSettle();
      expect(api.decisions, isEmpty);
      if (approve) {
        await tester.tap(find.text('Review report'));
        await tester.pumpAndSettle();
        await tester.tap(find.text('Confirm and send'));
      } else {
        await tester.tap(find.text('Decline request'));
      }
      await tester.pumpAndSettle();
      expect(api.decisions, [approve ? preview : null]);
      expect(find.text('Review report'), findsNothing);
      final cached = SupportChat(api);
      api.offline = true;
      await cached.refresh();
      expect(cached.decisionFor(cached.messages.first), approve ? 'approved' : 'declined');
      await tester.pumpWidget(const SizedBox());
    });
  }

  testWidgets(
      'a user can compose a report and see a support reply in the conversation',
      (tester) async {
    final api = _Client();
    final app = AppState(
      configClient: api,
      settingsService: SettingsService(Dio()),
      ads: AdsService(),
      vpn: VpnConnectionService(),
      pingService: PingService((_) async => -1),
    );
    await tester.pumpWidget(ChangeNotifierProvider<AppState>.value(
      value: app,
      child: const MaterialApp(home: HomeScreen()),
    ));
    final report = find.text('Report a problem – chat with support');
    expect(report.hitTestable(), findsOneWidget);
    await tester.tap(find.byIcon(Icons.settings));
    await tester.pumpAndSettle();
    expect(find.byType(SettingsScreen), findsOneWidget);
    expect(report, findsNothing);
    await tester.pageBack();
    await tester.pumpAndSettle();
    await tester.tap(report);
    await tester.pumpAndSettle();
    expect(app.supportChat.alias, 'یار ۱');
    expect(find.text('یار ۱'), findsNothing);
    await tester.enterText(find.byType(TextField), 'Connection problem');
    await tester.pump();
    await tester.tap(find.byTooltip('Send message'));
    await tester.pumpAndSettle();
    expect(find.text('Connection problem'), findsOneWidget);
    api.add('support', 'Which configuration?');
    await tester.pump(const Duration(seconds: 10));
    await tester.pumpAndSettle();
    expect(find.text('Which configuration?'), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
    app.dispose();
  });
}
