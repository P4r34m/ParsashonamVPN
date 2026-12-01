import 'dart:convert';
import 'dart:math';

import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../security/secure_config_client.dart';
import 'diagnostic_log.dart';

class ChatMessage {
  ChatMessage.fromJson(Map<String, dynamic> data)
      : id = data['id'] as int?,
        clientId = data['client_id'] as String?,
        kind = data['kind'] as String? ?? 'text',
        requestId = data['request_id'] as String?,
        status = data['status'] as String?,
        levels = {
          for (final level in SupportLogLevel.values)
            if (data['levels'] is List && (data['levels'] as List).contains(level.name)) level,
        },
        mine = data['role'] == 'user',
        text = data['text'] as String,
        at = DateTime.parse(data['created_at'] as String);

  ChatMessage.pending(String key, this.text)
      : id = null,
        clientId = key,
        kind = 'text',
        requestId = null,
        status = null,
        levels = const {},
        mine = true,
        at = DateTime.now();

  final int? id;
  final String? clientId;
  final bool mine;
  final String kind;
  final String? requestId;
  final String? status;
  final Set<SupportLogLevel> levels;
  final String text;
  final DateTime at;

  Map<String, dynamic> toJson() => {
        'id': id,
        'kind': kind,
        if (requestId != null) 'request_id': requestId,
        if (status != null) 'status': status,
        if (levels.isNotEmpty) 'levels': levels.map((level) => level.name).toList(),
        'client_id': clientId,
        'role': mine ? 'user' : 'support',
        'text': text,
        'created_at': at.toUtc().toIso8601String(),
      };
}

class SupportChat extends ChangeNotifier {
  SupportChat(this.client);
  final SecureConfigClient client;
  static const _storage = FlutterSecureStorage();
  final _messages = <int, ChatMessage>{};
  final _pending = <String, ChatMessage>{};
  String? _owner;
  int? _cursor;
  String? alias;
  bool hasOlder = false;
  bool busy = false;
  bool refreshFailed = false;
  String? sending;

  List<ChatMessage> get messages => [
        ...(_messages.values.toList()..sort((a, b) => a.id!.compareTo(b.id!))),
        ..._pending.values,
      ];

  Future<void> _open() async {
    final owner = await client.supportDevice();
    if (owner == _owner) return;
    _messages.clear();
    _pending.clear();
    alias = null;
    hasOlder = false;
    _owner = owner;
    _cursor = null;
    try {
      final raw = await _storage.read(key: 'chat_v1_$owner');
      if (raw != null) {
        final data = jsonDecode(raw) as Map<String, dynamic>;
        alias = data['alias'] as String?;
        hasOlder = data['more'] == true;
        for (final item in data['messages'] as List) {
          final message = ChatMessage.fromJson(item as Map<String, dynamic>);
          if (message.id == null) {
            _pending[message.clientId!] = message;
          } else {
            _messages[message.id!] = message;
          }
        }
      }
    } on FormatException {
      // The next successful refresh restores the server copy.
    }
    notifyListeners();
  }

  Future<void> _save() async {
    final confirmed = _messages.values.toList()
      ..sort((a, b) => b.id!.compareTo(a.id!));
    await _storage.write(
        key: 'chat_v1_$_owner',
        value: jsonEncode({
          'alias': alias,
          'more': hasOlder || confirmed.length > 50,
          'messages': [...confirmed.take(50), ..._pending.values]
              .map((m) => m.toJson())
              .toList(),
        }));
  }

  void _confirm(ChatMessage message) {
    _messages[message.id!] = message;
    if (message.mine) _pending.remove(message.clientId);
  }

  Future<void>? _refreshing;
  Future<void> refresh({bool older = false}) {
    if (sending != null) return Future.value();
    return _refreshing ??= _refresh(older).whenComplete(() {
      _refreshing = null;
    });
  }

  Future<void> _refresh(bool older) async {
    busy = true;
    notifyListeners();
    try {
      await _open();
      final first = _messages.isEmpty ? null : _messages.keys.reduce(min);
      final after = older ? null : _cursor;
      final page = await client.supportHistory(_owner!,
          before: older ? first : null, after: after);
      final batch = (page['messages'] as List)
          .map((m) => ChatMessage.fromJson(m))
          .toList();
      final previousMore = hasOlder;
      if (older || after == null) hasOlder = page['has_more'] == true;
      final aliasChanged = alias != page['alias'];
      alias = page['alias'] as String?;
      // First sync replaces the cached window. Poll forward from the last
      // history response; a send receipt might skip an intervening reply.
      if (!older && after == null) _messages.clear();
      for (final message in batch) {
        _confirm(message);
      }
      if (!older) _cursor = batch.isEmpty ? (after ?? 0) : batch.last.id;
      if (batch.isNotEmpty ||
          after == null ||
          aliasChanged ||
          previousMore != hasOlder) {
        await _save();
      }
      refreshFailed = false;
    } catch (_) {
      refreshFailed = true;
    } finally {
      busy = false;
      notifyListeners();
    }
  }

  // Persist the UUID before sending. A timeout or process restart can then
  // retry the same message even when the server already accepted it.
  Future<bool> send(String text, {String? retryId}) async {
    if (sending != null) return false;
    final id = retryId ?? _uuid();
    sending = id;
    notifyListeners();
    var saved = false;
    try {
      await _refreshing;
      await _open();
      if (retryId != null && !_pending.containsKey(id)) return true;
      _pending[id] ??= ChatMessage.pending(id, text);
      await _save();
      saved = true;
      final result = await client.sendSupport(_owner!, id, text);
      alias = result['alias'] as String?;
      _confirm(ChatMessage.fromJson(result['message']));
      await _save();
    } catch (_) {
      if (!saved && retryId == null) _pending.remove(id);
    } finally {
      sending = null;
      notifyListeners();
    }
    return saved;
  }

  String? decisionFor(ChatMessage request) {
    for (final message in _messages.values) {
      if (message.requestId != request.requestId) continue;
      if (message.kind == 'diagnostic_report') return 'approved';
      if (message.kind == 'diagnostic_declined') return 'declined';
    }
    return request.status;
  }

  /// A report is sent only in response to an explicit decision in this chat.
  /// Never place diagnostic text in the ordinary outgoing retry queue.
  Future<bool> decide(ChatMessage request, {String? approvedReport}) async {
    final key = request.requestId;
    if (sending != null || key == null || request.mine ||
        request.kind != 'diagnostic_request' || request.levels.isEmpty) {
      return false;
    }
    sending = key;
    notifyListeners();
    try {
      await _refreshing;
      final device = await client.supportDevice();
      final current = _messages[request.id];
      if (_owner != device || current == null || current.requestId != key ||
          decisionFor(current) != 'pending') {
        return false;
      }
      final receipt = await client.respondToDiagnostics(device, key, report: approvedReport);
      _confirm(ChatMessage.fromJson(receipt['message']));
      await _save();
      return true;
    } catch (_) {
      return false;
    } finally {
      sending = null;
      notifyListeners();
    }
  }

  static String _uuid() {
    final random = Random.secure();
    final bytes = List.generate(16, (_) => random.nextInt(256));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    final hex = bytes.map((b) => b.toRadixString(16).padLeft(2, '0')).join();
    return '${hex.substring(0, 8)}-${hex.substring(8, 12)}-${hex.substring(12, 16)}-'
        '${hex.substring(16, 20)}-${hex.substring(20)}';
  }
}
