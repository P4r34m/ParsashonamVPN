import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter/services.dart' show rootBundle;

/// manifest کلیدهای عمومی که همراه اپ عرضه می‌شود (assets/manifest.json).
/// فقط کلید عمومی — هیچ رازی. با `php artisan vpn:manifest --write` تولید می‌شود.
class VpnManifest {
  VpnManifest({required this.kdfContext, required this.keys});

  final String kdfContext;

  /// key_id → server static public key (raw 32B)
  final Map<int, Uint8List> keys;

  int? _activeKeyId;
  int? get activeKeyId => _activeKeyId;

  static Future<VpnManifest> loadFromAsset([String path = 'assets/manifest.json']) async {
    final raw = await rootBundle.loadString(path);
    return VpnManifest.fromJson(jsonDecode(raw) as Map<String, dynamic>);
  }

  factory VpnManifest.fromJson(Map<String, dynamic> json) {
    final keys = <int, Uint8List>{};
    int? active;
    for (final k in (json['keys'] as List)) {
      final id = k['key_id'] as int;
      keys[id] = base64Decode(k['s_pub'] as String);
      if (k['status'] == 'active') active = id;
    }
    return VpnManifest(kdfContext: json['kdf'] as String, keys: keys)
      .._activeKeyId = active;
  }

  Uint8List? publicKeyFor(int keyId) => keys[keyId];
}
