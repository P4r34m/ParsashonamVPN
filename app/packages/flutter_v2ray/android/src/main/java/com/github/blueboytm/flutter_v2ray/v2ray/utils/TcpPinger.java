package com.github.blueboytm.flutter_v2ray.v2ray.utils;

import android.content.Context;
import android.net.ConnectivityManager;
import android.net.Network;
import android.net.NetworkCapabilities;
import android.os.Build;
import android.os.SystemClock;

import com.github.blueboytm.flutter_v2ray.v2ray.services.V2rayVPNService;

import java.net.InetAddress;
import java.net.InetSocketAddress;
import java.net.Socket;

/**
 * [FreeVPN] پینگ TCP به سبک V2rayNG که از داخل تونل رد نمی‌شود.
 *
 * چرا VpnService.protect() کافی نیست: سرویس تونل در پروسه‌ی جدای
 * «:RunSoLibV2RayDaemon» اجرا می‌شود، پس مرجع آن در پروسه‌ی اصلی (جایی که این
 * کد از متدچنل صدا زده می‌شود) همیشه null است و protect عملاً no-op می‌شود.
 *
 * راه درست و مستقل از پروسه: سوکت را صریحاً به شبکه‌ی فیزیکیِ غیر-VPN بایند
 * می‌کنیم. Network.getSocketFactory سوکتی می‌سازد که به همان شبکه چسبیده، و
 * Network.getAllByName نام را هم روی همان شبکه resolve می‌کند تا حتی DNS هم
 * وارد تونل نشود.
 *
 * رفتار اندازه‌گیری عمداً مطابق نسخه‌های قدیمی‌تر V2rayNG است: چند تلاش و گزارش
 * «کمینه»، چون یک SYN گم‌شده در موبایل حدود یک ثانیه به عدد اضافه می‌کند.
 */
public final class TcpPinger {

    private TcpPinger() {
    }

    /**
     * @return تأخیر بر حسب میلی‌ثانیه، یا -1 اگر هیچ تلاشی موفق نشد.
     */
    public static long ping(final Context context, final String host, final int port,
                            final int timeoutMs, final int attempts) {
        final Network network = pickUnderlyingNetwork(context);
        long best = -1;
        final int tries = Math.max(1, attempts);

        for (int i = 0; i < tries; i++) {
            final long one = connectOnce(network, host, port, timeoutMs);
            if (one >= 0 && (best == -1 || one < best)) {
                best = one;
            }
        }
        return best;
    }

    /**
     * شبکه‌ی واقعیِ زیرین (وای‌فای یا دیتای موبایل) را پیدا می‌کند و شبکه‌ی VPN
     * را رد می‌کند. اگر چیزی پیدا نشد null برمی‌گرداند و در آن صورت سوکت معمولی
     * ساخته می‌شود (وقتی تونلی بالا نیست همین درست است).
     */
    private static Network pickUnderlyingNetwork(final Context context) {
        if (context == null) {
            return null;
        }
        try {
            final ConnectivityManager cm =
                    (ConnectivityManager) context.getApplicationContext()
                            .getSystemService(Context.CONNECTIVITY_SERVICE);
            if (cm == null) {
                return null;
            }
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                Network active = cm.getActiveNetwork();
                NetworkCapabilities caps = cm.getNetworkCapabilities(active);
                if (caps != null && caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_NOT_VPN)
                        && caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)) {
                    return active;
                }
            }
            for (final Network n : cm.getAllNetworks()) {
                final NetworkCapabilities caps = cm.getNetworkCapabilities(n);
                if (caps == null) {
                    continue;
                }
                if (caps.hasTransport(NetworkCapabilities.TRANSPORT_VPN)) {
                    continue; // دقیقاً همان چیزی که می‌خواهیم دور بزنیم
                }
                if (!caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)) {
                    continue;
                }
                if (caps.hasTransport(NetworkCapabilities.TRANSPORT_WIFI)
                        || caps.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR)
                        || caps.hasTransport(NetworkCapabilities.TRANSPORT_ETHERNET)) {
                    return n;
                }
            }
        } catch (Exception ignored) {
            // در بدترین حالت به سوکت معمولی برمی‌گردیم
        }
        return null;
    }

    private static long connectOnce(final Network network, final String host,
                                    final int port, final int timeoutMs) {
        Socket socket = null;
        // زمان‌سنجی پیش از resolve شروع می‌شود تا زمان DNS هم در عدد دیده شود
        // — همان کاری که V2rayNG می‌کند و همان چیزی که کاربر تجربه می‌کند.
        final long start = SystemClock.elapsedRealtime();
        try {
            final InetSocketAddress target;
            if (network != null) {
                // resolve روی همان شبکه‌ی فیزیکی، نه از مسیر تونل
                final InetAddress[] addresses = network.getAllByName(host);
                if (addresses == null || addresses.length == 0) {
                    return -1;
                }
                target = new InetSocketAddress(addresses[0], port);
                socket = network.getSocketFactory().createSocket();
            } else {
                target = new InetSocketAddress(host, port);
                socket = new Socket();
                // اگر تونل بالا باشد و شبکه‌ی زیرین پیدا نشده باشد، این آخرین
                // تلاش برای بیرون نگه‌داشتن سوکت است (فقط در پروسه‌ی سرویس مؤثر).
                V2rayVPNService.protectSocket(socket);
            }

            socket.connect(target, timeoutMs);
            return SystemClock.elapsedRealtime() - start;
        } catch (Exception e) {
            return -1;
        } finally {
            if (socket != null) {
                try {
                    if (!socket.isClosed()) {
                        socket.close();
                    }
                } catch (Exception ignored) {
                    // بستن سوکت نباید نتیجه را خراب کند
                }
            }
        }
    }
}
