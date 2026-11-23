/// فراهم‌کننده‌ی توکن Play Integrity برای enrollment (لایه L3).
abstract class IntegrityProvider {
  /// توکن یکپارچگی را با [challenge] به‌عنوان requestHash می‌گیرد.
  Future<String> token(String challenge);
}

/// درایور توسعه: توکن ساختگی. فقط وقتی سرور روی VPN_ATTESTATION_DRIVER=null است.
class DevIntegrityProvider implements IntegrityProvider {
  @override
  Future<String> token(String challenge) async => 'dev-token';
}

/// درایور واقعی — با play_integrity_flutter یا MethodChannel به StandardIntegrityManager.
/// مثال (play_integrity_flutter):
///   final token = await PlayIntegrity.instance.requestIntegrityToken(
///     nonce: challenge, cloudProjectNumber: <PROJECT_NUMBER>);
/// سپس سرور با decodeIntegrityToken آن را تأیید می‌کند.
