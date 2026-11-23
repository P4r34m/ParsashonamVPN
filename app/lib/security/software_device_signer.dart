import 'dart:convert';
import 'dart:math';
import 'dart:typed_data';

import 'package:basic_utils/basic_utils.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:pointycastle/export.dart';

import 'device_signer.dart';

/// امضاکننده‌ی نرم‌افزاری — فقط برای توسعه/تست روی امولاتور.
/// کلید P-256 در حافظه‌ی امن ذخیره می‌شود (نه StrongBox → غیرقابل‌استفاده در production).
///
/// در production از [StrongBoxDeviceSigner] استفاده کن؛ این کلاس امنیت سخت‌افزاری ندارد.
class SoftwareDeviceSigner implements DeviceSigner {
  SoftwareDeviceSigner({FlutterSecureStorage? storage})
      : _storage = storage ?? const FlutterSecureStorage();

  final FlutterSecureStorage _storage;
  static const _privKeyKey = 'vpn_sw_ec_priv';

  ECPrivateKey? _priv;
  ECPublicKey? _pub;

  Future<void> _ensureKey() async {
    if (_priv != null) return;
    final pem = await _storage.read(key: _privKeyKey);
    if (pem != null) {
      _priv = CryptoUtils.ecPrivateKeyFromPem(pem);
      _pub = _publicFromPrivate(_priv!);
      return;
    }
    final pair = CryptoUtils.generateEcKeyPair(curve: 'prime256v1');
    _priv = pair.privateKey as ECPrivateKey;
    _pub = pair.publicKey as ECPublicKey;
    await _storage.write(key: _privKeyKey, value: CryptoUtils.encodeEcPrivateKeyToPem(_priv!));
  }

  static ECPublicKey _publicFromPrivate(ECPrivateKey priv) {
    final Q = priv.parameters!.G * priv.d;
    return ECPublicKey(Q, priv.parameters);
  }

  @override
  Future<String> publicKeyB64() async {
    await _ensureKey();
    final pem = CryptoUtils.encodeEcPublicKeyToPem(_pub!);
    final der = base64Decode(pem
        .replaceAll(RegExp(r'-----[^-]+-----'), '')
        .replaceAll(RegExp(r'\s'), ''));
    return base64Encode(der); // SubjectPublicKeyInfo — همان چیزی که سرور می‌خواهد
  }

  @override
  Future<void> reset() async {
    _priv = null;
    _pub = null;
    await _storage.delete(key: _privKeyKey);
  }

  @override
  Future<Uint8List> sign(String data) async {
    await _ensureKey();
    // 'SHA-256/ECDSA' پیام را internally با SHA-256 هش می‌کند (سازگار با SHA256withECDSA جاوا).
    // ECDSASigner به SecureRandom نیاز دارد؛ FortunaRandom را seed می‌کنیم.
    final rnd = FortunaRandom();
    final seedSrc = Random.secure();
    rnd.seed(KeyParameter(
      Uint8List.fromList(List<int>.generate(32, (_) => seedSrc.nextInt(256))),
    ));
    final signer = Signer('SHA-256/ECDSA') as ECDSASigner
      ..init(true, ParametersWithRandom(PrivateKeyParameter(_priv!), rnd));
    final sig = signer.generateSignature(
      Uint8List.fromList(utf8.encode(data)),
    ) as ECSignature;
    return _derEncode(sig.r, sig.s);
  }

  /// امضای ECDSA را به DER (SEQUENCE{INTEGER r, INTEGER s}) تبدیل می‌کند.
  static Uint8List _derEncode(BigInt r, BigInt s) {
    List<int> intBytes(BigInt v) {
      var bytes = _bigIntToBytes(v);
      // اگر بیت بالا ست باشد، 0x00 پیش‌وند تا مثبت تفسیر شود
      if (bytes.isNotEmpty && (bytes[0] & 0x80) != 0) bytes = [0, ...bytes];
      return [0x02, bytes.length, ...bytes];
    }

    final body = [...intBytes(r), ...intBytes(s)];
    return Uint8List.fromList([0x30, body.length, ...body]);
  }

  static List<int> _bigIntToBytes(BigInt v) {
    var hex = v.toRadixString(16);
    if (hex.length.isOdd) hex = '0$hex';
    final out = <int>[];
    for (var i = 0; i < hex.length; i += 2) {
      out.add(int.parse(hex.substring(i, i + 2), radix: 16));
    }
    return out;
  }
}
