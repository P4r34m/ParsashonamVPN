import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_v2ray/flutter_v2ray.dart';

Map<String, dynamic> proxy(String url) {
  final config = FlutterV2ray.parseFromURL(url).getFullConfiguration();
  return (jsonDecode(config)['outbounds'] as List).first
      as Map<String, dynamic>;
}

String vmess(String cipher, {String tls = ''}) =>
    'vmess://${base64.encode(utf8.encode(jsonEncode({'add': 'host.invalid', 'port': 443, 'ps': 'demo', 'id': 'demo', 'net': 'tcp', 'scy': cipher, 'tls': tls, 'sni': 'certificate.invalid'})))}';

String shadowsocks(String cipher) =>
    'ss://${base64Url.encode(utf8.encode('$cipher:test'))}@host.invalid:443';

void main() {
  test('plaintext profiles never produce a core configuration', () {
    for (final link in [
      'vless://id@host.invalid',
      'vless://id@host.invalid?security=none',
      'trojan://id@host.invalid?security=none',
      'socks://host.invalid',
      vmess('zero'),
      vmess('none'),
      shadowsocks('none'),
    ]) {
      expect(
        () => proxy(link),
        throwsA(isA<UnencryptedTunnel>()),
        reason: link.split(':').first,
      );
    }
  });
  test(
    'TLS checks certificates even when the link opts out, and preserves VMess SNI',
    () {
      for (final url in [
        'vless://id@host.invalid?security=tls&allowInsecure=1',
        'trojan://id@host.invalid',
        vmess('none', tls: 'tls'),
      ]) {
        expect(
          proxy(url)['streamSettings']['tlsSettings']['allowInsecure'],
          false,
        );
      }
      expect(
        proxy(
          vmess('none', tls: 'tls'),
        )['streamSettings']['tlsSettings']['serverName'],
        'certificate.invalid',
      );
    },
  );
  test(
    'REALITY and protocols with built-in authenticated encryption remain usable',
    () {
      expect(
        proxy(
          'vless://id@host.invalid?security=reality&pbk=example&sni=test.invalid',
        )['streamSettings']['realitySettings']['publicKey'],
        'example',
      );
      for (final cipher in ['auto', 'aes-128-gcm', 'chacha20-poly1305']) {
        expect(proxy(vmess(cipher))['protocol'], 'vmess');
      }
      expect(proxy(shadowsocks('aes-256-gcm'))['protocol'], 'shadowsocks');
    },
  );
}
