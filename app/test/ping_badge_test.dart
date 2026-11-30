import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/ui/widgets/server_tile.dart';

void main() {
  testWidgets('labels TCP and HTTP results independently', (tester) async {
    Future<void> show(PingBadge badge) =>
        tester.pumpWidget(MaterialApp(home: Scaffold(body: badge)));

    await show(const PingBadge(tcp: 241, ping: 617));
    expect(find.text('TCP 241 ms'), findsOneWidget);
    expect(find.text('HTTP 617 ms'), findsOneWidget);

    await show(const PingBadge(tcp: 241, ping: 241, verified: false));
    expect(find.text('TCP 241 ms'), findsOneWidget);
    expect(find.textContaining('HTTP'), findsNothing);

    await show(const PingBadge(ping: 325));
    expect(find.text('HTTP 325 ms'), findsOneWidget);
    expect(find.textContaining('TCP'), findsNothing);

    await show(const PingBadge(tcp: 215, ping: -1));
    expect(find.text('TCP 215 ms'), findsOneWidget);
    expect(find.text('HTTP ×'), findsOneWidget);
  });
}
