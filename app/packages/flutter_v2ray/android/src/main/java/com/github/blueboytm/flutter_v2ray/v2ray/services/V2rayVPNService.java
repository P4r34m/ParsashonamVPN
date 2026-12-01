package com.github.blueboytm.flutter_v2ray.v2ray.services;

import com.github.blueboytm.flutter_v2ray.v2ray.utils.TunnelEvents;
import android.app.Service;
import android.content.Intent;
import android.net.LocalSocket;
import android.net.LocalSocketAddress;
import android.net.VpnService;
import android.os.Build;
import android.os.ParcelFileDescriptor;
import android.util.Log;

import com.github.blueboytm.flutter_v2ray.v2ray.core.V2rayCoreManager;
import com.github.blueboytm.flutter_v2ray.v2ray.interfaces.V2rayServicesListener;
import com.github.blueboytm.flutter_v2ray.v2ray.utils.AppConfigs;
import com.github.blueboytm.flutter_v2ray.v2ray.utils.V2rayConfig;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

import java.io.File;
import java.io.FileDescriptor;
import java.io.OutputStream;
import java.util.ArrayList;
import java.util.Arrays;

public class V2rayVPNService extends VpnService implements V2rayServicesListener {
    private ParcelFileDescriptor mInterface;
    private Process process;
    private V2rayConfig v2rayConfig;
    private volatile boolean isRunning = true;

    /**
     * [FreeVPN] مرجعِ سرویسِ در حال اجرا.
     * وقتی تونل بالاست، هر سوکتی که اپ باز می‌کند از داخل tun رد می‌شود؛ بنابراین
     * اندازه‌گیری پینگِ سرورهای دیگر «فاصله تا ورودی تونل» را نشان می‌دهد نه تأخیر واقعی.
     * با VpnService.protect() سوکتِ اندازه‌گیری از تونل مستثنا می‌شود و عدد صادق می‌ماند.
     */
    private static volatile V2rayVPNService INSTANCE;

    /**
     * سوکت را از تونل خارج می‌کند. اگر تونل بالا نباشد false برمی‌گرداند
     * (که اشکالی ندارد: در آن حالت ترافیک ذاتاً مستقیم است).
     */
    public static boolean protectSocket(final java.net.Socket socket) {
        final V2rayVPNService service = INSTANCE;
        if (service == null) {
            return false;
        }
        try {
            return service.protect(socket);
        } catch (Exception e) {
            return false;
        }
    }

    @Override
    public void onCreate() {
        super.onCreate();
        INSTANCE = this;
        V2rayCoreManager.getInstance().setUpListener(this);
    }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        if (intent == null || !intent.hasExtra("COMMAND")) {
            // Android may restart a sticky service without its original intent.
            if (!V2rayCoreManager.getInstance().isV2rayCoreRunning()) stopSelf(startId);
            return START_NOT_STICKY;
        }
        AppConfigs.V2RAY_SERVICE_COMMANDS startCommand = (AppConfigs.V2RAY_SERVICE_COMMANDS) intent.getSerializableExtra("COMMAND");
        if (startCommand.equals(AppConfigs.V2RAY_SERVICE_COMMANDS.START_SERVICE)) {
            TunnelEvents.record(this, TunnelEvents.Event.START_REQUEST);
            v2rayConfig = (V2rayConfig) intent.getSerializableExtra("V2RAY_CONFIG");
            if (v2rayConfig == null) {
                stopSelf(startId);
                return START_NOT_STICKY;
            }
            if (V2rayCoreManager.getInstance().isV2rayCoreRunning()) {
                V2rayCoreManager.getInstance().stopCore();
            }
            if (V2rayCoreManager.getInstance().startCore(v2rayConfig)) {
                Log.e(V2rayProxyOnlyService.class.getSimpleName(), "onStartCommand success => v2ray core started.");
            } else {
                stopSelf(startId);
            }
        } else if (startCommand.equals(AppConfigs.V2RAY_SERVICE_COMMANDS.STOP_SERVICE)) {
            TunnelEvents.record(this, TunnelEvents.Event.STOP_REQUEST);
            V2rayCoreManager.getInstance().stopCore();
            AppConfigs.V2RAY_CONFIG = null;
        } else if (startCommand.equals(AppConfigs.V2RAY_SERVICE_COMMANDS.MEASURE_DELAY)) {
            V2rayCoreManager.getInstance().replyToDelayRequest(intent);
        }
        return START_NOT_STICKY;
    }

    private synchronized void stopAllProcess() {
        if (!isRunning) return;
        isRunning = false;
        stopForeground(true);
        if (process != null) {
            process.destroy();
        }
        V2rayCoreManager.getInstance().stopCore();
        try {
            stopSelf();
        } catch (Exception e) {
            //ignore
            Log.e("CANT_STOP", "SELF");
        }
        try {
            mInterface.close();
        } catch (Exception e) {
            // ignored
        }

    }

    private void setup() {
        Intent prepare_intent = prepare(this);
        if (prepare_intent != null) {
            return;
        }
        Builder builder = new Builder();
        builder.setSession(v2rayConfig.REMARK);
        builder.setMtu(1500);
        builder.addAddress("26.26.26.1", 30);

        if (v2rayConfig.BYPASS_SUBNETS == null || v2rayConfig.BYPASS_SUBNETS.isEmpty()) {
            builder.addRoute("0.0.0.0", 0);
        } else {
            for (String subnet : v2rayConfig.BYPASS_SUBNETS) {
                String[] parts = subnet.split("/");
                if (parts.length == 2) {
                    String address = parts[0];
                    int prefixLength = Integer.parseInt(parts[1]);
                    builder.addRoute(address, prefixLength);
                }
            }
        }
        // [FreeVPN] اندروید اجازه نمی‌دهد addAllowedApplication و addDisallowedApplication
        // هم‌زمان روی یک Builder استفاده شوند. پس اگر allow-list پر باشد اولویت با اوست:
        // فقط همان بسته‌ها وارد تونل می‌شوند و بقیه مستقیم می‌روند.
        if (v2rayConfig.ALLOWED_APPS != null && !v2rayConfig.ALLOWED_APPS.isEmpty()) {
            int allowedCount = 0;
            for (int i = 0; i < v2rayConfig.ALLOWED_APPS.size(); i++) {
                try {
                    builder.addAllowedApplication(v2rayConfig.ALLOWED_APPS.get(i));
                    allowedCount++;
                } catch (android.content.pm.PackageManager.NameNotFoundException e) {
                    // بسته حذف یا غیرفعال شده؛ نادیده بگیر تا کل اتصال خراب نشود

                }
            }
            if (allowedCount == 0) {
                // هیچ‌کدام نصب نبودند: تونلی که هیچ اپی داخلش نیست بی‌معنی است.
                // An empty Android allow-list captures every app. Abort if the selected
                // packages disappeared between the eligibility check and establish().
                TunnelEvents.record(this, TunnelEvents.Event.TUN_START_FAILED);
                new android.os.Handler(android.os.Looper.getMainLooper()).post(() -> {
                    V2rayCoreManager.getInstance().stopCore();
                    stopSelf();
                });
                return;
            }
        } else {
            // The daemon resolves the outbound server while establishing TUN.
            // Routing its own DNS into that same unfinished tunnel can make
            // the core shut down after its resolver exhausts its retries.
            try {
                builder.addDisallowedApplication(getPackageName());
            } catch (android.content.pm.PackageManager.NameNotFoundException impossible) {
                throw new IllegalStateException(impossible);
            }
            for (int i = 0; v2rayConfig.BLOCKED_APPS != null && i < v2rayConfig.BLOCKED_APPS.size(); i++) {
                try {
                    builder.addDisallowedApplication(v2rayConfig.BLOCKED_APPS.get(i));
                } catch (Exception e) {
                    //ignore
                }
            }
        }
        try {
            JSONObject json = new JSONObject(v2rayConfig.V2RAY_FULL_JSON_CONFIG);
            JSONObject dnsObject = json.getJSONObject("dns");
            JSONArray serversArray = dnsObject.getJSONArray("servers");
            for (int i = 0; i < serversArray.length(); i++) {
                String server = serversArray.getString(i);
                builder.addDnsServer(server);
            }
        } catch (JSONException e) {
            e.printStackTrace();
        }
        try {
            mInterface.close();
        } catch (Exception e) {
            //ignore
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            builder.setMetered(false);
        }

        try {
            mInterface = builder.establish();
            if (mInterface == null) {
                TunnelEvents.record(this, TunnelEvents.Event.TUN_UNAVAILABLE);
                stopSelf();
                return;
            }
            TunnelEvents.record(this, TunnelEvents.Event.TUN_READY);
            isRunning = true;
            runTun2socks();
        } catch (Exception e) {
            TunnelEvents.record(this, TunnelEvents.Event.TUN_START_FAILED);
            stopSelf();
        }

    }

    private void runTun2socks() {
        ArrayList<String> cmd = new ArrayList<>(Arrays.asList(new File(getApplicationInfo().nativeLibraryDir, "libtun2socks.so").getAbsolutePath(),
                "--netif-ipaddr", "26.26.26.2",
                "--netif-netmask", "255.255.255.252",
                "--socks-server-addr", "127.0.0.1:" + v2rayConfig.LOCAL_SOCKS5_PORT,
                "--tunmtu", "1500",
                "--sock-path", "sock_path",
                "--enable-udprelay",
                "--loglevel", "error"));
        try {
            ProcessBuilder processBuilder = new ProcessBuilder(cmd);
            processBuilder.redirectErrorStream(true);
            process = processBuilder.directory(getApplicationContext().getFilesDir()).start();
            new Thread(() -> {
                try {
                    process.waitFor();
                    if (isRunning) {
                        runTun2socks();
                    }
                } catch (InterruptedException e) {
                    //ignore
                }
            }, "Tun2socks_Thread").start();
            sendFileDescriptor();
        } catch (Exception e) {
            TunnelEvents.record(this, TunnelEvents.Event.TUN_HELPER_FAILED);
            Log.e("VPN_SERVICE", "FAILED=>", e);
            stopSelf();
        }
    }

    private void sendFileDescriptor() {
        String localSocksFile = new File(getApplicationContext().getFilesDir(), "sock_path").getAbsolutePath();
        FileDescriptor tunFd = mInterface.getFileDescriptor();
        new Thread(() -> {
            int tries = 0;
            while (true) {
                try {
                    Thread.sleep(50L * tries);
                    LocalSocket clientLocalSocket = new LocalSocket();
                    clientLocalSocket.connect(new LocalSocketAddress(localSocksFile, LocalSocketAddress.Namespace.FILESYSTEM));
                    if (!clientLocalSocket.isConnected()) {
                        Log.e("SOCK_FILE", "Unable to connect to localSocksFile [" + localSocksFile + "]");
                    } else {
                        Log.e("SOCK_FILE", "connected to sock file [" + localSocksFile + "]");
                    }
                    OutputStream clientOutStream = clientLocalSocket.getOutputStream();
                    clientLocalSocket.setFileDescriptorsForSend(new FileDescriptor[]{tunFd});
                    clientOutStream.write(32);
                    clientLocalSocket.setFileDescriptorsForSend(null);
                    clientLocalSocket.shutdownOutput();
                    clientLocalSocket.close();
                    break;
                } catch (Exception e) {
                    Log.e(V2rayVPNService.class.getSimpleName(), "sendFd failed =>", e);
                    if (tries > 5) break;
                    tries += 1;
                }
            }
        }, "sendFd_Thread").start();
    }


    @Override
    public void onDestroy() {
        // [FreeVPN] مرجع را پاک کن تا protectSocket روی سرویسِ مرده کار نکند
        if (INSTANCE == this) {
            INSTANCE = null;
        }
        if (isRunning) stopAllProcess();
        super.onDestroy();
    }

    @Override
    public void onRevoke() {
        TunnelEvents.record(this, TunnelEvents.Event.ANDROID_REVOKED);
        stopAllProcess();
    }

    @Override
    public boolean onProtect(int socket) {
        return protect(socket);
    }

    @Override
    public Service getService() {
        return this;
    }

    @Override
    public void startService() {
        setup();
    }

    @Override
    public void stopService() {
        stopAllProcess();
    }
}
