import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter/services.dart';

class AppUpdateService {
  static const _platform = MethodChannel('freevpn/app_update');

  static Future<String?> installedVersion() async {
    if (!Platform.isAndroid) return null;
    return _platform.invokeMethod<String>('version');
  }

  static bool canDownload(String? url) {
    final uri = Uri.tryParse(url ?? '');
    return Platform.isAndroid &&
        uri != null &&
        uri.scheme == 'https' &&
        uri.host.isNotEmpty &&
        uri.userInfo.isEmpty;
  }

  static Future<void> download(
    String url,
    ProgressCallback onProgress,
    CancelToken cancelToken,
  ) async {
    if (!canDownload(url)) {
      throw const FormatException('Expected an HTTPS APK URL');
    }
    final path = (await _platform.invokeMethod<String>('downloadPath'))!;
    final file = File(path);
    if (await file.exists()) await file.delete();
    final dio = Dio(BaseOptions(
      connectTimeout: const Duration(seconds: 15),
      receiveTimeout: const Duration(seconds: 30),
      followRedirects: false,
    ));
    try {
      await dio.download(url, path,
          onReceiveProgress: onProgress, cancelToken: cancelToken);
    } finally {
      dio.close(force: true);
    }
  }

  static Future<bool> install() async =>
      (await _platform.invokeMethod<bool>('install'))!;
}
