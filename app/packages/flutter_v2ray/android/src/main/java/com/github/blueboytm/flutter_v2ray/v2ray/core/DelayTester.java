package com.github.blueboytm.flutter_v2ray.v2ray.core;

import static com.github.blueboytm.flutter_v2ray.v2ray.utils.Utilities.getUserAssetsPath;

import android.content.Context;
import android.util.Log;
import android.net.Network;
import java.util.List;
import com.github.blueboytm.flutter_v2ray.v2ray.utils.PhysicalNetwork;

import org.json.JSONArray;
import org.json.JSONObject;

import libv2ray.Libv2ray;

/**
 * تستِ «تأخیرِ واقعی» مثل V2rayNG (RealPingWorkerService + postProcessForSpeedtest)،
 * در پروسه‌ی اصلیِ اپ.
 *
 * عمداً به V2rayCoreManager دست نمی‌زند: ساختنِ آن (getInstance) در این پروسه
 * Libv2ray.newV2RayPoint را اجرا می‌کرد، که ProtectedDialerِ قدیمی را برای *کلِ*
 * پروسه نصب می‌کند — فقط اولین IP، connectِ مسدودکننده بی‌تایم‌اوت، DNSِ بومیِ ۱۰
 * ثانیه‌ای — منشأ «TLS handshake timeout»های دروغین روی سرورهای سالم. بدونِ آن هسته
 * DefaultSystemDialer را به‌کار می‌برد (net.Dialer با DialContext و همه‌ی IPها)،
 * مثل V2rayNGِ امروزی.
 */
public final class DelayTester {
    private static final String TAG = "DelayTester";
    private static volatile boolean envReady = false;

    private DelayTester() {
    }

    /**
     * محیطِ هسته (مسیرِ geoip/geosite) در همین پروسه؛ initV2Env قبلاً فقط در پروسه‌ی
     * جدای سرویس VPN صدا زده می‌شد و بی‌آن هر تستی شکست می‌خورد.
     */
    public static synchronized void ensureEnv(final Context context) {
        if (envReady) return;
        try {
            // مثل CoreNativeManagerِ V2rayNG: بدون Context، اگر فایلِ geo گم باشد gomobile
            // با log.Fatalf کلِ پروسه‌ی اپ را می‌کشد
            go.Seq.setContext(context.getApplicationContext());
            Libv2ray.initV2Env(getUserAssetsPath(context), "");
            Context app = context.getApplicationContext();
            Libv2ray.initProbeDialer((transport, host, port) -> {
                Network network = PhysicalNetwork.forProbe(app);
                return network == null ? -1 : PhysicalNetwork.openSocket(app, network, transport, host, port);
            });
            envReady = true;
        } catch (Throwable e) {
            Log.e(TAG, "ensureEnv failed => ", e);
        }
    }

    /**
     * همان postProcessForSpeedtestِ V2rayNG: inbound و قوانینِ routing خالی، dns/fakedns/
     * stats/policy حذف، mux روی هر outbound حذف. outboundِ پروکسی اول می‌ماند (بی‌router
     * اولین outbound استفاده می‌شود). خالی کردنِ rules و dns یعنی LoadJSONConfig اصلاً
     * سراغِ geoip/geosite نمی‌رود.
     */
    static String trimForSpeedtest(final String config) {
        try {
            JSONObject c = new JSONObject(config);
            c.put("inbounds", new JSONArray());
            JSONObject routing = c.optJSONObject("routing");
            if (routing != null) routing.put("rules", new JSONArray());
            c.remove("dns");
            c.remove("fakedns");
            c.remove("stats");
            c.remove("policy");
            JSONArray outbounds = c.optJSONArray("outbounds");
            if (outbounds != null) {
                for (int i = 0; i < outbounds.length(); i++) {
                    JSONObject o = outbounds.optJSONObject(i);
                    if (o != null) o.remove("mux");
                }
            }
            JSONObject log = c.optJSONObject("log");
            // «none» نه «warning»: با چند تستِ هم‌زمان logcat را پر نکند
            if (log != null) log.put("loglevel", "none");
            return c.toString();
        } catch (Exception e) {
            Log.e(TAG, "trim failed, testing raw config: " + e);
            return config;
        }
    }

    /** میلی‌ثانیه، یا -1 اگر وصل نشد (هر خطا مثل V2rayNG به -1 نگاشت می‌شود). */
    public static long measure(final Context context, final String config, final String url) {
        ensureEnv(context);
        if (!envReady) return -2;
        try (PhysicalNetwork.Routes routes = PhysicalNetwork.acquire(context, false)) {
            String testConfig = trimForSpeedtest(config);
            if (routes.networks == null) {
                long ms = Libv2ray.measureOutboundDelay(testConfig, url);
                return PhysicalNetwork.candidates(context) == null ? ms : -2;
            }
            for (Network network : routes.networks) {
                java.util.concurrent.atomic.AtomicBoolean connected = new java.util.concurrent.atomic.AtomicBoolean();
                try {
                    long ms = Libv2ray.measureOutboundDelayOnNetwork(testConfig, url,
                        (transport, host, port) -> {
                            long fd = PhysicalNetwork.openSocket(context, network, transport, host, port);
                            connected.set(true);
                            return fd;
                        });
                    List<Network> current = PhysicalNetwork.candidates(context);
                    if (current == null || !current.contains(network)) continue;
                    if (ms >= 0) {
                        PhysicalNetwork.markWorking(network);
                        routes.keepForStartup();
                        return ms;
                    }
                    if (connected.get()) return -1;
                } catch (Exception ignored) {
                    if (connected.get()) return -1;
                }
                // Another visible bearer may permit direct sockets on this VPN.
            }
            return -2;
        } catch (Exception e) {
            Log.e(TAG, e.toString());
            try {
                return PhysicalNetwork.candidates(context) == null ? -1L : -2L;
            } catch (Exception ignored) {
                return -2L;
            }
        }
    }
}
