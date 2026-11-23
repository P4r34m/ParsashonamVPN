import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:dio/dio.dart';
import 'package:dio/io.dart';

/// Dio با pinning گواهی (لایه L1). fail-closed: هر گواهی خارج از pinها socket را می‌بندد.
///
/// [pinsSha256B64] = SHA-256(DER گواهی) به base64.
/// محاسبه‌ی pin (تا زمانی که گواهی ثابت است):
///   openssl s_client -connect host:443 </dev/null 2>/dev/null \
///     | openssl x509 -outform der | openssl dgst -sha256 -binary | base64
///
/// ارتقای توصیه‌شده در production: **SPKI pinning** (به‌جای کل گواهی، فقط کلید عمومی)
/// تا با تمدید گواهی و کلید ثابت نشکند:
///   ... | openssl x509 -pubkey -noout | openssl pkey -pubin -outform der \
///        | openssl dgst -sha256 -binary | base64
/// و در اینجا به‌جای cert.der روی SPKI هش بگیر (با basic_utils استخراج SPKI).
Dio buildPinnedDio({
  required String baseUrl,
  required List<String> pinsSha256B64,
  Duration timeout = const Duration(seconds: 15),
}) {
  final dio = Dio(BaseOptions(
    baseUrl: baseUrl,
    connectTimeout: timeout,
    receiveTimeout: timeout,
    // پاسخ configs باینری است؛ در هر فراخوانی responseType را bytes می‌گذاریم.
  ));

  final adapter = IOHttpClientAdapter();
  adapter.validateCertificate = (X509Certificate? cert, String host, int port) {
    if (cert == null) return false;
    final digest = base64Encode(sha256.convert(cert.der).bytes);
    return pinsSha256B64.contains(digest);
  };
  dio.httpClientAdapter = adapter;

  return dio;
}
