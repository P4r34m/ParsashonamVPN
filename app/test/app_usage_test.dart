import 'package:flutter_test/flutter_test.dart';
import 'package:freevpn/services/app_usage.dart';

void main() {
  const boundary = 1800000000;
  test('allocates foreground time and opens to the correct half-hour', () {
    final counters = UsageCounters();
    counters.open(boundary - 2000);
    counters.foreground(boundary + 3000, 5000);
    expect(counters.batch(), [
      {
        'start': (boundary - UsageCounters.slotMs) ~/ 1000,
        'opens': 1,
        'foreground_seconds': 2,
      },
      {'start': boundary ~/ 1000, 'opens': 0, 'foreground_seconds': 3},
    ]);
  });

  test(
    'an old acknowledgement preserves newer counts and restore does not replay confirmed opens',
    () {
      final counters = UsageCounters()..open(boundary);
      final sent = counters.batch();
      counters.open(boundary);
      counters.acknowledge(sent);
      expect(counters.batch().single['opens'], 2);
      counters.acknowledge(counters.batch());
      final restored = UsageCounters()..restore(counters.encode());
      expect(restored.batch(), isEmpty);
      restored.open(boundary + 1000);
      expect(restored.batch().single['opens'], 3);
      restored.trim(boundary + const Duration(days: 8).inMilliseconds);
      expect(restored.batch(), isEmpty);
    },
  );
}
