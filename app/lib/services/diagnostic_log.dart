import 'dart:async';
import 'dart:convert';
import 'dart:io' show Platform;
import 'package:flutter/services.dart';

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

  String report(String version) {
    final now = DateTime.now();
    return ['Parsashonam $version', ..._lines.where((line) => isRecent(line, now))].join('\n');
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
