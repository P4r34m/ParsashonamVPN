import 'package:flutter/services.dart';

import '../services/app_exceptions.dart';

/// امضاکننده‌ی درخواست‌ها. کلید ECDSA P-256 باید در StrongBox/TEE ساخته شود
/// و **غیرقابل‌استخراج** باشد تا حتی روی دستگاه روت‌شده هم قابل کپی نباشد.
abstract class DeviceSigner {
  /// کلید عمومی به‌صورت base64 از SubjectPublicKeyInfo (DER) — برای enrollment.
  Future<String> publicKeyB64();

  /// امضای ECDSA-P256-SHA256 روی [data]؛ خروجی DER خام.
  Future<Uint8List> sign(String data);

  /// کلید را پاک می‌کند تا [publicKeyB64] بعدی یک کلید تازه بسازد. برای وقتی
  /// که کلید Keystore خراب/ناپدید شده و هر sign شکست می‌خورد (بدون این، دستگاه
  /// تا ابد گیر می‌کرد چون ثبت‌نام دوباره فقط روی 401 انجام می‌شد).
  Future<void> reset();
}

/// پیاده‌سازی واقعی از طریق MethodChannel به کد Kotlin (AndroidKeyStore + StrongBox).
///
/// سمت Kotlin باید:
///   KeyPairGenerator("EC","AndroidKeyStore")
///     .initialize(KeyGenParameterSpec.Builder(alias, SIGN or VERIFY)
///        .setAlgorithmParameterSpec(ECGenParameterSpec("secp256r1"))
///        .setDigests(DIGEST_SHA256)
///        .setIsStrongBoxBacked(true)
///        .setAttestationChallenge(challenge)      // برای key attestation در enrollment
///        .build())
///   publicKey().encoded  → SubjectPublicKeyInfo (همان چیزی که سرور انتظار دارد)
///   Signature("SHA256withECDSA").sign()          → DER
class StrongBoxDeviceSigner implements DeviceSigner {
  StrongBoxDeviceSigner({this.channel = const MethodChannel('freevpn/strongbox')});

  final MethodChannel channel;

  /// هر شکستِ کانال (PlatformException با کد STRONGBOX_ERROR، نبودِ پلاگین،
  /// خروجی null) به [DeviceKeyException] تبدیل می‌شود.
  Future<T> _call<T>(String method, [Map<String, Object?>? args]) async {
    try {
      final v = await channel.invokeMethod<T>(method, args);
      if (v == null) throw DeviceKeyException('$method returned null');
      return v;
    } on DeviceKeyException {
      rethrow;
    } catch (e) {
      throw DeviceKeyException(e);
    }
  }

  @override
  Future<String> publicKeyB64() => _call<String>('publicKey');

  @override
  Future<Uint8List> sign(String data) => _call<Uint8List>('sign', {'data': data});

  @override
  Future<void> reset() async {
    try {
      await channel.invokeMethod<void>('reset');
    } catch (e) {
      throw DeviceKeyException(e);
    }
  }
}
