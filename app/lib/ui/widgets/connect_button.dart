import 'package:flutter/material.dart';

import '../../services/vpn_connection_service.dart';
import '../../theme.dart';

/// دکمه‌ی بزرگ دایره‌ای اتصال/قطع.
class ConnectButton extends StatelessWidget {
  const ConnectButton({super.key, required this.state, required this.onTap});

  final ConnState state;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final connected = state == ConnState.connected;
    final connecting = state == ConnState.connecting;
    final color = connColor(connected, connecting);

    // حین «در حال اتصال» هم قابل لمس است = لغو. قبلاً null بود و اگر هسته بی‌صدا
    // می‌مرد، کاربر راهی جز بستن اجباری اپ نداشت.
    return GestureDetector(
      onTap: onTap,
      child: AnimatedContainer(
        duration: const Duration(milliseconds: 250),
        width: 200,
        height: 200,
        decoration: BoxDecoration(
          shape: BoxShape.circle,
          gradient: RadialGradient(
            colors: [color.withValues(alpha: 0.25), Colors.transparent],
            radius: 0.9,
          ),
          border: Border.all(color: color, width: 3),
          boxShadow: [
            BoxShadow(color: color.withValues(alpha: 0.4), blurRadius: 30, spreadRadius: 2),
          ],
        ),
        child: Center(
          child: connecting
              ? SizedBox(
                  width: 56,
                  height: 56,
                  child: CircularProgressIndicator(color: color, strokeWidth: 3),
                )
              : Icon(Icons.power_settings_new_rounded, size: 80, color: color),
        ),
      ),
    );
  }
}
