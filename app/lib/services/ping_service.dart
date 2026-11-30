import '../security/secure_config_client.dart';

/// نتیجه‌ی پینگ یک سرور.
class PingResult {
  PingResult(this.server, this.ms);
  final VpnServerConfig server;
  final int ms; // -1 = ناموفق

  bool get ok => ms >= 0;
}

typedef RealProbe = Future<int> Function(VpnServerConfig server);

class PingService {
  PingService(this.realDelay);

  final RealProbe realDelay;

  /// نتیجه‌ی تستِ واقعی که «تست نشد» معنا می‌دهد، نه «وصل نمی‌شود» (مثلاً نیتیو
  /// دید VPN هنوز ترافیکِ این اپ را می‌برد و -2 داد). نباید ثبت شود؛ بعداً دوباره.
  static bool untested(int ms) => ms <= -2;

  /// تستِ واقعیِ چند سرور با هم‌زمانیِ محدود (هر تست یک نمونه‌ی هسته است).
  /// [keepGoing] false شود (مثلاً کاربر وصل شد) → بقیه تست نمی‌شوند و نتیجه‌ی
  /// تست‌های در جریان هم دور ریخته می‌شود. [shouldTest] هنگامِ برداشتن از صف
  /// پرسیده می‌شود، چون شرطش (مثلاً سهمیه) ممکن است وسطِ دور عوض شود.
  /// [onEach] هر نتیجه را می‌گیرد، حتی «تست نشد» ([untested]).
  ///
  /// true = صف کامل تمام شد و هیچ نتیجه‌ای «تست نشد» نبود.
  Future<bool> realDelayAll(
    List<VpnServerConfig> servers, {
    required void Function(VpnServerConfig server, int ms) onEach,
    bool Function()? keepGoing,
    bool Function(VpnServerConfig server)? shouldTest,
    int concurrency = 8,
  }) async {
    if (servers.isEmpty) return true;
    final queue = List<VpnServerConfig>.from(servers);
    var complete = true;
    bool go() => keepGoing?.call() ?? true;

    Future<void> worker() async {
      while (queue.isNotEmpty) {
        if (!go()) {
          complete = false;
          return;
        }
        final s = queue.removeAt(0);
        if (shouldTest != null && !shouldTest(s)) continue;
        final ms = await realDelay(s);
        if (!go()) {
          complete = false;
          return;
        }
        if (untested(ms)) complete = false;
        onEach(s, ms);
      }
    }

    await Future.wait(List.generate(concurrency.clamp(1, servers.length), (_) => worker()));
    return complete;
  }

  static List<PingResult> sortByPing(List<PingResult> list) {
    final copy = List<PingResult>.from(list);
    copy.sort((a, b) {
      if (a.ok && !b.ok) return -1;
      if (!a.ok && b.ok) return 1;
      if (!a.ok && !b.ok) return 0;
      return a.ms.compareTo(b.ms);
    });
    return copy;
  }

  /// سریع‌ترین سرور (کمترین پینگ موفق)، یا null اگر هیچ‌کدام پاسخ ندادند.
  static VpnServerConfig? fastest(List<PingResult> results) {
    final sorted = sortByPing(results);
    if (sorted.isEmpty || !sorted.first.ok) return null;
    return sorted.first.server;
  }
}
