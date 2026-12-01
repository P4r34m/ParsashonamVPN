import 'package:flutter/services.dart';

enum RoutingMode { off, bypass, only }

class AppRouting {
  static const channel = MethodChannel('freevpn/app_routing');

  AppRouting(this.mode, this.bypass, this.only);
  RoutingMode mode;
  final Set<String> bypass;
  final Set<String> only;
  Set<String> get selected => mode == RoutingMode.only ? only : bypass;

  static Future<AppRouting> read() async {
    final map = (await channel.invokeMapMethod<String, dynamic>('read'))!;
    return AppRouting(
      RoutingMode.values.byName(map['mode'] as String),
      Set<String>.from(map['bypass'] as List),
      Set<String>.from(map['only'] as List),
    );
  }

  static Future<List<RoutingApp>> apps() async {
    final rows = (await channel.invokeListMethod<dynamic>('apps'))!;
    return [
      for (final row in rows)
        RoutingApp(row['package'], row['label'], row['icon']),
    ];
  }

  Future<void> save() => channel.invokeMethod<void>('save', {
    'mode': mode.name,
    'bypass': bypass.toList(),
    'only': only.toList(),
  });

  static Future<({List<String> blocked, List<String> allowed})> active() async {
    final map = (await channel.invokeMapMethod<String, dynamic>('active'))!;
    return (
      blocked: List<String>.from(map['blocked']),
      allowed: List<String>.from(map['allowed']),
    );
  }
}

class RoutingApp {
  const RoutingApp(this.package, this.label, this.icon);
  final String package;
  final String label;
  final Uint8List? icon;
}
