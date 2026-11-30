import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/l10n/strings.dart';
import 'package:freevpn/ui/widgets/external_vpn_notice.dart';
import 'package:freevpn/ui/widgets/share_app.dart';

void main() {
  testWidgets('retry checks the current VPN and still allows continuing', (tester) async {
    int checks = 0;
    var continued = false;
    await tester.pumpWidget(MaterialApp(home: ExternalVpnNotice(check: () async {
      checks++;
      return true;
    }, onContinue: () { continued = true; })));
    expect(find.text(S.en.externalVpnTitle), findsOneWidget);
    await tester.tap(find.text(S.en.checkVpn));
    await tester.pumpAndSettle();
    expect(checks, 1);
    expect(find.text(S.en.vpnStillOn), findsOneWidget);
    await tester.tap(find.text(S.en.continueWithVpn));
    expect(continued, isTrue);
  });

  testWidgets('file sharing works without a published link; link uses the published HTTPS URL', (tester) async {
    const channel = MethodChannel('freevpn/app_update');
    final calls = <MethodCall>[];
    final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    messenger.setMockMethodCallHandler(channel, (call) async { calls.add(call); return null; });
    addTearDown(() => messenger.setMockMethodCallHandler(channel, null));

    Future<void> open(String? url) async {
      await tester.pumpWidget(MaterialApp(home: Builder(builder: (ctx) => Scaffold(
        body: TextButton(onPressed: () => shareApp(ctx, url), child: const Text('open')),
      ))));
      await tester.tap(find.text('open'));
      await tester.pumpAndSettle();
    }

    await open(null);
    expect(find.text(S.en.shareNoLink), findsOneWidget);
    await tester.tap(find.text(S.en.shareLink));
    expect(calls, isEmpty);
    await tester.tap(find.text(S.en.shareApk));
    await tester.pumpAndSettle();
    expect(calls.single.method, 'shareApk');
    const url = 'https://example.test/downloads/app.apk';
    await open(url);
    await tester.tap(find.text(S.en.shareLink));
    await tester.pumpAndSettle();
    expect(calls.last.method, 'shareLink');
    expect(calls.last.arguments, {'url': url});
  });
}
