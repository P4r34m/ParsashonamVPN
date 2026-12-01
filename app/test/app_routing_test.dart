import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/services/app_routing.dart';
import 'package:freevpn/ui/app_routing_screen.dart';

void main() {
  testWidgets(
    'Off, Bypass and OnlyApp persist independent selections and search works',
    (t) async {
      var saved = <String, Object>{
        'mode': 'off',
        'only': <String>[],
        'bypass': <String>[],
      };
      var loads = 0;
      final messenger = t.binding.defaultBinaryMessenger;
      messenger.setMockMethodCallHandler(AppRouting.channel, (call) async {
        switch (call.method) {
          case 'read':
            return saved;
          case 'apps':
            loads++;
            return [
              {'package': 'org.browser', 'label': 'Browser'},
              {'package': 'org.music', 'label': 'Player'},
            ];
          case 'save':
            saved = Map<String, Object>.from(call.arguments as Map);
            return null;
          default:
            throw UnsupportedError(call.method);
        }
      });
      addTearDown(
        () => messenger.setMockMethodCallHandler(AppRouting.channel, null),
      );
      await t.pumpWidget(
        MaterialApp(
          home: Builder(
            builder: (context) => TextButton(
              onPressed: () => Navigator.push(
                context,
                MaterialPageRoute(builder: (_) => const AppRoutingScreen()),
              ),
              child: const Text('Open'),
            ),
          ),
        ),
      );
      Future<void> tap(String text) async {
        await t.tap(find.text(text));
        await t.pumpAndSettle();
      }

      await tap('Open');
      expect(loads, 0);
      await tap('Bypass');
      expect(loads, 1);
      await tap('Browser');
      await tap('OnlyApp');
      expect(
        t.widget<TextButton>(find.widgetWithText(TextButton, 'Save')).onPressed,
        isNull,
      );
      await t.enterText(find.byType(TextField), 'org.music');
      await t.pump();
      expect(find.text('Browser'), findsNothing);
      await tap('Player');
      await tap('Save');
      expect(saved, {
        'mode': 'only',
        'only': ['org.music'],
        'bypass': ['org.browser'],
      });
      await tap('Open');
      expect(
        t
            .widget<CheckboxListTile>(
              find.widgetWithText(CheckboxListTile, 'Player'),
            )
            .value,
        true,
      );
      await tap('Bypass');
      expect(
        t
            .widget<CheckboxListTile>(
              find.widgetWithText(CheckboxListTile, 'Browser'),
            )
            .value,
        true,
      );
      await tap('Save');
      expect(saved['mode'], 'bypass');
      await tap('Open');
      await tap('Off');
      expect(find.byType(CheckboxListTile), findsNothing);
      await tap('Save');
      expect(saved, {
        'mode': 'off',
        'only': ['org.music'],
        'bypass': ['org.browser'],
      });
    },
  );
}
