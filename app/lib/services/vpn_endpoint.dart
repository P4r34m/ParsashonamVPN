import 'dart:convert';

/// نقطه‌ی اتصال واقعی یک سرور، استخراج‌شده از خودِ لینک کانفیگ.
///
/// سرور فقط رشته‌ی کانفیگ را به اپ می‌دهد (host/port جدا فرستاده نمی‌شوند)،
/// پس برای پینگِ TCP باید مقصد را از همان لینک دربیاوریم — همان کاری که
/// V2rayNG پیش از TCPing انجام می‌دهد.
class VpnEndpoint {
  const VpnEndpoint(this.host, this.port);

  final String host;
  final int port;

  @override
  String toString() => '$host:$port';

  @override
  bool operator ==(Object other) =>
      other is VpnEndpoint && other.host == host && other.port == port;

  @override
  int get hashCode => Object.hash(host, port);

  /// از `vless://`، `trojan://`، `vmess://` و `ss://` پشتیبانی می‌کند.
  /// برای ورودی نامعتبر null برمی‌گرداند (هرگز استثنا پرتاب نمی‌کند).
  static VpnEndpoint? parse(String? raw) {
    final uri = raw?.trim() ?? '';
    if (uri.isEmpty) return null;

    final scheme = uri.split(':').first.toLowerCase();
    switch (scheme) {
      case 'vless':
      case 'trojan':
        return _parseStandard(uri);
      case 'vmess':
        return _parseVmess(uri);
      case 'ss':
        return _parseShadowsocks(uri);
      default:
        return null;
    }
  }

  /// scheme://credentials@host:port?params#remark
  static VpnEndpoint? _parseStandard(String uri) {
    try {
      final parsed = Uri.parse(uri);
      return _build(parsed.host, parsed.hasPort ? parsed.port : null);
    } catch (_) {
      return null;
    }
  }

  /// vmess://base64(json) — کلیدهای «add» و «port».
  static VpnEndpoint? _parseVmess(String uri) {
    final decoded = _decodeBase64(uri.substring('vmess://'.length));
    if (decoded == null) return null;
    try {
      final json = jsonDecode(decoded);
      if (json is! Map) return null;
      final port = json['port'];
      return _build(
        json['add']?.toString(),
        port is int ? port : int.tryParse(port?.toString() ?? ''),
      );
    } catch (_) {
      return null;
    }
  }

  /// ss://base64(method:pass)@host:port#remark  یا  ss://base64(همه‌چیز)#remark
  static VpnEndpoint? _parseShadowsocks(String uri) {
    var body = uri.substring('ss://'.length);

    final hash = body.indexOf('#');
    if (hash != -1) body = body.substring(0, hash);

    String hostPort;
    final at = body.lastIndexOf('@');
    if (at != -1) {
      hostPort = body.substring(at + 1);
    } else {
      final decoded = _decodeBase64(body);
      final decodedAt = decoded?.lastIndexOf('@') ?? -1;
      if (decoded == null || decodedAt == -1) return null;
      hostPort = decoded.substring(decodedAt + 1);
    }

    // حذف کوئری یا مسیر احتمالی بعد از پورت
    hostPort = hostPort.split('?').first.split('/').first;

    final colon = hostPort.lastIndexOf(':');
    if (colon <= 0) return null;

    return _build(
      hostPort.substring(0, colon),
      int.tryParse(hostPort.substring(colon + 1)),
    );
  }

  static VpnEndpoint? _build(String? host, int? port) {
    final h = host?.trim();
    if (h == null || h.isEmpty || port == null || port <= 0 || port > 65535) {
      return null;
    }
    return VpnEndpoint(h, port);
  }

  /// base64 استاندارد و base64url، با تحمل نبودِ padding.
  static String? _decodeBase64(String value) {
    var v = value.trim().replaceAll('-', '+').replaceAll('_', '/');
    final pad = v.length % 4;
    if (pad > 0) v += '=' * (4 - pad);
    try {
      return utf8.decode(base64.decode(v));
    } catch (_) {
      return null;
    }
  }
}
