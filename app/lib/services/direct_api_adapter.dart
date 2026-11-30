import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/services.dart';

/// Keeps the existing Dio backend request and certificate settings when Android
/// must open it on a specific underlying network.
class DirectApiAdapter implements HttpClientAdapter {
  DirectApiAdapter(this.standard, this.pins);

  final HttpClientAdapter standard;
  final List<String> pins;
  static const _channel = MethodChannel('freevpn/direct_api');

  @override
  Future<ResponseBody> fetch(RequestOptions options, Stream<Uint8List>? requestStream,
      Future<void>? cancelFuture) async {
    try {
      final network = await _channel.invokeMethod<int>('network');
      if (network == null) return standard.fetch(options, requestStream, cancelFuture);
      final body = BytesBuilder(copy: false);
      if (requestStream != null) await requestStream.forEach(body.add);
      final response = (await _channel.invokeMapMethod<String, dynamic>('request', {
        'network': network,
        'url': options.uri.toString(),
        'method': options.method,
        'headers': options.headers.map((k, v) => MapEntry(k, v is Iterable ? v.join(', ') : v.toString())),
        'body': requestStream == null ? null : body.takeBytes(),
        'connectTimeout': options.connectTimeout?.inMilliseconds ?? 8000,
        'receiveTimeout': options.receiveTimeout?.inMilliseconds ?? 12000,
        'pins': pins,
      }))!;
      final headers = (response['headers'] as Map).map((k, v) =>
          MapEntry(k.toString().toLowerCase(), (v as List).cast<String>()));
      return ResponseBody.fromBytes(response['body'] as Uint8List, response['status'] as int, headers: headers);
    } on PlatformException catch (e) {
      throw DioException.connectionError(requestOptions: options, reason: e.message ?? e.code);
    }
  }

  @override
  void close({bool force = false}) => standard.close(force: force);
}
