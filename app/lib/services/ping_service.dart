import 'dart:async';
import 'dart:io';

import '../security/secure_config_client.dart';
import 'vpn_connection_service.dart';
import 'vpn_endpoint.dart';

/// نتیجه‌ی پینگ یک سرور.
class PingResult {
  PingResult(this.server, this.ms);
  final VpnServerConfig server;
  final int ms; // -1 = ناموفق

  bool get ok => ms >= 0;
}

/// اندازه‌گیری تأخیر با اتصال خام TCP — الگوبرداری‌شده از V2rayNG.
///
/// چرا سوکت خام و نه درخواست HTTP از داخل هسته‌ی v2ray؟ چون تست داخل‌هسته
/// برای گرفتن عدد، به یک تونلِ از قبل سالم و دسترسی به اینترنتِ آزاد نیاز دارد؛
/// روی شبکه‌ی فیلترشده همه‌ی سرورها «ناموفق» می‌شوند حتی اگر سالم باشند.
/// اتصال TCP مستقیماً به خود سرور زده می‌شود و همیشه عدد معنادار می‌دهد.
///
/// مثل V2rayNG زمان‌سنجی *قبل از* resolve شدن نام دامنه شروع می‌شود، پس زمان
/// DNS هم داخل عدد نهایی هست — همان چیزی که کاربر در عمل تجربه می‌کند.
class TcpPinger {
  const TcpPinger({
    this.attempts = 2,
    this.timeout = const Duration(milliseconds: 1500),
  });

  /// تعداد تلاش؛ کمینه‌ی نتایج گزارش می‌شود تا یک SYN گم‌شده عدد را خراب نکند.
  /// (نسخه‌های قدیمی‌تر V2rayNG دقیقاً همین «بهترین از ۲» را داشتند.)
  final int attempts;
  final Duration timeout;

  Future<int> ping(String host, int port) async {
    var best = -1;

    for (var i = 0; i < attempts; i++) {
      final sw = Stopwatch()..start();
      Socket? socket;
      try {
        socket = await Socket.connect(host, port, timeout: timeout);
        final ms = sw.elapsedMilliseconds;
        if (best == -1 || ms < best) best = ms;
      } catch (_) {
        // شکست این تلاش؛ تلاش بعدی ممکن است جواب دهد.
      } finally {
        socket?.destroy();
      }
    }

    return best;
  }
}

/// امضای اندازه‌گیری، تا در تست بتوان بدون شبکه‌ی واقعی جایگزینش کرد.
typedef PingProbe = Future<int> Function(String host, int port);

/// امضای تستِ واقعی (از هسته)، برای جایگزینی در تست‌های واحد.
typedef RealProbe = Future<int> Function(VpnServerConfig server);

/// پینگ همه‌ی سرورها با هم‌زمانی محدود و گزارش تدریجی نتایج.
class PingService {
  /// به‌طور پیش‌فرض از پینگ نیتیوِ پلاگین استفاده می‌کند، چون تنها آن می‌تواند
  /// سوکت را با VpnService.protect از تونل بیرون نگه دارد؛ اندازه‌گیریِ سمت Dart
  /// هنگام اتصال از داخل tun رد می‌شود و عدد دروغ می‌دهد.
  /// اگر سرویس VPN در دسترس نباشد (تست‌های واحد) به پیاده‌سازی Dart برمی‌گردد.
  PingService(
    VpnConnectionService? vpn, {
    this.concurrency = 16, // پیش‌فرض V2rayNG
    PingProbe? probe,
    RealProbe? realProbe,
  })  : _vpn = vpn,
        _probe = probe ?? (vpn == null ? const TcpPinger().ping : vpn.tcpPing),
        _realProbe = realProbe;

  /// فقط برای [realDelay] لازم است؛ در تست‌های واحد null داده می‌شود.
  final VpnConnectionService? _vpn;
  final int concurrency;
  final PingProbe _probe;
  final RealProbe? _realProbe;

  /// نتیجه‌ی تستِ واقعی که «تست نشد» معنا می‌دهد، نه «وصل نمی‌شود» (مثلاً نیتیو
  /// دید VPN هنوز ترافیکِ این اپ را می‌برد و -2 داد). نباید ثبت شود؛ بعداً دوباره.
  static bool untested(int ms) => ms <= -2;

  /// همه را پینگ می‌کند و با هر نتیجه [onEach] را صدا می‌زند (آپدیت زنده‌ی UI).
  /// خروجی نهایی: مرتب‌شده از سریع‌ترین به کندترین (ناموفق‌ها آخر).
  Future<List<PingResult>> pingAll(
    List<VpnServerConfig> servers, {
    void Function(PingResult)? onEach,
  }) async {
    final results = <PingResult>[];
    final queue = List<VpnServerConfig>.from(servers);

    Future<void> worker() async {
      while (queue.isNotEmpty) {
        final s = queue.removeAt(0);
        final r = PingResult(s, await measure(s));
        results.add(r);
        onEach?.call(r);
      }
    }

    if (queue.isEmpty) return const [];

    final workers = List.generate(
      concurrency.clamp(1, servers.length),
      (_) => worker(),
    );
    await Future.wait(workers);

    return sortByPing(results);
  }

  /// تأخیر یک سرور: مقصد را از لینک کانفیگ درمی‌آورد و TCP می‌زند.
  Future<int> measure(VpnServerConfig server) async {
    final endpoint = VpnEndpoint.parse(server.uri);
    if (endpoint == null) return -1; // لینکی که مقصدش قابل استخراج نیست
    return _probe(endpoint.host, endpoint.port);
  }

  /// تأخیرِ «واقعی»: یک درخواستِ HTTP از خودِ پروتکلِ کانفیگ (Real delay در V2rayNG).
  ///
  /// چرا لازم است: پینگِ TCP فقط دست‌دهیِ TCP را می‌سنجد و روی اپراتورهایی مثل
  /// همراه اول، جعبه‌ی DPI خودش به SYN جواب می‌دهد — عددی کم و «خوب» برای سروری که
  /// پروتکلش مسدود است و هرگز وصل نمی‌شود. این تست را جعبه نمی‌تواند جعل کند.
  /// فقط وقتی تونل خاموش است معنا دارد (وگرنه از داخلِ تونل می‌رود).
  Future<int> realDelay(VpnServerConfig server) async {
    final probe = _realProbe;
    if (probe != null) return probe(server);
    return await _vpn?.delay(server) ?? -1;
  }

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
