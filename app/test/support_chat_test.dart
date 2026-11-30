import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/security/secure_config_client.dart';
import 'package:freevpn/services/support_chat.dart';
import 'package:freevpn/ui/support_chat_screen.dart';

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

  testWidgets(
      'a user can compose a report and see a support reply in the conversation',
      (tester) async {
    final api = _Client();
    final chat = SupportChat(api);
    await tester.pumpWidget(MaterialApp(home: SupportChatScreen(chat: chat)));
    await tester.pumpAndSettle();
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
  });
}
