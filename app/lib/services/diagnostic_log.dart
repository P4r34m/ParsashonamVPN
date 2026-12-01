import 'dart:async';
import 'dart:convert';
import 'dart:io' show Platform;
import 'package:flutter/services.dart';

import '../config.dart';
import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'app_failure.dart';

/// Store the wall time and UTC offset at the moment each event occurs, even
/// if the user travels before sharing the report.
String localLogTime(DateTime local) {
  final offset = local.timeZoneOffset.inMinutes;
  final hours = (offset.abs() ~/ 60).toString().padLeft(2, '0');
  final minutes = (offset.abs() % 60).toString().padLeft(2, '0');
  return '${local.toIso8601String().substring(0, 19).replaceFirst('T', ' ')} '
      'UTC${offset < 0 ? '-' : '+'}$hours:$minutes';
}

enum SupportLogLevel { info, warning, error }

class DiagnosticEvent {
  const DiagnosticEvent(this.time, this.timestamp, this.message, this.level);
  final DateTime time;
  final String timestamp;
  final String message;
  final SupportLogLevel level;

  String get line => '$timestamp  [${level.name.toUpperCase()}] $message';

  static SupportLogLevel levelFor(String event) {
    if (event.startsWith('configs failure=') ||
        event.endsWith('_FAILED') || event.endsWith('TUN_UNAVAILABLE')) {
      return SupportLogLevel.error;
    }
    if (event.startsWith('/api/')) {
      final status = int.tryParse(RegExp(r'\bhttp=(\d+)').firstMatch(event)?.group(1) ?? '');
      if (status == null || status >= 500) return SupportLogLevel.error;
      if (status >= 400 || RegExp(r' [A-Z][A-Z0-9-]*( |$)').hasMatch(event)) return SupportLogLevel.warning;
    }
    if (event == 'tunnel disconnected' || event.endsWith('ANDROID_REVOKED') ||
        event.endsWith('no-response') || event == 'quota available=unknown' ||
        event == 'quota available=false') {
      return SupportLogLevel.warning;
    }
    if (event.startsWith('real-delay ')) {
      final counts = RegExp(r'results=(\d+) responded=(\d+)').firstMatch(event);
      if (counts != null && int.parse(counts[2]!) < int.parse(counts[1]!)) return SupportLogLevel.warning;
    }
    return SupportLogLevel.info;
  }
}

class DiagnosticLog extends ChangeNotifier {
  static final instance = DiagnosticLog();
  static const _key = 'support_events_v1';
  static const _storage = FlutterSecureStorage();
  static const _limit = 100;
  final List<String> _lines = [];
  Future<void> _writes = Future.value();

  static const _native = MethodChannel('freevpn/tunnel_diagnostics');
  static const _retention = Duration(hours: 24);
  Timer? _expiry;

  static DateTime? _stamp(String line) {
    final end = line.indexOf('  ');
    if (end < 0) return null;
    return DateTime.tryParse(line.substring(0, end).replaceFirst(' UTC', ''));
  }

  static bool isRecent(String line, DateTime now) {
    final at = _stamp(line);
    return at != null && !at.isAfter(now) && at.isAfter(now.subtract(_retention));
  }

  List<DiagnosticEvent> events({String tunnel = ''}) {
    final now = DateTime.now();
    final events = <DiagnosticEvent>[];
    for (final line in [..._lines, ...tunnel.split('\n')]) {
      if (!isRecent(line, now)) continue;
      final split = line.indexOf('  ');
      final message = line.substring(split + 2);
      events.add(DiagnosticEvent(_stamp(line)!, line.substring(0, split), message,
          DiagnosticEvent.levelFor(message)));
    }
    // Keep recorded order for entries with the same second.
    final indexed = events.indexed.toList()..sort((a, b) {
      final byTime = a.$2.time.compareTo(b.$2.time);
      return byTime == 0 ? a.$1.compareTo(b.$1) : byTime;
    });
    return [for (final entry in indexed) entry.$2];
  }

  String report(String version, {String tunnel = '', SupportLogLevel? level}) =>
      ['${AppConfig.appName} $version', for (final e in events(tunnel: tunnel))
        if (level == null || e.level == level) e.line].join('\n');

  // These formats mirror the structured events recorded below and the native
  // TunnelEvents enum. New log sources require an explicit sharing decision.
  static final _failureCode = '(?:${FailureKind.values.map((kind) => AppFailure(kind).code).join('|')})(?:-[1-5][0-9]{2})?';
  static final _shareableMessage = RegExp([
    r'^/api/v1/(?:settings|configs|quota|enroll(?:/challenge)?|ads/ticket) route=(?:system|physical|mobile|wifi|selecting)'
        '(?: http=[1-5][0-9]{2})?(?: $_failureCode)?' r'(?: ref=[a-fA-F0-9]{12})?$',
    r'^configs source=(?:manual|panel|public|last_good|unknown) count=\d+ public=\d+$',
    '^configs failure=$_failureCode retained=' r'\d+$',
    r'^quota available=(?:true|false|unknown)$',
    r'^connected-delay (?:\d+ms|no-response)$',
    r'^real-delay results=\d+ responded=\d+ direct-unavailable=\d+$',
    r'^tunnel (?:connected|disconnected|stopped-by-app)$',
    r'^tunnel-service (?:START_REQUEST|FOREGROUND_READY|CORE_START_FAILED|CORE_SHUTDOWN|TUN_UNAVAILABLE|TUN_START_FAILED|TUN_READY|TUN_HELPER_FAILED|STOP_REQUEST|ANDROID_REVOKED)$',
  ].join('|'));

  String requestedReport(Set<SupportLogLevel> levels, String emptyText, {String tunnel = ''}) {
    const header = '${AppConfig.appName} ${AppConfig.appVersion}';
    var length = header.length;
    final lines = <String>[];
    for (final event in events(tunnel: tunnel).reversed) {
      if (!levels.contains(event.level) || !_shareableMessage.hasMatch(event.message)) continue;
      if (length + 1 + event.line.length > 2800) break;
      lines.add(event.line);
      length += 1 + event.line.length;
    }
    return [header, if (lines.isEmpty) emptyText else ...lines.reversed].join('\n');
  }

  static Future<String> readTunnel() async {
    try {
      return await _native.invokeMethod<String>('read') ?? '';
    } on PlatformException {
      return '';
    } on MissingPluginException {
      return '';
    }
  }

  Future<void> restore() async {
    try {
      final raw = Platform.isAndroid
          ? await _native.invokeMethod<String>('readSupport')
          : await _storage.read(key: _key);
      if (raw != null) {
        _lines.addAll((jsonDecode(raw) as List).whereType<String>());
        _prune();
        if (!Platform.isAndroid) _save();
      }
    } catch (_) {
      // Diagnostic storage is optional.
    }
  }

  void _prune() {
    final now = DateTime.now();
    _lines.removeWhere((line) => !isRecent(line, now));
    if (_lines.length > _limit) _lines.removeRange(0, _lines.length - _limit);
    _expiry?.cancel();
    if (_lines.isEmpty) return;
    final oldest = _lines.map((line) => _stamp(line)!).reduce((a, b) => a.isBefore(b) ? a : b);
    _expiry = Timer(oldest.add(_retention).difference(now), () {
      _prune();
      _save();
      notifyListeners();
    });
  }

  void _save() {
    _writes = _writes.then((_) async {
      final raw = jsonEncode(_lines);
      if (Platform.isAndroid) {
        await _native.invokeMethod<String>('writeSupport', raw);
      } else if (_lines.isEmpty) {
        await _storage.delete(key: _key);
      } else {
        await _storage.write(key: _key, value: raw);
      }
    }).catchError((_) {});
  }

  void _add(String event) {
    _lines.add('${localLogTime(DateTime.now())}  $event');
    _prune();
    _save();
    notifyListeners();
  }

  @override
  void dispose() {
    _expiry?.cancel();
    super.dispose();
  }

  void configs(String? source, int count, int publicCount) {
    final origin = const {'manual', 'panel', 'public', 'last_good'}.contains(source) ? source : 'unknown';
    _add('configs source=$origin count=$count public=$publicCount');
  }

  void configFailure(AppFailure failure, int count) => _add('configs failure=${failure.code} retained=$count');
  void quota(bool? available) => _add('quota available=${available ?? 'unknown'}');
  void tunnel(bool connected, bool requested) =>
      _add('tunnel ${connected ? "connected" : requested ? "stopped-by-app" : "disconnected"}');
  void tunnelProbe(int ms) => _add('connected-delay ${ms < 0 ? "no-response" : "${ms}ms"}');
  void probe(int tested, int passed, int unavailable) =>
      _add('real-delay results=$tested responded=$passed direct-unavailable=$unavailable');

  Interceptor get http => InterceptorsWrapper(
    onResponse: (res, handler) {
      _httpEvent(res.requestOptions, res, null);
      handler.next(res);
    },
    onError: (error, handler) {
      _httpEvent(error.requestOptions, error.response, AppFailure.from(error));
      handler.next(error);
    },
  );

  void _httpEvent(RequestOptions req, Response<dynamic>? res, AppFailure? failure) {
    final path = req.uri.path;
    if (!const {'/api/v1/settings', '/api/v1/configs', '/api/v1/quota',
      '/api/v1/enroll/challenge', '/api/v1/enroll', '/api/v1/ads/ticket'}.contains(path)) {
      return;
    }
    final ids = res?.headers['x-request-id'];
    final id = ids?.firstOrNull;
    final route = req.extra['route'];
    final safeRoute = const {'physical', 'wifi', 'mobile', 'system', 'selecting'}.contains(route) ? route : 'system';
    _add([
      path, 'route=$safeRoute', if (res != null) 'http=${res.statusCode}',
      if (failure != null) failure.code,
      if (id != null && RegExp(r'^[a-fA-F0-9]{12}$').hasMatch(id)) 'ref=$id',
    ].join(' '));
  }
}
