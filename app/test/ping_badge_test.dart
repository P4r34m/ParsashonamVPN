import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/ui/widgets/server_tile.dart';

void main() {
  testWidgets('only the real delay is displayed', (tester) async {
    Future<void> show(int? ms) =>
        tester.pumpWidget(MaterialApp(home: Scaffold(body: PingBadge(ping: ms))));

    await show(241);
    expect(find.text('241 ms'), findsOneWidget);
    expect(find.byType(Text), findsOneWidget);

    await show(null);
    expect(find.text('—'), findsOneWidget);

    await show(-1);
    expect(find.textContaining('ms'), findsNothing);
  });
}
