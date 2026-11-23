import 'package:flutter/material.dart';

import '../../l10n/strings.dart';
import '../../security/secure_config_client.dart';

/// تبدیل کد کشور ISO-2 به ایموجی پرچم.
String flagEmoji(String? code) {
  if (code == null || code.length != 2) return '🌐';
  final up = code.toUpperCase();
  return String.fromCharCodes(
    up.codeUnits.map((c) => 0x1F1E6 + (c - 0x41)),
  );
}

/// نشانگر پینگ با رنگ کیفیت — مشترک بین لیست سرورها و کارت صفحه‌ی اصلی.
/// null = در حال اندازه‌گیری، منفی = بی‌پاسخ، صفر یا بیشتر = میلی‌ثانیه.
class PingBadge extends StatelessWidget {
  const PingBadge({super.key, required this.ping, this.verified = true});

  final int? ping;

  /// عدد از تستِ واقعی آمده؟ false = فقط TCP (ممکن است جعبه‌ی DPI جوابش را داده
  /// باشد)، پس خاکستری نشان داده می‌شود تا «خوب» به نظر نرسد.
  final bool verified;

  /// مثل V2rayNG: هر تستِ موفق سبز است. تأخیرِ واقعی (دست‌دهیِ پروتکل + TLS +
  /// درخواست) طبیعتاً ۳۰۰ تا ۸۰۰ میلی‌ثانیه است؛ رنگ‌بندیِ آستانه‌ای همه‌ی سرورهای
  /// سالم را قرمز نشان می‌داد. فقط «وصل نمی‌شود» قرمز است.
  static Color colorFor(int ms) => const Color(0xFF009966); // colorPing در V2rayNG

  @override
  Widget build(BuildContext context) {
    if (ping == null) {
      return const SizedBox(
        width: 18, height: 18,
        child: CircularProgressIndicator(strokeWidth: 2),
      );
    }
    final s = S.of(context);
    if (ping! < 0) {
      // مثل V2rayNG: «-1 ms» با colorPingRed
      return Tooltip(
        message: s.pingNoConnect,
        child: const Directionality(
          textDirection: TextDirection.ltr,
          child: Text('-1 ms', style: TextStyle(color: Color(0xFFFF0099), fontWeight: FontWeight.bold)),
        ),
      );
    }
    // «120 ms» متن لاتین است؛ داخل چیدمان RTL باید صریحاً LTR شود وگرنه جابه‌جا می‌شود.
    final text = Directionality(
      textDirection: TextDirection.ltr,
      child: Text(
        '$ping ms',
        style: verified
            ? TextStyle(color: colorFor(ping!), fontWeight: FontWeight.bold)
            : TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant),
      ),
    );
    return verified ? text : Tooltip(message: s.pingUnverified, child: text);
  }
}

class ServerTile extends StatelessWidget {
  const ServerTile({
    super.key,
    required this.server,
    required this.ping,
    required this.selected,
    required this.onTap,
    this.verified = true,
    this.badge,
  });

  final VpnServerConfig server;
  final int? ping; // null=در حال تست، -1=ناموفق، >=0 ms
  final bool selected;
  final VoidCallback onTap;
  final bool verified;

  /// «عمومی»/«شخصی» — فقط وقتی فهرست هر دو نوع را دارد (وگرنه نویز است).
  final String? badge;

  @override
  Widget build(BuildContext context) {
    return Card(
      child: ListTile(
        onTap: onTap,
        leading: Text(flagEmoji(server.country), style: const TextStyle(fontSize: 28)),
        title: Row(
          children: [
            Flexible(child: Text(server.name, overflow: TextOverflow.ellipsis)),
            if (server.premium) ...[
              const SizedBox(width: 6),
              const Icon(Icons.workspace_premium, size: 16, color: Color(0xFFF59E0B)),
            ],
            if (badge != null) ...[
              const SizedBox(width: 6),
              _Badge(text: badge!, strong: !server.isPublic),
            ],
          ],
        ),
        subtitle: Text(server.protocol.toUpperCase()),
        trailing: PingBadge(ping: ping, verified: verified),
        selected: selected,
        selectedTileColor: Theme.of(context).colorScheme.primary.withValues(alpha: 0.12),
      ),
    );
  }
}

class _Badge extends StatelessWidget {
  const _Badge({required this.text, required this.strong});

  final String text;
  final bool strong;

  @override
  Widget build(BuildContext context) {
    final c = strong ? Theme.of(context).colorScheme.primary : Theme.of(context).colorScheme.onSurfaceVariant;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 1),
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(6),
        border: Border.all(color: c.withValues(alpha: 0.5)),
      ),
      child: Text(text, style: TextStyle(fontSize: 11, color: c)),
    );
  }
}
