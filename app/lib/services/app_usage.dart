import 'dart:async';
import 'dart:convert';

import 'package:flutter/widgets.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Counters are cumulative within a UTC half-hour. Keeping an acknowledged
/// slot locally lets another foreground session continue it after a restart.
class UsageCounters {
  static const slotMs = 1800000;
  final _slots = <int, _Slot>{};

  void restore(String? raw) {
    if (raw == null) return;
    final rows = jsonDecode(raw) as List;
    for (final row in rows.cast<List>()) {
      final start = row[0] as int;
      _slots[start] = _Slot(row[1] as int, row[2] as int, row[3] as bool);
    }
  }

  String encode() => jsonEncode([
    for (final e in _slots.entries)
      [e.key, e.value.opens, e.value.millis, e.value.dirty],
  ]);

  void trim(int nowMs) {
    final current = nowMs ~/ slotMs * slotMs;
    _slots.removeWhere(
      (start, _) =>
          start < current - const Duration(days: 7).inMilliseconds ||
          start > current,
    );
  }

  _Slot _at(int timeMs) =>
      _slots.putIfAbsent(timeMs ~/ slotMs * slotMs, () => _Slot(0, 0, true));

  void open(int nowMs) {
    final slot = _at(nowMs);
    slot.opens = (slot.opens + 1).clamp(0, 1800);
    slot.dirty = true;
  }

  void foreground(int untilMs, int elapsedMs) {
    // Use elapsed time for duration, wall time only to choose reporting slots.
    var start =
        untilMs - elapsedMs.clamp(0, const Duration(days: 7).inMilliseconds);
    while (start < untilMs) {
      final end = ((start ~/ slotMs + 1) * slotMs).clamp(start + 1, untilMs);
      final slot = _at(start);
      slot.millis = (slot.millis + end - start).clamp(0, slotMs);
      slot.dirty = true;
      start = end;
    }
  }

  List<Map<String, int>> batch() => [
    for (final e in _slots.entries.where((e) => e.value.dirty).take(48))
      {
        'start': e.key ~/ 1000,
        'opens': e.value.opens,
        'foreground_seconds': e.value.millis ~/ 1000,
      },
  ];

  void acknowledge(List<Map<String, int>> sent) {
    for (final row in sent) {
      final slot = _slots[row['start']! * 1000];
      if (slot != null &&
          slot.opens == row['opens'] &&
          slot.millis ~/ 1000 == row['foreground_seconds']) {
        slot.dirty = false;
      }
    }
  }
}

class _Slot {
  _Slot(this.opens, this.millis, this.dirty);
  int opens;
  int millis;
  bool dirty;
}

/// Count actual entries to the foreground. A transient loss of focus (such
/// as pulling down the notification shade) pauses time without adding an open.
class AppUsageMonitor with WidgetsBindingObserver {
  AppUsageMonitor(this.report);
  final Future<bool> Function(List<Map<String, int>>) report;
  final _counters = UsageCounters();
  final _clock = Stopwatch();
  static const _storage = FlutterSecureStorage();
  static const _key = 'app_usage_slots_v1';
  bool _newEntry = true;
  bool _sending = false;
  bool _writing = false;
  bool _writeAgain = false;
  Timer? _timer;
  Timer? _startupRetry;

  Future<void> start() async {
    try {
      _counters.restore(await _storage.read(key: _key));
    } catch (_) {
      // Telemetry cannot prevent the app from launching.
    }
    WidgetsBinding.instance.addObserver(this);
    final state = WidgetsBinding.instance.lifecycleState;
    if (state != null) didChangeAppLifecycleState(state);
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final now = DateTime.now().millisecondsSinceEpoch;
    _counters.trim(now);
    if (state == AppLifecycleState.resumed) {
      if (_clock.isRunning) return;
      _clock.start();
      if (_newEntry) {
        _counters.open(now);
        _newEntry = false;
        unawaited(_save());
        // Enrollment occurs independently on the first launch.
        _startupRetry?.cancel();
        _startupRetry = Timer(const Duration(seconds: 8), _flush);
        unawaited(_flush());
      }
      _timer = Timer.periodic(const Duration(minutes: 1), (_) {
        _checkpoint();
        unawaited(_save());
        unawaited(_flush());
      });
    } else {
      if (state == AppLifecycleState.paused ||
          state == AppLifecycleState.hidden ||
          state == AppLifecycleState.detached) {
        _newEntry = true;
      }
      if (!_clock.isRunning) return;
      _checkpoint();
      _clock.stop();
      _timer?.cancel();
      _startupRetry?.cancel();
      unawaited(_save());
      unawaited(_flush());
    }
  }

  void _checkpoint() {
    final now = DateTime.now().millisecondsSinceEpoch;
    _counters.foreground(now, _clock.elapsedMilliseconds);
    _clock.reset();
    _counters.trim(now);
  }

  Future<void> _save() async {
    _writeAgain = true;
    if (_writing) return;
    _writing = true;
    try {
      while (_writeAgain) {
        _writeAgain = false;
        await _storage.write(key: _key, value: _counters.encode());
      }
    } catch (_) {
      // The in-memory counters are still available for the next sync.
    } finally {
      _writing = false;
    }
  }

  Future<void> _flush() async {
    if (_sending) return;
    _sending = true;
    try {
      var batch = _counters.batch();
      while (batch.isNotEmpty) {
        if (!await report(batch)) return;
        _counters.acknowledge(batch);
        await _save();
        batch = _counters.batch();
      }
    } catch (_) {
      // Keep the bounded queue for the next foreground or periodic sync.
    } finally {
      _sending = false;
    }
  }
}
