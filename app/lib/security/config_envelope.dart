import 'dart:convert';
import 'dart:typed_data';

import 'package:sodium_libs/sodium_libs_sumo.dart';

/// رمزگشایی پاکت double-DH (لایه L2). دقیقاً متناظر با ConfigEnvelope سمت سرور.
///
/// قالب envelope:
///   [0]      version
///   [1..4]   key_id (BE)
///   [5..36]  es_pub (32B)
///   [37..60] nonce  (24B)
///   [61..]   ciphertext ‖ tag
class ConfigEnvelope {
  ConfigEnvelope(this.sodium, {this.kdfContext = 'noxvpn/v1/kdf'});

  final SodiumSumo sodium;
  final String kdfContext;

  static const int headerLen = 61;

  /// یک جفت‌کلید موقت X25519 برای این درخواست می‌سازد. secret به‌صورت SecureKey.
  ({SecureKey secret, Uint8List public}) newEphemeral() {
    final secret = sodium.secureRandom(sodium.crypto.scalarmult.scalarBytes);
    final public = sodium.crypto.scalarmult.base(n: secret);
    return (secret: secret, public: public);
  }

  /// envelope را با کلید موقت کلاینت و کلید عمومی استاتیک سرور باز می‌کند.
  /// در صورت شکست احراز (tag) استثنا پرتاب می‌شود — نباید retry شود.
  Map<String, dynamic> open({
    required Uint8List envelope,
    required SecureKey ephemeralSecret,
    required Uint8List ephemeralPublic,
    required Uint8List serverStaticPublic,
  }) {
    if (envelope.length < headerLen + 16) {
      throw StateError('envelope too short');
    }

    final version = envelope[0];
    final keyId = ByteData.sublistView(envelope, 1, 5).getUint32(0, Endian.big);
    final esPub = Uint8List.sublistView(envelope, 5, 37);
    final nonce = Uint8List.sublistView(envelope, 37, 61);
    final ct = Uint8List.sublistView(envelope, 61);

    final dhEeKey = sodium.crypto.scalarmult(n: ephemeralSecret, p: esPub);
    final dhEsKey = sodium.crypto.scalarmult(n: ephemeralSecret, p: serverStaticPublic);
    final dhEe = dhEeKey.extractBytes();
    final dhEs = dhEsKey.extractBytes();
    dhEeKey.dispose();
    dhEsKey.dispose();

    final kdfInput = BytesBuilder()
      ..add(utf8.encode(kdfContext))
      ..add(dhEe)
      ..add(dhEs)
      ..add(ephemeralPublic)
      ..add(esPub)
      ..add(serverStaticPublic)
      ..add(_u32be(keyId));

    final keyBytes = sodium.crypto.genericHash(
      message: kdfInput.toBytes(),
      outLen: 32,
    );

    final aad = BytesBuilder()
      ..add([version])
      ..add(_u32be(keyId))
      ..add(ephemeralPublic)
      ..add(esPub);

    final key = sodium.secureCopy(keyBytes);
    try {
      final plain = sodium.crypto.aeadXChaCha20Poly1305IETF.decrypt(
        cipherText: ct,
        additionalData: aad.toBytes(),
        nonce: nonce,
        key: key,
      );
      return jsonDecode(utf8.decode(plain)) as Map<String, dynamic>;
    } finally {
      key.dispose();
    }
  }

  static Uint8List _u32be(int v) {
    final b = ByteData(4)..setUint32(0, v, Endian.big);
    return b.buffer.asUint8List();
  }
}
