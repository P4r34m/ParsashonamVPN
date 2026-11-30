package com.github.blueboytm.flutter_v2ray.v2ray.utils;

import android.content.Context;
import android.util.AtomicFile;
import java.io.File;
import java.io.FileOutputStream;
import java.io.IOException;
import java.nio.charset.StandardCharsets;
import java.text.SimpleDateFormat;
import java.util.Arrays;
import java.util.Locale;

/** Written only by the VPN service process. No destinations or config values. */
public final class TunnelEvents {
    private TunnelEvents() {}

    public enum Event {
        START_REQUEST, FOREGROUND_READY, CORE_START_FAILED, CORE_SHUTDOWN,
        TUN_UNAVAILABLE, TUN_START_FAILED, TUN_READY, TUN_HELPER_FAILED,
        STOP_REQUEST, ANDROID_REVOKED
    }

    private static AtomicFile file(Context context) {
        return new AtomicFile(new File(context.getNoBackupFilesDir(), "tunnel-events"));
    }

    public static String read(Context context) {
        try {
            return new String(file(context).readFully(), StandardCharsets.UTF_8);
        } catch (IOException ignored) {
            return "";
        }
    }

    public static synchronized void record(Context context, Event event) {
        AtomicFile file = file(context);
        FileOutputStream stream = null;
        try {
            String[] old = read(context).split("\n");
            StringBuilder lines = new StringBuilder();
            for (String line : Arrays.copyOfRange(old, Math.max(0, old.length - 15), old.length)) {
                if (!line.isEmpty()) lines.append(line).append('\n');
            }
            String stamp = new SimpleDateFormat("yyyy-MM-dd HH:mm:ss 'UTC'XXX", Locale.US)
                    .format(new java.util.Date());
            lines.append(stamp).append("  tunnel-service ").append(event.name());
            stream = file.startWrite();
            stream.write(lines.toString().getBytes(StandardCharsets.UTF_8));
            file.finishWrite(stream);
        } catch (IOException ignored) {
            if (stream != null) file.failWrite(stream);
        }
    }
}
